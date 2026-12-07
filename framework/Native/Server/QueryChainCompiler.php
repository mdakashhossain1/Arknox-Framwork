<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\Database\Eloquent\Model;
use Arknox\Support\Carbon;
use Arknox\Support\Facades\DB;
use Closure;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\VariadicPlaceholder;
use ReflectionMethod;
use WeakMap;

/**
 * Compiles `DB::table(...)->...->terminal()` chains. Dynamic arguments are replaced by
 * sentinel strings, the chain runs against Laravel's real query builder under pretend(),
 * and the captured SQL is used verbatim with the sentinels mapped back to Rust values.
 */
final class QueryChainCompiler
{
    private const BUILDERS = [
        'where', 'orwhere', 'wherenull', 'wherenotnull', 'wherein', 'wherenotin', 'join', 'leftjoin', 'select', 'addselect',
        'orderby', 'orderbydesc', 'latest', 'oldest', 'groupby', 'distinct', 'limit', 'take', 'offset', 'skip', 'forpage',
    ];

    private const TERMINALS = ['get', 'first', 'count', 'exists', 'doesntexist', 'value', 'insert', 'insertgetid', 'update', 'delete'];

    private const MODEL_TERMINALS = ['get', 'all', 'first', 'find', 'findorfail', 'firstorfail', 'count', 'exists', 'doesntexist', 'update', 'delete'];

    /** The time Carbon reports while queries are captured, so timestamps can be told apart from constants. */
    private const NOW_MARK = '2001-02-03 04:05:06';

    private const LIMIT_MARK = 987654321;

    private const OFFSET_MARK = 876543219;

    private const FACADES = ['arknox\\support\\facades\\db', 'illuminate\\support\\facades\\db'];

    /** @var list<array{code: string, where: bool}> */
    private array $sentinels = [];

    private ?Closure $shape = null;

    /** @var WeakMap<object, true>|null */
    private static ?WeakMap $listening = null;

    private ?Closure $static = null;

    /** @var list<array{query: string, bindings: array<int, mixed>}>|null */
    private static ?array $captured = null;

    public function __construct(private readonly ConstantEvaluator $constants, private readonly ModelCompiler $models)
    {
    }

    /**
     * The model class a static call starts from, such as Post in Post::where(...).
     */
    public static function modelOf(Expr $expr): ?string
    {
        while ($expr instanceof Expr\MethodCall) {
            $expr = $expr->var;
        }
        if (! $expr instanceof Expr\StaticCall || ! $expr->class instanceof Name || ! $expr->name instanceof Identifier) {
            return null;
        }
        $class = ltrim($expr->class->toString(), '\\');

        return ModelCompiler::isModel($class) ? $class : null;
    }

    /**
     * Registers the runtime description of a model and returns `&NAME, CASTS`.
     */
    private function modelArgs(string $class): string
    {
        $described = $this->models->describe($class);
        $name = ($this->static)('Model { hidden: &[' . implode(', ', array_map(fn (string $h) => Rust::string($h), $described['hidden'])) . '] }');

        return "&{$name}, {$described['casts']}";
    }

    /**
     * Implicit route model binding: the model, or PHP's 404 when there is none.
     *
     * @param class-string<Model> $class
     * @param Closure(string): string $static registers a `static NAME: Model = ...` and returns NAME
     */
    public function binding(string $class, ?string $field, int $index, Closure $static): string
    {
        $this->static = $static;
        $this->sentinels = [];
        $model = new $class();
        foreach (['resolveRouteBinding', 'resolveRouteBindingQuery'] as $method) {
            if ((new ReflectionMethod($class, $method))->getDeclaringClass()->getName() !== Model::class) {
                throw new Unsupported("{$class} overrides {$method}()");
            }
        }
        $sentinel = $this->sentinel("route_str(ctx.param({$index}))", true);
        [$sql, $params] = $this->single(fn () => $model->resolveRouteBinding($sentinel, $field));
        $missing = ValidationMessages::defaultRendering()
            ? 'return ctx.model_missing(' . Rust::string(addcslashes("No query results for model [{$class}] ", '\\')) . ", ctx.param({$index}), " . $this->notFoundPage() . ')'
            : 'return fallback("model not found")';

        return 'match db::models(' . Rust::string($sql) . ', &' . $params . ', true, ' . $this->modelArgs($class) . ")? { V::Null => {$missing}, __m => __m }";
    }

    private function notFoundPage(): string
    {
        $page = ValidationMessages::notFoundPage();

        return $page === null ? 'None' : 'Some(' . Rust::bytes($page) . ')';
    }

    /**
     * `Model::create([...])`.
     *
     * @param class-string<Model> $class
     */
    public function create(string $class, Expr $attributes, Closure $val, Closure $shape, Closure $static): string
    {
        $this->static = $static;
        $this->sentinels = [];
        $this->shape = $shape;
        $model = $this->models->writable($class, ['creating', 'created']);
        if (! $model->getIncrementing() || $model->getKeyType() !== 'int') {
            throw new Unsupported("{$class}::create() is compiled for auto-increment integer keys");
        }
        $values = $this->symbolic($attributes, false, $val);
        if (! is_array($values)) {
            throw new Unsupported('create() is compiled with an array of known keys');
        }
        $values = $this->models->fillable($model, $values);
        $lets = $this->bindSentinels();

        $created = null;
        [$sql, $params] = $this->single(function () use ($class, $values, &$created) {
            $created = $class::create($values);
        });

        $attributes = '{ let mut __a = Arr::with_capacity(' . count($created->getAttributes()) . ');';
        foreach (array_keys($created->getAttributes()) as $key) {
            $key = (string) $key;
            $code = match (true) {
                $key === $model->getKeyName() => 'V::Int(__id)',
                array_key_exists($key, $values) => $this->valueCode($values[$key]),
                $model->usesTimestamps() && in_array($key, [$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()], true) => 'V::Date(__now)',
                default => throw new Unsupported("create() sets {$key} in a way the native server does not reproduce"),
            };
            $attributes .= ' __a.insert(Key::str(' . Rust::string($key) . "), {$code});";
        }

        return "{ let __now = php::now_micros() / 1_000_000 * 1_000_000; {$lets} let __id = ctx.write(vec![db::Write { sql: " . Rust::string($sql) . ".to_string(), params: {$params} }])?[0].1; "
            . 'V::model(' . explode(',', $this->modelArgs($class))[0] . ", {$attributes} __a }) }";
    }

    /**
     * `$model->update([...])`, which writes only the attributes that changed.
     *
     * @param class-string<Model> $class
     */
    public function update(string $class, string $target, Expr $attributes, Closure $val, Closure $shape, Closure $static): string
    {
        $this->static = $static;
        $this->sentinels = [];
        $this->shape = $shape;
        $model = $this->models->writable($class, ['updating', 'updated']);
        $values = $this->symbolic($attributes, false, $val);
        if (! is_array($values)) {
            throw new Unsupported('update() is compiled with an array of known keys');
        }
        $values = $this->models->fillable($model, $values);
        $lets = $this->bindSentinels();

        $grammar = $model->getConnection()->getQueryGrammar();
        $changes = [];
        foreach ($values as $key => $value) {
            $changes[] = '(' . Rust::string($key) . ', ' . Rust::string($grammar->wrap($key)) . ', ' . $this->valueCode($value) . ')';
        }
        $updatedAt = $model->usesTimestamps() && $model->getUpdatedAtColumn() !== null
            ? 'Some((' . Rust::string($model->getUpdatedAtColumn()) . ', ' . Rust::string($grammar->wrap($model->getUpdatedAtColumn())) . '))'
            : 'None';
        $this->checkUpdateShape($model, array_keys($values));

        return "{ let __m = {$target}.clone(); let __now = php::now_micros() / 1_000_000 * 1_000_000; {$lets} "
            . 'if let Some((__w, __values)) = db::update_plan(&__m, &[' . implode(', ', $changes) . "], {$updatedAt}, "
            . Rust::string($grammar->wrapTable($model->getTable())) . ', (' . Rust::string($model->getKeyName()) . ', ' . Rust::string($grammar->wrap($model->getKeyName())) . '), __now)? '
            . '{ ctx.write(vec![__w])?; db::saved(&__m, __values); } V::Bool(true) }';
    }

    /**
     * `$model->delete()`.
     *
     * @param class-string<Model> $class
     */
    public function delete(string $class, string $target, Closure $static): string
    {
        $this->static = $static;
        $this->sentinels = [];
        $model = $this->models->writable($class, ['deleting', 'deleted']);
        $sentinel = $this->sentinel('php::prop(&' . $target . ', ' . Rust::string($model->getKeyName()) . ')?', true);
        [$sql, $params] = $this->single(function () use ($class, $model, $sentinel) {
            $instance = new $class();
            $instance->setRawAttributes([$model->getKeyName() => $sentinel], true);
            $instance->exists = true;
            $instance->delete();
        });

        return '{ ctx.write(vec![db::Write { sql: ' . Rust::string($sql) . ".to_string(), params: {$params} }])?; V::Bool(true) }";
    }

    /**
     * update_plan() writes `update T set a = ?, b = ? where K = ?`; this checks Laravel's grammar
     * produces exactly that for every attribute at once.
     *
     * @param list<string> $keys
     */
    private function checkUpdateShape(Model $model, array $keys): void
    {
        $grammar = $model->getConnection()->getQueryGrammar();
        $columns = $keys;
        if ($model->usesTimestamps() && $model->getUpdatedAtColumn() !== null) {
            $columns[] = $model->getUpdatedAtColumn();
        }
        $instance = $model->newInstance();
        $instance->setRawAttributes([$model->getKeyName() => 1] + array_fill_keys($columns, 'a'), true);
        $instance->exists = true;
        $expected = 'update ' . $grammar->wrapTable($model->getTable()) . ' set '
            . implode(', ', array_map(fn (string $c) => $grammar->wrap($c) . ' = ?', $columns)) . ' where ' . $grammar->wrap($model->getKeyName()) . ' = ?';
        [$sql] = $this->single(function () use ($instance, $keys) {
            $instance->forceFill(array_fill_keys($keys, 'b'));
            $instance->save();
        });
        if ($sql !== $expected) {
            throw new Unsupported('this model updates with SQL the native server does not build');
        }
    }

    /**
     * Evaluates every sentinel once into a local, so a value used both as a binding and as an
     * attribute is computed a single time.
     */
    private function bindSentinels(): string
    {
        $lets = '';
        foreach ($this->sentinels as $i => $sentinel) {
            $lets .= "let __s{$i} = {$sentinel['code']}; ";
            $this->sentinels[$i]['code'] = "__s{$i}.clone()";
        }

        return $lets;
    }

    private function valueCode(mixed $value): string
    {
        if (is_string($value) && preg_match('/^__arknox_sentinel_(\d+)__$/', $value, $m)) {
            return $this->sentinels[(int) $m[1]]['code'];
        }

        return match (true) {
            $value === null => 'V::Null',
            is_bool($value) => 'V::Bool(' . ($value ? 'true' : 'false') . ')',
            is_int($value) => 'V::Int(' . Rust::int($value) . ')',
            is_string($value) => 'V::bytes(' . Rust::bytes($value) . ')',
            default => throw new Unsupported('this attribute value is not compiled'),
        };
    }

    /**
     * @return array{string, string} the SQL and the Rust vec! of its parameters
     */
    private function single(Closure $run): array
    {
        $queries = $this->capture($run);
        if (count($queries) !== 1) {
            throw new Unsupported('the Eloquent call does not run exactly one statement');
        }
        if (str_contains($queries[0]['query'], '__arknox_sentinel_')) {
            throw new Unsupported('a dynamic value is used where the SQL text depends on it');
        }

        return [$queries[0]['query'], 'vec![' . implode(', ', array_map($this->param(...), $queries[0]['bindings'])) . ']'];
    }

    public static function isChain(Expr $expr): bool
    {
        while ($expr instanceof Expr\MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof Expr\StaticCall
            && $expr->class instanceof Name
            && in_array(strtolower(ltrim($expr->class->toString(), '\\')), self::FACADES, true)
            && $expr->name instanceof Identifier
            && $expr->name->toLowerString() === 'table';
    }

    /**
     * @param Closure(Expr): string $val compiles an expression to a Rust V
     * @param Closure(Expr): (array<string, string>|null) $shape fields of a validated input variable
     */
    public function compile(Expr $expr, Closure $val, Closure $shape, ?Closure $static = null): string
    {
        $this->static = $static;
        if (config('database.default') !== 'sqlite') {
            throw new Unsupported('queries are compiled for the default SQLite connection');
        }

        $calls = [];
        while ($expr instanceof Expr\MethodCall) {
            if (! $expr->name instanceof Identifier) {
                throw new Unsupported('dynamic query methods are not compiled');
            }
            array_unshift($calls, [$expr->name->toLowerString(), $this->args($expr->args)]);
            $expr = $expr->var;
        }
        $model = self::modelOf($expr);
        if ($model !== null) {
            if ($static === null) {
                throw new Unsupported('Eloquent queries are compiled inside routes');
            }
            $this->models->describe($model);
            if ($expr->name->toLowerString() !== 'query') {
                array_unshift($calls, [$expr->name->toLowerString(), $this->args($expr->args)]);
            }
        } else {
            $table = $this->constants->evaluate($this->args($expr->args)[0] ?? throw new Unsupported('DB::table() needs a table'));
            if (! is_string($table) || count($expr->args) !== 1) {
                throw new Unsupported('DB::table() is compiled with a constant table name');
            }
        }

        [$terminal, $terminalArgs] = array_pop($calls) ?? throw new Unsupported('a query needs a terminal method such as get()');
        if (! in_array($terminal, $model !== null ? self::MODEL_TERMINALS : self::TERMINALS, true) || ($terminal === 'all' && $calls !== [])) {
            throw new Unsupported("the query method {$terminal}() is not compiled as the end of a query");
        }
        if ($model !== null && in_array($terminal, ['update', 'delete'], true)) {
            $this->models->writable($model, []);
        }

        $this->sentinels = [];
        $this->shape = $shape;
        $limit = null;
        $offset = null;
        $builder = $model !== null ? $model::query() : DB::table($table);

        foreach ($calls as [$method, $args]) {
            if (! in_array($method, self::BUILDERS, true)) {
                throw new Unsupported("the query method {$method}() is not compiled yet");
            }
            $dynamic = array_filter($args, fn (Expr $a) => ! $this->constants->isConstant($a)) !== [];

            if ($dynamic && in_array($method, ['limit', 'take', 'offset', 'skip', 'forpage'], true)) {
                if ($method === 'forpage') {
                    $perPage = isset($args[1]) ? $this->constants->evaluate($args[1]) : 15;
                    if (! is_int($perPage) || $perPage < 0) {
                        throw new Unsupported('forPage() is compiled with a constant page size');
                    }
                    $offset = '{ let __o = php::mul(&php::sub(&(' . $val($args[0]) . "), &V::Int(1))?, &V::Int({$perPage}))?; db::Param::Int(php::to_int(&__o)?.max(0)) }";
                    $limit = "db::Param::Int({$perPage})";
                    $builder = $builder->offset(self::OFFSET_MARK)->limit(self::LIMIT_MARK);
                } elseif ($method === 'limit' || $method === 'take') {
                    $limit = '{ let __l = php::to_int(&(' . $val($args[0]) . '))?; if __l < 0 { return fallback("a negative limit"); } db::Param::Int(__l) }';
                    $builder = $builder->limit(self::LIMIT_MARK);
                } else {
                    $offset = '{ let __o = php::to_int(&(' . $val($args[0]) . '))?; db::Param::Int(__o.max(0)) }';
                    $builder = $builder->offset(self::OFFSET_MARK);
                }

                continue;
            }

            $where = str_contains($method, 'where');
            $values = array_map(fn (Expr $a) => $this->symbolic($a, $where, $val), $args);
            $builder = $builder->{$method}(...$values);
        }

        $values = array_map(fn (Expr $a) => $this->symbolic($a, ! in_array($terminal, ['insert', 'insertgetid', 'update'], true), $val), $terminalArgs);
        $queries = $this->capture(fn () => $terminal === 'all' ? $builder->get() : $builder->{$terminal}(...$values));
        if (count($queries) !== 1) {
            throw new Unsupported('the query does not run exactly one statement');
        }
        $sql = $queries[0]['query'];
        $bindings = $queries[0]['bindings'];
        if (str_contains($sql, '__arknox_sentinel_')) {
            throw new Unsupported('a dynamic value is used where the SQL text depends on it');
        }

        $params = [];
        foreach ($bindings as $binding) {
            $params[] = $this->param($binding);
        }
        foreach ([[$limit, ' limit ' . self::LIMIT_MARK, ' limit ?'], [$offset, ' offset ' . self::OFFSET_MARK, ' offset ?']] as [$code, $mark, $replacement]) {
            if ($code === null) {
                continue;
            }
            if (substr_count($sql, $mark) !== 1) {
                throw new Unsupported('the dynamic limit or offset is not where the native runtime expects it');
            }
            $sql = str_replace($mark, $replacement, $sql);
            $params[] = $code;
        }
        if ($limit === null && $offset !== null) {
            throw new Unsupported('a dynamic offset without a limit is not compiled');
        }

        $sqlCode = Rust::string($sql);
        $paramsCode = 'vec![' . implode(', ', $params) . ']';
        $write = "ctx.write(vec![db::Write { sql: {$sqlCode}.to_string(), params: {$paramsCode} }])?";
        $now = str_contains($paramsCode, '__now') ? 'let __now = php::now_micros(); ' : '';

        if ($model !== null && ! in_array($terminal, ['count', 'exists', 'doesntexist', 'update', 'delete'], true)) {
            $models = "db::models({$sqlCode}, &{$paramsCode}, " . (in_array($terminal, ['get', 'all'], true) ? 'false' : 'true') . ', ' . $this->modelArgs($model) . ')?';

            return in_array($terminal, ['findorfail', 'firstorfail'], true)
                ? "{ {$now}match {$models} { V::Null => return fallback(\"model not found\"), __m => __m } }"
                : "{ {$now}{$models} }";
        }

        return "{ {$now}" . match ($terminal) {
            'get' => "db::select({$sqlCode}, &{$paramsCode}, false)?",
            'first' => "db::select({$sqlCode}, &{$paramsCode}, true)?",
            'count' => "V::Int(php::to_int(&db::scalar({$sqlCode}, &{$paramsCode})?)?)",
            'exists' => "V::Bool(db::scalar({$sqlCode}, &{$paramsCode})?.truthy())",
            'doesntexist' => "V::Bool(!db::scalar({$sqlCode}, &{$paramsCode})?.truthy())",
            'value' => "{ match db::select({$sqlCode}, &{$paramsCode}, true)? { V::Obj(o) => o.props.borrow().values().next().cloned().unwrap_or(V::Null), _ => V::Null } }",
            'insert' => "{ {$write}; V::Bool(true) }",
            'insertgetid' => "V::Int({$write}[0].1)",
            'update', 'delete' => "V::Int({$write}[0].0)",
        } . ' }';
    }

    /**
     * The SQL and bindings exactly as Laravel sends them to PDO; pretend() alone logs the
     * bindings substituted into the SQL.
     *
     * @return list<array{query: string, bindings: array<int, mixed>}>
     */
    private function capture(Closure $run): array
    {
        $connection = DB::connection();
        self::$listening ??= new WeakMap();
        if (! isset(self::$listening[$connection])) {
            $connection->beforeExecuting(function (string $query, array $bindings) {
                if (self::$captured !== null) {
                    self::$captured[] = ['query' => $query, 'bindings' => $bindings];
                }
            });
            self::$listening[$connection] = true;
        }
        self::$captured = [];
        $previous = Carbon::getTestNow();
        Carbon::setTestNow(Carbon::parse(self::NOW_MARK, 'UTC'));
        try {
            $connection->pretend($run);

            return self::$captured;
        } finally {
            self::$captured = null;
            Carbon::setTestNow($previous);
        }
    }

    /**
     * @param array<Arg|VariadicPlaceholder> $args
     * @return list<Expr>
     */
    private function args(array $args): array
    {
        return array_map(fn ($arg) => $arg instanceof Arg && ! $arg->unpack && $arg->name === null
            ? $arg->value
            : throw new Unsupported('named and spread query arguments are not compiled'), $args);
    }

    /**
     * @param Closure(Expr): string $val
     */
    private function symbolic(Expr $expr, bool $where, Closure $val): mixed
    {
        if ($this->constants->isConstant($expr)) {
            return $this->constants->evaluate($expr);
        }
        $fields = ($this->shape)($expr);
        if ($fields !== null) {
            return array_map(fn (string $code) => $this->sentinel($code, $where), $fields);
        }
        if ($expr instanceof Expr\Array_) {
            $out = [];
            foreach ($expr->items as $item) {
                if ($item === null || $item->byRef || $item->unpack) {
                    throw new Unsupported('spread array items are not compiled in queries');
                }
                $value = $this->symbolic($item->value, $where, $val);
                if ($item->key === null) {
                    $out[] = $value;
                } else {
                    $out[$this->constants->evaluate($item->key)] = $value;
                }
            }

            return $out;
        }
        if ($expr instanceof BinaryOp\Plus) {
            $left = $this->symbolic($expr->left, $where, $val);
            $right = $this->symbolic($expr->right, $where, $val);
            if (! is_array($left) || ! is_array($right)) {
                throw new Unsupported('only arrays are added together in query values');
            }

            return $left + $right;
        }

        return $this->sentinel($val($expr), $where);
    }

    private function sentinel(string $code, bool $where): string
    {
        $this->sentinels[] = ['code' => $code, 'where' => $where];

        return "__arknox_sentinel_" . (count($this->sentinels) - 1) . "__";
    }

    private function param(mixed $binding): string
    {
        if (is_string($binding) && preg_match('/^__arknox_sentinel_(\d+)__$/', $binding, $m)) {
            $sentinel = $this->sentinels[(int) $m[1]];

            return ($sentinel['where'] ? 'db::where_param' : 'db::param') . '(&(' . $sentinel['code'] . '))?';
        }

        return match (true) {
            $binding === self::NOW_MARK => 'db::Param::Text(php::date_sql(__now))',
            $binding === null => 'db::Param::Null',
            is_bool($binding) => 'db::Param::Int(' . (int) $binding . ')',
            is_int($binding) => 'db::Param::Int(' . Rust::int($binding) . ')',
            is_string($binding) && ! str_contains($binding, '__arknox_sentinel_') =>'db::Param::Text(' . Rust::string($binding) . '.to_string())',
            default => throw new Unsupported('a query binding of this type is not compiled'),
        };
    }
}
