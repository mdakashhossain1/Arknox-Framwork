<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\Database\Eloquent\Model;
use Arknox\Support\Facades\Schema;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\VariadicPlaceholder;

/**
 * Compiles an Eloquent call chain such as `User::orderBy('id')->limit(10)->get()`.
 * The SQL comes from Laravel's own query builder, captured with `pretend()`, so it is
 * exactly the statement PHP would run.
 */
final class QueryCompiler
{
    private const BUILDER_METHODS = [
        'where', 'orWhere', 'whereIn', 'whereNotIn', 'whereNull', 'whereNotNull', 'whereBetween',
        'orderBy', 'orderByDesc', 'latest', 'oldest', 'limit', 'take', 'skip', 'offset', 'select',
    ];

    private const TERMINALS = ['get', 'all', 'count', 'first', 'find'];

    private const CASTS = [
        'datetime' => 'DateTime',
        'immutable_datetime' => 'DateTime',
        'bool' => 'Bool',
        'boolean' => 'Bool',
        'int' => 'Int',
        'integer' => 'Int',
        'float' => 'Float',
        'double' => 'Float',
        'real' => 'Float',
    ];

    public function __construct(private readonly ConstantEvaluator $constants, private readonly string $databasePath)
    {
    }

    public static function looksLikeQuery(Expr $expr): bool
    {
        while ($expr instanceof MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof StaticCall && $expr->class instanceof Name && is_subclass_of($expr->class->toString(), Model::class);
    }

    /**
     * @return array{kind: 'count'|'rows'|'row', sql: string, params: string, casts: string}
     */
    public function compile(Expr $expr): array
    {
        $chain = [];
        while ($expr instanceof MethodCall) {
            $chain[] = [$this->name($expr->name), $this->arguments($expr->args)];
            $expr = $expr->var;
        }
        if (! $expr instanceof StaticCall || ! $expr->class instanceof Name) {
            throw new Unsupported('only Eloquent queries that start from a model class are compiled');
        }
        $chain[] = [$this->name($expr->name), $this->arguments($expr->args)];
        $chain = array_reverse($chain);

        $class = $expr->class->toString();
        [$terminal, $terminalArgs] = array_pop($chain);

        if (! in_array($terminal, self::TERMINALS, true) || ($terminal === 'all' && $chain !== [])) {
            throw new Unsupported("Eloquent method {$terminal}() is not compiled yet");
        }
        foreach ($chain as [$method]) {
            if (! in_array($method, self::BUILDER_METHODS, true)) {
                throw new Unsupported("Eloquent method {$method}() is not compiled yet");
            }
        }

        /** @var Model $model */
        $model = new $class;
        $connection = $model->getConnection();
        if ($connection->getDriverName() !== 'sqlite' || realpath((string) $connection->getConfig('database')) !== realpath($this->databasePath)) {
            throw new Unsupported('the native server reads the default SQLite database only');
        }

        $queries = $connection->pretend(function () use ($class, $chain, $terminal, $terminalArgs) {
            if ($terminal === 'all') {
                $class::all(...$terminalArgs);

                return;
            }
            $query = $class::query();
            foreach ($chain as [$method, $args]) {
                $query = $query->{$method}(...$args);
            }
            $query->{$terminal}(...$terminalArgs);
        });

        if (count($queries) !== 1) {
            throw new Unsupported('the query does not compile to a single SQL statement');
        }

        return [
            'kind' => match ($terminal) {
                'count' => 'count',
                'first', 'find' => 'row',
                default => 'rows',
            },
            'sql' => Rust::string($queries[0]['query']),
            'params' => '&[' . implode(', ', array_map($this->param(...), $queries[0]['bindings'])) . ']',
            'casts' => $terminal === 'count' ? '&[]' : $this->casts($model),
        ];
    }

    private function casts(Model $model): string
    {
        if ($model->getAppends() !== [] || $model->getVisible() !== []) {
            throw new Unsupported('models with $appends or $visible are not compiled yet');
        }
        if (config('app.timezone') !== 'UTC' || $model->getDateFormat() !== 'Y-m-d H:i:s') {
            throw new Unsupported('date serialization is compiled for UTC and Y-m-d H:i:s only');
        }

        $casts = $model->getCasts();
        foreach ($model->getDates() as $date) {
            $casts[$date] ??= 'datetime';
        }

        $entries = [];
        foreach (Schema::connection($model->getConnectionName())->getColumnListing($model->getTable()) as $column) {
            if (in_array($column, $model->getHidden(), true)) {
                $entries[] = '(' . Rust::string($column) . ', Cast::Hidden)';

                continue;
            }
            if ($model->hasGetMutator($column) || $model->hasAttributeGetMutator($column)) {
                throw new Unsupported("the {$column} accessor is not compiled yet");
            }
            if (! isset($casts[$column]) || $casts[$column] === 'hashed') {
                continue;
            }
            $cast = self::CASTS[strtolower((string) $casts[$column])] ?? throw new Unsupported("the {$casts[$column]} cast on {$column} is not compiled yet");
            $entries[] = '(' . Rust::string($column) . ", Cast::{$cast})";
        }

        return '&[' . implode(', ', $entries) . ']';
    }

    private function param(mixed $value): string
    {
        return match (true) {
            $value === null => 'Param::Null',
            is_bool($value) => 'Param::Int(' . (int) $value . ')',
            is_int($value) => 'Param::Int(' . Rust::int($value) . ')',
            is_float($value) => 'Param::Float(' . var_export($value, true) . ')',
            is_string($value) => 'Param::Text(' . Rust::string($value) . '.to_string())',
            default => throw new Unsupported('query bindings must be scalars'),
        };
    }

    private function name(Identifier|Expr $name): string
    {
        if (! $name instanceof Identifier) {
            throw new Unsupported('dynamic method names are not compiled');
        }

        return $name->toString();
    }

    /**
     * @param array<int, Arg|VariadicPlaceholder> $args
     * @return array<int, mixed>
     */
    private function arguments(array $args): array
    {
        return array_map(function ($arg) {
            if (! $arg instanceof Arg || $arg->unpack || $arg->name !== null) {
                throw new Unsupported('query arguments must be plain values');
            }

            return $this->constants->evaluate($arg->value);
        }, $args);
    }
}
