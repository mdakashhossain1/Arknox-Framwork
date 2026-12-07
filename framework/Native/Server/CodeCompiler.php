<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Translates a route closure body into Rust over the runtime's dynamic PHP values.
 * Anything whose PHP behaviour is not reproduced exactly raises Unsupported at build time,
 * and runtime cases (warnings, exceptions, odd input) return a fallback to PHP.
 */
final class CodeCompiler
{
    private const SIMPLE_FUNCTIONS = [
        'count' => [1, 'func::count'], 'strlen' => [1, 'func::strlen'], 'mb_strlen' => [1, 'func::mb_strlen'],
        'strtolower' => [1, 'func::strtolower'], 'strtoupper' => [1, 'func::strtoupper'], 'ucfirst' => [1, 'func::ucfirst'],
        'lcfirst' => [1, 'func::lcfirst'], 'trim' => [1, 'func::trim'], 'ltrim' => [1, 'func::ltrim'], 'rtrim' => [1, 'func::rtrim'],
        'str_repeat' => [2, 'func::str_repeat'], 'implode' => [2, 'func::implode'], 'join' => [2, 'func::implode'],
        'explode' => [2, 'func::explode'], 'str_contains' => [2, 'func::str_contains'], 'str_starts_with' => [2, 'func::str_starts_with'],
        'str_ends_with' => [2, 'func::str_ends_with'], 'str_replace' => [3, 'func::str_replace'], 'strrev' => [1, 'func::strrev'],
        'abs' => [1, 'func::abs'], 'intdiv' => [2, 'func::intdiv'], 'floor' => [1, 'func::floor'], 'ceil' => [1, 'func::ceil'],
        'array_keys' => [1, 'func::array_keys'], 'array_values' => [1, 'func::array_values'], 'array_sum' => [1, 'func::array_sum'],
        'array_key_exists' => [2, 'func::array_key_exists'], 'array_key_first' => [1, 'func::array_key_first'],
        'array_key_last' => [1, 'func::array_key_last'], 'range' => [2, 'func::range'], 'json_encode' => [1, 'func::json_encode'],
    ];

    private const PURE_TYPE_CHECKS = ['is_int' => 'func::is_int', 'is_integer' => 'func::is_int', 'is_string' => 'func::is_string', 'is_array' => 'func::is_array', 'is_numeric' => 'func::is_numeric'];

    private int $counter = 0;

    /** @var list<string> */
    private array $statics = [];

    /** @var array<string, true> */
    private array $declared = [];

    /** @var array<string, list<string>> variables holding validated input with a known set of keys */
    private array $shapes = [];

    /** @var array<string, true> */
    private array $requestVars = [];

    private string $prefix = 'S';

    private bool $formValidated = false;

    /** @var array<string, class-string> variables that hold an Eloquent model */
    private array $modelVars = [];

    /** @var list<string>|null */
    private ?array $formShape = null;

    public function __construct(
        private readonly ConstantEvaluator $constants,
        private readonly QueryChainCompiler $queries,
    ) {
    }

    /**
     * @param list<Stmt> $stmts
     * @param array<string, string> $params variable name => Rust expression of its initial V
     * @param list<string> $requestVars
     * @return array{body: string, statics: list<string>}
     */
    public function compileRoute(array $stmts, array $params, array $requestVars, string $prefix, ?array $formRules = null, array $bindings = []): array
    {
        $this->formValidated = false;
        $this->formShape = null;
        $this->modelVars = [];
        $this->counter = 0;
        $this->statics = [];
        $this->prefix = strtoupper($prefix);
        $prelude = '';
        foreach ($bindings as $name => [$class, $index, $field]) {
            $prelude .= 'let mut ' . Rust::ident($name) . ': V = ' . $this->queries->binding($class, $field, $index, $this->registrar()) . ";\n";
        }
        if ($formRules !== null) {
            $rules = $this->compileRules($formRules, $raw);
            if ($rules === null) {
                throw new Unsupported('the FormRequest rules use rules the native server does not compile yet');
            }
            $prelude .= 'let __validated: V = ' . $this->validation($rules, $raw) . ";\n";
            $this->formValidated = true;
            $this->formShape = array_filter($rules, fn ($r) => ! in_array('Rule::Required', $r, true)) === [] ? array_map('strval', array_keys($rules)) : null;
        }
        $this->declared = [];
        $this->shapes = [];
        $this->requestVars = array_fill_keys($requestVars, true);

        $assigned = [];
        $code = '';
        foreach ($bindings as $name => [$class]) {
            $this->declared[$name] = true;
            $assigned[$name] = true;
            $this->modelVars[$name] = $class;
            $params[$name] ??= null;
        }
        foreach ($params as $name => $init) {
            if ($init === null) {
                continue;
            }
            $this->declared[$name] = true;
            $assigned[$name] = true;
            $code .= 'let mut ' . Rust::ident($name) . ": V = {$init};\n";
        }
        foreach ($requestVars as $name) {
            $assigned[$name] = true;
        }

        $this->collectShapes($stmts);
        $body = $this->stmts($stmts, $assigned, 'route');

        $declarations = '';
        foreach (array_keys($this->declared) as $name) {
            if (! array_key_exists($name, $params)) {
                $declarations .= 'let mut ' . Rust::ident($name) . ": V = V::Null;\n";
            }
        }

        return ['body' => $prelude . $code . $declarations . $body . "#[allow(unreachable_code)]\nReply::value(&V::Null, 200)\n", 'statics' => $this->statics];
    }

    /**
     * @param list<Stmt> $stmts
     */
    private function collectShapes(array $stmts): void
    {
        $assignments = [];
        foreach ((new NodeFinder())->find($stmts, fn (Node $n) => $n instanceof Expr\Assign || $n instanceof AssignOp || $n instanceof Expr\AssignRef) as $node) {
            $target = $node->var;
            while ($target instanceof Expr\ArrayDimFetch || $target instanceof Expr\PropertyFetch) {
                $target = $target->var;
            }
            if ($target instanceof Expr\Variable && is_string($target->name)) {
                $assignments[$target->name][] = $node;
            }
        }
        foreach ($assignments as $name => $nodes) {
            if (count($nodes) !== 1 || ! $nodes[0] instanceof Expr\Assign || ! $nodes[0]->var instanceof Expr\Variable) {
                continue;
            }
            $value = $nodes[0]->expr;
            $model = $value instanceof Expr\StaticCall || $value instanceof Expr\MethodCall ? QueryChainCompiler::modelOf($value) : null;
            if ($model !== null && $value->name instanceof Node\Identifier
                && in_array($value->name->toLowerString(), ['first', 'find', 'findorfail', 'firstorfail', 'create'], true)) {
                $this->modelVars[$name] = $model;

                continue;
            }
            if ($this->formValidated && $this->formShape !== null && $value instanceof Expr\MethodCall && $value->name instanceof Node\Identifier
                && $value->name->toLowerString() === 'validated' && $value->args === [] && $this->isRequest($value->var)) {
                $this->shapes[$name] = $this->formShape;

                continue;
            }
            $rules = $this->validationRules($value);
            if ($rules !== null && array_filter($rules, fn ($r) => ! in_array('Rule::Required', $r, true)) === []) {
                $this->shapes[$name] = array_map('strval', array_keys($rules));
            }
        }
    }

    /**
     * @param list<Stmt> $stmts
     * @param array<string, true> $assigned
     */
    private function stmts(array $stmts, array &$assigned, string $mode): string
    {
        $code = '';
        foreach ($stmts as $stmt) {
            $code .= $this->stmt($stmt, $assigned, $mode);
        }

        return $code;
    }

    /**
     * @param array<string, true> $assigned
     */
    private function stmt(Stmt $stmt, array &$assigned, string $mode): string
    {
        switch (true) {
            case $stmt instanceof Stmt\Nop:
                return '';
            case $stmt instanceof Stmt\Expression:
                return $this->statementExpr($stmt->expr, $assigned) . "\n";
            case $stmt instanceof Stmt\Return_:
                return $this->returnStmt($stmt->expr, $assigned, $mode);
            case $stmt instanceof Stmt\If_:
                $code = 'if ' . $this->cond($stmt->cond, $assigned) . " {\n";
                $branches = [];
                $inner = $assigned;
                $code .= $this->stmts($stmt->stmts, $inner, $mode);
                $branches[] = $inner;
                foreach ($stmt->elseifs as $elseif) {
                    $code .= '} else if ' . $this->cond($elseif->cond, $assigned) . " {\n";
                    $inner = $assigned;
                    $code .= $this->stmts($elseif->stmts, $inner, $mode);
                    $branches[] = $inner;
                }
                if ($stmt->else !== null) {
                    $code .= "} else {\n";
                    $inner = $assigned;
                    $code .= $this->stmts($stmt->else->stmts, $inner, $mode);
                    $branches[] = $inner;
                    $assigned = array_intersect_key(...$branches);
                }

                return $code . "}\n";
            case $stmt instanceof Stmt\Foreach_:
                return $this->foreachStmt($stmt, $assigned, $mode);
            case $stmt instanceof Stmt\While_:
                $inner = $assigned;
                $cond = $this->cond($stmt->cond, $assigned);

                return "while {$cond} {\n" . $this->stmts($stmt->stmts, $inner, $mode) . "}\n";
            case $stmt instanceof Stmt\For_:
                $code = '';
                foreach ($stmt->init as $init) {
                    $code .= $this->statementExpr($init, $assigned) . "\n";
                }
                if (count($stmt->cond) !== 1) {
                    throw new Unsupported('for loops need exactly one condition');
                }
                $inner = $assigned;
                $body = $this->stmts($stmt->stmts, $inner, $mode);
                $loop = '';
                foreach ($stmt->loop as $step) {
                    $loop .= $this->statementExpr($step, $inner) . "\n";
                }
                $cond = $this->cond($stmt->cond[0], $assigned);
                if ((new NodeFinder())->findFirstInstanceOf($stmt->stmts, Stmt\Continue_::class) !== null) {
                    throw new Unsupported('continue inside a for loop');
                }

                return $code . "while {$cond} {\n{$body}{$loop}}\n";
            case $stmt instanceof Stmt\Break_ && $stmt->num === null:
                return "break;\n";
            case $stmt instanceof Stmt\Continue_ && $stmt->num === null:
                return "continue;\n";
            case $stmt instanceof Stmt\Unset_:
                $code = '';
                foreach ($stmt->vars as $var) {
                    if (! $var instanceof Expr\ArrayDimFetch || $var->dim === null || ! $var->var instanceof Expr\Variable) {
                        throw new Unsupported('unset() is compiled for $array[$key] only');
                    }
                    $code .= '{ let __k = Key::of(' . $this->ref($var->dim, $assigned) . ')?; ' . $this->var($var->var, $assigned) . ".arr_mut()?.remove(&__k); }\n";
                }

                return $code;
            case $stmt instanceof Stmt\Throw_:
                return "return fallback(\"an exception is thrown\");\n";
        }

        throw new Unsupported('the statement ' . $stmt->getType() . ' is not compiled yet');
    }

    /**
     * @param array<string, true> $assigned
     */
    private function foreachStmt(Stmt\Foreach_ $stmt, array &$assigned, string $mode): string
    {
        if ($stmt->byRef || ! $stmt->valueVar instanceof Expr\Variable || ($stmt->keyVar !== null && ! $stmt->keyVar instanceof Expr\Variable)) {
            throw new Unsupported('foreach is compiled with plain $key => $value variables');
        }
        $n = ++$this->counter;
        $code = "for (__k{$n}, __v{$n}) in php::iterable(" . $this->ref($stmt->expr, $assigned) . ")?.iter() {\n";
        $code .= 'let _ = __k' . $n . ";\n";
        $inner = $assigned;
        $code .= $this->assignVar($stmt->valueVar, "__v{$n}.clone()", $inner) . "\n";
        if ($stmt->keyVar instanceof Expr\Variable) {
            $code .= $this->assignVar($stmt->keyVar, "__k{$n}.value()", $inner) . "\n";
        }
        $code .= $this->stmts($stmt->stmts, $inner, $mode);

        return $code . "}\n";
    }

    /**
     * @param array<string, true> $assigned
     */
    private function returnStmt(?Expr $expr, array &$assigned, string $mode): string
    {
        if ($mode === 'closure') {
            return 'return Ok(' . ($expr === null ? 'V::Null' : $this->val($expr, $assigned)) . ");\n";
        }
        if ($expr === null) {
            return "return Reply::value(&V::Null, 200);\n";
        }

        if ($expr instanceof Expr\MethodCall && $this->isResponseHelper($expr->var) && $expr->name instanceof Node\Identifier) {
            $args = $this->args($expr->args);
            switch ($expr->name->toLowerString()) {
                case 'json':
                    if ($args === [] || count($args) > 2) {
                        throw new Unsupported('response()->json() is compiled with data and an optional status');
                    }
                    $status = isset($args[1]) ? $this->status($args[1]) : 200;

                    return 'return Reply::json_value(' . $this->ref($args[0], $assigned) . ", {$status});\n";
                case 'nocontent':
                    if (count($args) > 1) {
                        throw new Unsupported('response()->noContent() with headers is not compiled');
                    }

                    return 'return Ok(Reply::no_content(' . (isset($args[0]) ? $this->status($args[0]) : 204) . "));\n";
            }
            throw new Unsupported('response()->' . $expr->name->toString() . '() is not compiled yet');
        }

        return 'return Reply::value(' . $this->ref($expr, $assigned) . ", 200);\n";
    }

    private function status(Expr $expr): int
    {
        $status = $this->constants->evaluate($expr);
        if (! is_int($status) || $status < 200 || $status > 599) {
            throw new Unsupported('response status codes must be constant integers');
        }

        return $status;
    }

    private function isResponseHelper(Expr $expr): bool
    {
        return $expr instanceof Expr\FuncCall && $expr->name instanceof Name && strtolower($expr->name->toString()) === 'response' && $expr->args === [];
    }

    /**
     * @param array<string, true> $assigned
     */
    private function statementExpr(Expr $expr, array &$assigned): string
    {
        switch (true) {
            case $expr instanceof Expr\Assign:
                if ($expr->var instanceof Expr\Variable) {
                    return $this->assignVar($expr->var, $this->val($expr->expr, $assigned), $assigned);
                }
                if ($expr->var instanceof Expr\ArrayDimFetch) {
                    return $this->selfUpdate($expr->var, $expr->expr, $assigned)
                        ?? $this->assignDim($expr->var, $this->val($expr->expr, $assigned), $assigned);
                }
                if ($expr->var instanceof Expr\PropertyFetch && $expr->var->name instanceof Node\Identifier) {
                    return '{ let __v = ' . $this->val($expr->expr, $assigned) . '; match ' . $this->ref($expr->var->var, $assigned)
                        . ' { V::Obj(o) if o.class == Class::Std => { o.props.borrow_mut().insert(Key::str(' . Rust::string($expr->var->name->toString()) . '), __v); } _ => return fallback("property assignment on a non-object"), } }';
                }
                throw new Unsupported('this assignment target is not compiled');
            case $expr instanceof AssignOp\Coalesce:
                $current = $this->coalesceLookup($expr->var, $assigned);

                return 'if (' . $current . ').is_none() { ' . $this->statementExpr(new Expr\Assign($expr->var, $expr->expr), $assigned) . ' }';
            case $expr instanceof AssignOp:
                $op = $this->binaryFunction(match (true) {
                    $expr instanceof AssignOp\Plus => '+', $expr instanceof AssignOp\Minus => '-', $expr instanceof AssignOp\Mul => '*',
                    $expr instanceof AssignOp\Div => '/', $expr instanceof AssignOp\Mod => '%', $expr instanceof AssignOp\Concat => '.',
                    default => throw new Unsupported('the compound assignment ' . $expr->getType() . ' is not compiled'),
                });

                return $this->update($expr->var, fn (string $current) => "{$op}(&{$current}, " . $this->ref($expr->expr, $assigned) . ')?', $assigned);
            case $expr instanceof Expr\PreInc || $expr instanceof Expr\PostInc:
                return $this->update($expr->var, fn (string $current) => "php::inc(&{$current})?", $assigned);
            case $expr instanceof Expr\PreDec || $expr instanceof Expr\PostDec:
                return $this->update($expr->var, fn (string $current) => "php::dec(&{$current})?", $assigned);
        }

        return 'let _ = ' . $this->val($expr, $assigned) . ';';
    }

    /**
     * @param array<string, true> $assigned
     */
    private function assignVar(Expr\Variable $var, string $value, array &$assigned): string
    {
        $name = $this->varName($var);
        if (isset($this->requestVars[$name])) {
            throw new Unsupported('reassigning the request variable');
        }
        $this->declared[$name] = true;
        $assigned[$name] = true;

        return Rust::ident($name) . " = {$value};";
    }

    /**
     * @param array<string, true> $assigned
     */
    private function assignDim(Expr\ArrayDimFetch $target, string $value, array &$assigned): string
    {
        [$root, $dims] = $this->dimPath($target);
        $code = "{ let __v = {$value};";
        $path = $this->var($root, $assigned, true);
        foreach ($dims as $i => $dim) {
            if ($dim === null) {
                if ($i !== count($dims) - 1) {
                    throw new Unsupported('[] is compiled as the last dimension only');
                }

                return $code . " {$path}.arr_mut()?.push(__v)?; }";
            }
            $code .= " let __k{$i} = Key::of(" . $this->ref($dim, $assigned) . ')?;';
            $path .= ".arr_mut()?.entry(__k{$i})";
            $path = "(*{$path})";
        }

        return $code . " {$path} = __v; }";
    }

    /**
     * `$a[$k] = ($a[$k] ?? constant) op $x` with one hash lookup per dimension instead of two
     * walks of the path. Only for side-effect-free paths, so the order of evaluation is unchanged.
     *
     * @param array<string, true> $assigned
     */
    private function selfUpdate(Expr\ArrayDimFetch $target, Expr $value, array &$assigned): ?string
    {
        $ops = [BinaryOp\Plus::class => 'php::add', BinaryOp\Minus::class => 'php::sub', BinaryOp\Mul::class => 'php::mul', BinaryOp\Concat::class => 'php::concat'];
        $op = $ops[$value::class] ?? null;
        if ($op === null || ! $value->left instanceof BinaryOp\Coalesce || ! $this->constants->isConstant($value->left->right)) {
            return null;
        }
        [$root, $dims] = $this->dimPath($target);
        if (in_array(null, $dims, true) || ! $this->samePath($target, $value->left->left) || ! $this->pure($target)) {
            return null;
        }
        $name = $this->varName($root);
        if (! isset($assigned[$name]) || isset($this->requestVars[$name])) {
            return null;
        }

        $code = '{ let __r = ' . $this->val($value->right, $assigned) . ';';
        $path = Rust::ident($name);
        foreach ($dims as $i => $dim) {
            $code .= " let __k{$i} = Key::of(" . $this->ref($dim, $assigned) . ')?;';
            $path = "(*{$path}.arr_mut()?.entry(__k{$i}))";
        }

        return $code . " let __slot = &mut {$path}; let __cur = if __slot.is_null() { " . $this->val($value->left->right, $assigned)
            . " } else { __slot.clone() }; *__slot = {$op}(&__cur, &__r)?; }";
    }

    private function samePath(Expr $a, Expr $b): bool
    {
        if ($a::class !== $b::class) {
            return false;
        }

        return match (true) {
            $a instanceof Expr\Variable => is_string($a->name) && $a->name === $b->name,
            $a instanceof Expr\ArrayDimFetch => $a->dim !== null && $b->dim !== null && $this->samePath($a->var, $b->var) && $this->samePath($a->dim, $b->dim),
            $a instanceof Expr\PropertyFetch => $a->name instanceof Node\Identifier && $b->name instanceof Node\Identifier
                && $a->name->toString() === $b->name->toString() && $this->samePath($a->var, $b->var),
            $a instanceof Scalar\String_, $a instanceof Scalar\Int_ => $a->value === $b->value,
            default => false,
        };
    }

    private function pure(Expr $expr): bool
    {
        return match (true) {
            $expr instanceof Expr\Variable => is_string($expr->name),
            $expr instanceof Expr\ArrayDimFetch => $expr->dim !== null && $this->pure($expr->var) && $this->pure($expr->dim),
            $expr instanceof Expr\PropertyFetch => $expr->name instanceof Node\Identifier && $this->pure($expr->var),
            $expr instanceof Scalar\String_, $expr instanceof Scalar\Int_ => true,
            default => false,
        };
    }

    /**
     * @param callable(string): string $compute
     * @param array<string, true> $assigned
     */
    private function update(Expr $target, callable $compute, array &$assigned): string
    {
        if ($target instanceof Expr\Variable) {
            $name = $this->varName($target);
            if (! isset($assigned[$name])) {
                throw new Unsupported("\${$name} may be undefined here");
            }

            return Rust::ident($name) . ' = ' . $compute(Rust::ident($name)) . ';';
        }
        if (! $target instanceof Expr\ArrayDimFetch || $target->dim === null) {
            throw new Unsupported('this compound assignment target is not compiled');
        }

        return $this->assignDim($target, $compute('php::dim(' . $this->ref($target->var, $assigned) . ', ' . $this->ref($target->dim, $assigned) . ')?'), $assigned);
    }

    /**
     * @return array{Expr\Variable, list<Expr|null>}
     */
    private function dimPath(Expr\ArrayDimFetch $target): array
    {
        $dims = [];
        $node = $target;
        while ($node instanceof Expr\ArrayDimFetch) {
            array_unshift($dims, $node->dim);
            $node = $node->var;
        }
        if (! $node instanceof Expr\Variable) {
            throw new Unsupported('array writes are compiled on variables only');
        }

        return [$node, $dims];
    }

    private function varName(Expr\Variable $var): string
    {
        if (! is_string($var->name) || $var->name === 'this') {
            throw new Unsupported('variable variables and $this are not compiled');
        }

        return $var->name;
    }

    /**
     * @param array<string, true> $assigned
     */
    private function var(Expr\Variable $var, array &$assigned, bool $forWrite = false): string
    {
        $name = $this->varName($var);
        if (isset($this->requestVars[$name])) {
            throw new Unsupported('the request object is used only through its methods');
        }
        if (! isset($assigned[$name])) {
            if (! $forWrite) {
                throw new Unsupported("\${$name} may be undefined here");
            }
            $assigned[$name] = true;
        }
        $this->declared[$name] = true;

        return Rust::ident($name);
    }

    /**
     * A Rust expression of type &V.
     *
     * @param array<string, true> $assigned
     */
    private function ref(Expr $expr, array &$assigned): string
    {
        if ($expr instanceof Expr\Variable) {
            return '&' . $this->var($expr, $assigned);
        }

        return '&(' . $this->val($expr, $assigned) . ')';
    }

    /**
     * A Rust boolean.
     *
     * @param array<string, true> $assigned
     */
    private function cond(Expr $expr, array &$assigned): string
    {
        return match (true) {
            $expr instanceof BinaryOp\BooleanAnd, $expr instanceof BinaryOp\LogicalAnd => '(' . $this->cond($expr->left, $assigned) . ' && ' . $this->cond($expr->right, $assigned) . ')',
            $expr instanceof BinaryOp\BooleanOr, $expr instanceof BinaryOp\LogicalOr => '(' . $this->cond($expr->left, $assigned) . ' || ' . $this->cond($expr->right, $assigned) . ')',
            $expr instanceof Expr\BooleanNot => '!' . $this->cond($expr->expr, $assigned),
            $expr instanceof BinaryOp\Identical => 'php::strict_eq(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?',
            $expr instanceof BinaryOp\NotIdentical => '!php::strict_eq(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?',
            $expr instanceof BinaryOp\Equal => 'php::loose_eq(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?',
            $expr instanceof BinaryOp\NotEqual => '!php::loose_eq(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?',
            $expr instanceof BinaryOp\Smaller => 'php::lt(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?',
            $expr instanceof BinaryOp\SmallerOrEqual => 'php::le(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?',
            $expr instanceof BinaryOp\Greater => 'php::gt(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?',
            $expr instanceof BinaryOp\GreaterOrEqual => 'php::ge(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?',
            $expr instanceof Expr\Isset_ => $this->isset($expr, $assigned),
            $expr instanceof Expr\Empty_ => '!(' . $this->coalesceLookup($expr->expr, $assigned) . ').is_some_and(|v| v.truthy())',
            $expr instanceof Expr\ConstFetch && strtolower($expr->name->toString()) === 'true' => 'true',
            $expr instanceof Expr\ConstFetch && strtolower($expr->name->toString()) === 'false' => 'false',
            default => '(' . $this->val($expr, $assigned) . ').truthy()',
        };
    }

    /**
     * @param array<string, true> $assigned
     */
    private function isset(Expr\Isset_ $expr, array &$assigned): string
    {
        $parts = array_map(fn (Expr $var) => '(' . $this->coalesceLookup($var, $assigned) . ').is_some()', $expr->vars);

        return '(' . implode(' && ', $parts) . ')';
    }

    /**
     * Rust Option<V>: the value for `??`, isset() and empty(), None when missing or null.
     *
     * @param array<string, true> $assigned
     */
    private function coalesceLookup(Expr $expr, array &$assigned): string
    {
        if ($expr instanceof Expr\Variable) {
            $name = $this->varName($expr);
            if (! isset($assigned[$name])) {
                throw new Unsupported("\${$name} may be undefined here");
            }

            return 'Some(' . Rust::ident($name) . '.clone()).filter(|v| !v.is_null())';
        }
        if ($expr instanceof Expr\ArrayDimFetch && $expr->dim !== null) {
            return '{ match ' . $this->coalesceLookup($expr->var, $assigned) . ' { Some(__b) => php::dim_opt(&__b, ' . $this->ref($expr->dim, $assigned) . ')?, None => None } }';
        }
        if ($expr instanceof Expr\PropertyFetch && $expr->name instanceof Node\Identifier) {
            return '{ match ' . $this->coalesceLookup($expr->var, $assigned) . ' { Some(__b) => php::prop_opt(&__b, ' . Rust::string($expr->name->toString()) . ')?, None => None } }';
        }

        return 'Some(' . $this->val($expr, $assigned) . ').filter(|v| !v.is_null())';
    }

    private function binaryFunction(string $op): string
    {
        return match ($op) {
            '+' => 'php::add', '-' => 'php::sub', '*' => 'php::mul', '/' => 'php::div', '%' => 'php::rem', '.' => 'php::concat',
        };
    }

    /**
     * A Rust expression of type V (owned).
     *
     * @param array<string, true> $assigned
     */
    private function val(Expr $expr, array &$assigned): string
    {
        if (! $expr instanceof Expr\Array_ && ! $expr instanceof Expr\Variable && $this->constants->isConstant($expr)) {
            return $this->constant($this->constants->evaluate($expr));
        }

        switch (true) {
            case $expr instanceof Expr\Variable:
                return $this->var($expr, $assigned) . '.clone()';
            case $expr instanceof Expr\Array_:
                return $this->arrayLiteral($expr, $assigned);
            case $expr instanceof Scalar\InterpolatedString:
                $code = 'V::str("")';
                foreach ($expr->parts as $part) {
                    $piece = $part instanceof Node\InterpolatedStringPart ? $this->constant($part->value) : $this->val($part, $assigned);
                    $code = "php::concat(&{$code}, &{$piece})?";
                }

                return $code;
            case $expr instanceof BinaryOp\Plus:
            case $expr instanceof BinaryOp\Minus:
            case $expr instanceof BinaryOp\Mul:
            case $expr instanceof BinaryOp\Div:
            case $expr instanceof BinaryOp\Mod:
            case $expr instanceof BinaryOp\Concat:
                $fn = $this->binaryFunction($expr->getOperatorSigil());

                return "{$fn}(" . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?';
            case $expr instanceof BinaryOp\Spaceship:
                return 'php::spaceship(' . $this->ref($expr->left, $assigned) . ', ' . $this->ref($expr->right, $assigned) . ')?';
            case $expr instanceof BinaryOp\Coalesce:
                return 'match ' . $this->coalesceLookup($expr->left, $assigned) . ' { Some(__c) => __c, None => ' . $this->val($expr->right, $assigned) . ' }';
            case $expr instanceof BinaryOp:
            case $expr instanceof Expr\BooleanNot:
            case $expr instanceof Expr\Isset_:
            case $expr instanceof Expr\Empty_:
                return 'V::Bool(' . $this->cond($expr, $assigned) . ')';
            case $expr instanceof Expr\UnaryMinus:
                return 'php::neg(' . $this->ref($expr->expr, $assigned) . ')?';
            case $expr instanceof Expr\UnaryPlus:
                return 'php::mul(' . $this->ref($expr->expr, $assigned) . ', &V::Int(1))?';
            case $expr instanceof Expr\Ternary:
                if ($expr->if === null) {
                    return '{ let __t = ' . $this->val($expr->cond, $assigned) . '; if __t.truthy() { __t } else { ' . $this->val($expr->else, $assigned) . ' } }';
                }

                return 'if ' . $this->cond($expr->cond, $assigned) . ' { ' . $this->val($expr->if, $assigned) . ' } else { ' . $this->val($expr->else, $assigned) . ' }';
            case $expr instanceof Cast\Int_:
                return 'V::Int(php::to_int(' . $this->ref($expr->expr, $assigned) . ')?)';
            case $expr instanceof Cast\Double:
                return 'V::Float(php::to_float(' . $this->ref($expr->expr, $assigned) . ')?)';
            case $expr instanceof Cast\String_:
                return 'V::Str(php::to_str(' . $this->ref($expr->expr, $assigned) . ')?)';
            case $expr instanceof Cast\Bool_:
                return 'V::Bool(' . $this->cond($expr->expr, $assigned) . ')';
            case $expr instanceof Expr\ArrayDimFetch:
                if ($expr->dim === null) {
                    throw new Unsupported('[] cannot be read');
                }

                return 'php::dim(' . $this->ref($expr->var, $assigned) . ', ' . $this->ref($expr->dim, $assigned) . ')?';
            case $expr instanceof Expr\PropertyFetch && $expr->name instanceof Node\Identifier:
                return 'php::prop(' . $this->ref($expr->var, $assigned) . ', ' . Rust::string($expr->name->toString()) . ')?';
            case $expr instanceof Expr\FuncCall:
                return $this->funcCall($expr, $assigned);
            case $expr instanceof Expr\MethodCall:
                return $this->methodCall($expr, $assigned);
            case $expr instanceof Expr\StaticCall:
                if (QueryChainCompiler::isChain($expr)) {
                    return $this->query($expr, $assigned);
                }
                $model = QueryChainCompiler::modelOf($expr);
                if ($model !== null && $expr->name instanceof Node\Identifier && $expr->name->toLowerString() === 'create') {
                    $args = $this->args($expr->args);
                    if (count($args) !== 1) {
                        throw new Unsupported('create() is compiled with one array');
                    }

                    return $this->queries->create($model, $args[0], $this->leafValue($assigned), $this->leafShape($assigned), $this->registrar());
                }
                if ($model !== null) {
                    return $this->query($expr, $assigned);
                }
                break;
            case $expr instanceof Expr\Throw_:
                return '{ return fallback("an exception is thrown"); }';
        }

        throw new Unsupported('the expression ' . $expr->getType() . ' is not compiled yet');
    }

    private function constant(mixed $value): string
    {
        return match (true) {
            $value === null => 'V::Null',
            is_bool($value) => 'V::Bool(' . ($value ? 'true' : 'false') . ')',
            is_int($value) => 'V::Int(' . Rust::int($value) . ')',
            is_float($value) => is_finite($value) ? 'V::Float(' . var_export($value, true) . '_f64)' : throw new Unsupported('INF and NAN constants are not compiled'),
            is_string($value) => 'V::bytes(' . Rust::bytes($value) . ')',
            is_array($value) => $this->constantArray($value),
            default => throw new Unsupported('constants of this type are not compiled'),
        };
    }

    /**
     * @param array<mixed> $value
     */
    private function constantArray(array $value): string
    {
        $code = '{ let mut __a = Arr::with_capacity(' . count($value) . ');';
        foreach ($value as $key => $item) {
            $k = is_int($key) ? 'Key::I(' . Rust::int($key) . ')' : 'Key::from_bytes(' . Rust::bytes($key) . ')';
            $code .= " __a.insert({$k}, " . $this->constant($item) . ');';
        }

        return $code . ' V::arr(__a) }';
    }

    /**
     * @param array<string, true> $assigned
     */
    private function arrayLiteral(Expr\Array_ $expr, array &$assigned): string
    {
        $code = '{ let mut __a = Arr::with_capacity(' . count($expr->items) . ');';
        foreach ($expr->items as $item) {
            if ($item === null || $item->byRef || $item->unpack) {
                throw new Unsupported('spread and by-reference array items are not compiled');
            }
            $value = $this->val($item->value, $assigned);
            if ($item->key === null) {
                $code .= " __a.push({$value})?;";
            } else {
                $code .= ' { let __k = Key::of(' . $this->ref($item->key, $assigned) . ")?; __a.insert(__k, {$value}); }";
            }
        }

        return $code . ' V::arr(__a) }';
    }

    /**
     * @param array<Node\Arg|Node\VariadicPlaceholder> $args
     * @return list<Expr>
     */
    private function args(array $args): array
    {
        return array_map(fn ($arg) => $arg instanceof Arg && ! $arg->unpack && $arg->name === null && ! $arg->byRef
            ? $arg->value
            : throw new Unsupported('named, spread and by-reference arguments are not compiled'), $args);
    }

    /**
     * @param array<string, true> $assigned
     */
    private function funcCall(Expr\FuncCall $expr, array &$assigned): string
    {
        if (! $expr->name instanceof Name) {
            throw new Unsupported('dynamic function calls are not compiled');
        }
        $name = strtolower(ltrim($expr->name->toString(), '\\'));
        if (str_contains($name, '\\')) {
            throw new Unsupported("the function {$name}() is not compiled");
        }
        $args = $this->args($expr->args);
        $refs = fn () => array_map(fn (Expr $a) => $this->ref($a, $assigned), $args);

        if (isset(self::SIMPLE_FUNCTIONS[$name])) {
            [$arity, $fn] = self::SIMPLE_FUNCTIONS[$name];
            if (count($args) !== $arity) {
                throw new Unsupported("{$name}() is compiled with {$arity} argument(s)");
            }

            return "{$fn}(" . implode(', ', $refs()) . ')?';
        }
        if (isset(self::PURE_TYPE_CHECKS[$name]) && count($args) === 1) {
            return self::PURE_TYPE_CHECKS[$name] . '(' . $refs()[0] . ')';
        }

        switch ($name) {
            case 'max':
            case 'min':
                return "func::{$name}(&[" . implode(', ', array_map(fn (Expr $a) => $this->val($a, $assigned), $args)) . '])?';
            case 'array_merge':
                return 'func::array_merge(&[' . implode(', ', array_map(fn (Expr $a) => $this->val($a, $assigned), $args)) . '])?';
            case 'substr':
                if (count($args) < 2 || count($args) > 3) {
                    throw new Unsupported('substr() is compiled with 2 or 3 arguments');
                }
                $r = $refs();

                return "func::substr({$r[0]}, {$r[1]}, " . (isset($r[2]) ? "Some({$r[2]})" : 'None') . ')?';
            case 'array_slice':
                if (count($args) < 2 || count($args) > 4) {
                    throw new Unsupported('array_slice() is compiled with 2 to 4 arguments');
                }
                $r = $refs();
                $preserve = isset($args[3]) ? $this->constantBool($args[3]) : false;

                return "func::array_slice({$r[0]}, {$r[1]}, " . (isset($r[2]) ? "Some({$r[2]})" : 'None') . ', ' . ($preserve ? 'true' : 'false') . ')?';
            case 'array_reverse':
                $r = $refs();

                return "func::array_reverse({$r[0]}, " . (isset($args[1]) && $this->constantBool($args[1]) ? 'true' : 'false') . ')?';
            case 'in_array':
                $r = $refs();

                return "func::in_array({$r[0]}, {$r[1]}, " . (isset($args[2]) && $this->constantBool($args[2]) ? 'true' : 'false') . ')?';
            case 'round':
                $r = $refs();

                return "func::round({$r[0]}, " . (isset($r[1]) ? "Some({$r[1]})" : 'None') . ')?';
            case 'sort':
            case 'rsort':
            case 'asort':
            case 'arsort':
            case 'ksort':
            case 'krsort':
                if (count($args) !== 1 || ! $args[0] instanceof Expr\Variable) {
                    throw new Unsupported("{$name}() is compiled on a variable without flags");
                }
                $fn = ['sort' => 'sort', 'rsort' => 'sort', 'asort' => 'asort', 'arsort' => 'asort', 'ksort' => 'ksort', 'krsort' => 'ksort'][$name];
                $reverse = in_array($name, ['rsort', 'arsort', 'krsort'], true) ? 'true' : 'false';

                return "func::{$fn}(&mut " . $this->var($args[0], $assigned) . ", {$reverse})?";
            case 'usort':
            case 'uasort':
            case 'uksort':
                if (count($args) !== 2 || ! $args[0] instanceof Expr\Variable) {
                    throw new Unsupported("{$name}() is compiled on a variable with a closure");
                }
                $target = $this->var($args[0], $assigned);
                $closure = $this->closure($args[1], 2, $assigned, $this->varName($args[0]));

                return $name === 'uksort'
                    ? "func::uksort(&mut {$target}, {$closure})?"
                    : "func::usort(&mut {$target}, {$closure}, " . ($name === 'uasort' ? 'true' : 'false') . ')?';
            case 'array_map':
                if (count($args) !== 2) {
                    throw new Unsupported('array_map() is compiled with one array');
                }

                return 'func::array_map(' . $this->closure($args[0], 1, $assigned) . ', ' . $this->ref($args[1], $assigned) . ')?';
            case 'array_filter':
                if (count($args) === 1) {
                    return 'func::array_filter(' . $this->ref($args[0], $assigned) . ', None)?';
                }
                if (count($args) !== 2) {
                    throw new Unsupported('array_filter() modes are not compiled');
                }

                return 'func::array_filter(' . $this->ref($args[0], $assigned) . ', Some(&' . $this->closure($args[1], 1, $assigned) . '))?';
            case 'preg_split':
            case 'preg_match':
            case 'preg_replace':
                return $this->preg($name, $args, $assigned);
            case 'now':
                if ($args !== []) {
                    throw new Unsupported('now() with a timezone is not compiled');
                }
                if (config('app.timezone') !== 'UTC') {
                    throw new Unsupported('now() is compiled for the UTC timezone');
                }

                return 'V::Date(php::now_micros())';
            case 'abort':
            case 'abort_if':
            case 'abort_unless':
                if ($name === 'abort') {
                    return '{ return fallback("abort"); }';
                }
                $test = $this->cond($args[0] ?? throw new Unsupported("{$name}() needs a condition"), $assigned);

                return '{ if ' . ($name === 'abort_if' ? $test : "!{$test}") . ' { return fallback("abort"); } V::Null }';
        }

        throw new Unsupported("the function {$name}() is not compiled yet");
    }

    private function constantBool(Expr $expr): bool
    {
        $value = $this->constants->evaluate($expr);
        if (! is_bool($value)) {
            throw new Unsupported('this argument must be a constant true or false');
        }

        return $value;
    }

    /**
     * @param list<Expr> $args
     * @param array<string, true> $assigned
     */
    private function preg(string $name, array $args, array &$assigned): string
    {
        $pattern = isset($args[0]) ? $this->constants->evaluate($args[0]) : null;
        if (! is_string($pattern)) {
            throw new Unsupported("{$name}() is compiled with a constant pattern");
        }
        $regex = $this->regex($pattern);

        switch ($name) {
            case 'preg_split':
                $limit = isset($args[2]) ? $this->constants->evaluate($args[2]) : -1;
                $flags = isset($args[3]) ? $this->constants->evaluate($args[3]) : 0;
                if (! in_array($limit, [-1, 0, null], true) || ! in_array($flags, [0, PREG_SPLIT_NO_EMPTY], true) || count($args) < 2) {
                    throw new Unsupported('preg_split() is compiled without a limit and with PREG_SPLIT_NO_EMPTY at most');
                }
                if (@preg_match($pattern, '') === 1) {
                    throw new Unsupported('preg_split() with a pattern that matches empty strings');
                }

                $table = $this->byteClassTable($pattern);
                if ($table !== null) {
                    $name = $this->prefix . '_SPLIT' . (++$this->counter);
                    $this->statics[] = "static {$name}: [bool; 256] = [" . implode(', ', array_map(fn (bool $b) => $b ? 'true' : 'false', $table)) . '];';

                    return "func::split_bytes(&{$name}, " . $this->ref($args[1], $assigned) . ', ' . ($flags ? 'true' : 'false') . ')?';
                }

                return "func::preg_split(&{$regex}, " . $this->ref($args[1], $assigned) . ', ' . ($flags ? 'true' : 'false') . ')?';
            case 'preg_match':
                if (count($args) !== 2) {
                    throw new Unsupported('preg_match() with captures is not compiled');
                }

                return "func::preg_match(&{$regex}, " . $this->ref($args[1], $assigned) . ')?';
            default:
                if (count($args) !== 3) {
                    throw new Unsupported('preg_replace() is compiled with three arguments');
                }

                return "func::preg_replace(&{$regex}, " . $this->ref($args[1], $assigned) . ', ' . $this->ref($args[2], $assigned) . ')?';
        }
    }

    /**
     * For a pattern that is a single one-byte atom repeated with `+` (`/[^a-z]+/`, `/\s+/`) and
     * no UTF-8 mode, the delimiter bytes, asked of PHP's PCRE one byte at a time.
     *
     * @return list<bool>|null
     */
    private function byteClassTable(string $pattern): ?array
    {
        $delimiter = $pattern[0];
        $end = strrpos($pattern, $delimiter);
        if ($end === false || $end === 0 || ! preg_match('/[\/#~!%@|]/', $delimiter)) {
            return null;
        }
        $body = substr($pattern, 1, $end - 1);
        $flags = substr($pattern, $end + 1);
        if (preg_match('/[^imsxD]/', $flags) || ! preg_match('/^(?:\[\^?\]?(?:\\\\.|[^\]\\\\])*\]|\\\\[sSdDwWhHvV]|\.)\+$/', $body)) {
            return null;
        }

        $atom = $delimiter . '^(?:' . substr($body, 0, -1) . ')\z' . $delimiter . $flags;
        $table = [];
        for ($byte = 0; $byte < 256; $byte++) {
            $match = @preg_match($atom, chr($byte));
            if ($match === false) {
                return null;
            }
            $table[] = $match === 1;
        }

        return $table;
    }

    /**
     * Translates a PCRE pattern to the regex crate when both engines agree on its meaning,
     * and returns the expression of a lazily compiled static.
     */
    private function regex(string $pattern): string
    {
        if (@preg_match($pattern, '') === false) {
            throw new Unsupported('the regular expression is invalid');
        }
        $delimiter = $pattern[0];
        $closing = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$delimiter] ?? $delimiter;
        $end = strrpos($pattern, $closing);
        $body = substr($pattern, 1, $end - 1);
        $flags = substr($pattern, $end + 1);
        if (preg_match('/[^imsxuUD]/', $flags)) {
            throw new Unsupported("the regular expression flags {$flags} are not compiled");
        }
        if (preg_match('/\(\?[=!<>|R0-9P&]|\(\?<[=!]|\\\\[1-9gkKhHRXZCGQEN]|[+*?}]\+/', $body)) {
            throw new Unsupported('lookarounds, backreferences and PCRE-only escapes are not compiled');
        }
        if (! str_contains($flags, 'D') && preg_match('/(?<!\\\\)\$/', preg_replace('/\[(?:\\\\.|[^\]])*\]/', '', $body))) {
            throw new Unsupported('$ in a pattern without the D flag is not compiled');
        }
        if ($delimiter !== '/' && str_contains($body, '\\' . $delimiter)) {
            $body = str_replace('\\' . $delimiter, preg_quote($delimiter, '/'), $body);
        }
        $body = str_replace('\\/', '/', $body);

        $inline = '';
        foreach (['i', 'm', 's', 'x', 'U'] as $flag) {
            if (str_contains($flags, $flag)) {
                $inline .= $flag;
            }
        }
        $unicode = str_contains($flags, 'u');
        $source = ($inline !== '' ? "(?{$inline})" : '') . $body;

        $name = $this->prefix . '_RE' . (++$this->counter);
        $this->statics[] = "static {$name}: std::sync::LazyLock<regex::bytes::Regex> = std::sync::LazyLock::new(|| regex::bytes::RegexBuilder::new("
            . Rust::string($source) . ').unicode(' . ($unicode ? 'true' : 'false') . ').build().expect("regex translated at build time"));';

        return $name;
    }

    /**
     * @param array<string, true> $assigned
     */
    private function closure(Expr $expr, int $arity, array &$assigned, ?string $mutated = null): string
    {
        if (! $expr instanceof Expr\ArrowFunction && ! $expr instanceof Expr\Closure) {
            throw new Unsupported('callbacks are compiled as inline closures');
        }
        if ($expr->byRef || count($expr->params) !== $arity) {
            throw new Unsupported("callbacks are compiled with {$arity} parameter(s)");
        }
        if ($expr instanceof Expr\Closure) {
            foreach ($expr->uses as $use) {
                if ($use->byRef) {
                    throw new Unsupported('closures with use (&$var) are not compiled');
                }
            }
        }

        $inner = $assigned;
        $params = [];
        $binds = '';
        foreach ($expr->params as $i => $param) {
            if ($param->byRef || $param->variadic || ! $param->var instanceof Expr\Variable || ! is_string($param->var->name) || $param->type !== null && ! $param->type instanceof Node\Identifier) {
                throw new Unsupported('callback parameters are compiled without references, variadics or class types');
            }
            $params[] = "__p{$i}: &V";
            $binds .= 'let ' . Rust::ident($param->var->name) . ": V = __p{$i}.clone(); ";
            $inner[$param->var->name] = true;
        }
        $used = (new NodeFinder())->findInstanceOf($expr instanceof Expr\ArrowFunction ? [$expr->expr] : $expr->stmts, Expr\Variable::class);
        foreach ($used as $var) {
            if ($mutated !== null && $var->name === $mutated) {
                throw new Unsupported('a sort callback that reads the array being sorted');
            }
        }

        if ($expr instanceof Expr\ArrowFunction) {
            $body = 'Ok(' . $this->val($expr->expr, $inner) . ')';
        } else {
            $closureAssigned = array_intersect_key($inner, array_flip(array_merge(
                array_map(fn ($u) => $u->var->name, $expr->uses),
                array_map(fn ($p) => $p->var->name, $expr->params),
            )));
            $body = $this->stmts($expr->stmts, $closureAssigned, 'closure') . 'Ok(V::Null)';
        }

        return '|' . implode(', ', $params) . "| -> php::R<V> { {$binds}{$body} }";
    }

    /**
     * @param array<string, true> $assigned
     */
    private function methodCall(Expr\MethodCall $expr, array &$assigned): string
    {
        if (QueryChainCompiler::isChain($expr) || QueryChainCompiler::modelOf($expr) !== null) {
            return $this->query($expr, $assigned);
        }
        if (! $expr->name instanceof Node\Identifier) {
            throw new Unsupported('dynamic method calls are not compiled');
        }
        $method = $expr->name->toLowerString();
        $args = $this->args($expr->args);

        if ($expr->var instanceof Expr\Variable && is_string($expr->var->name) && isset($this->modelVars[$expr->var->name])) {
            $class = $this->modelVars[$expr->var->name];
            $target = $this->var($expr->var, $assigned);
            if ($method === 'update' && count($args) === 1) {
                return $this->queries->update($class, $target, $args[0], $this->leafValue($assigned), $this->leafShape($assigned), $this->registrar());
            }
            if ($method === 'delete' && $args === []) {
                return $this->queries->delete($class, $target, $this->registrar());
            }
            throw new Unsupported("the model method {$expr->name->toString()}() is not compiled yet");
        }

        if ($this->isRequest($expr->var)) {
            switch ($method) {
                case 'query':
                case 'input':
                    if (count($args) < 1 || count($args) > 2) {
                        throw new Unsupported("\$request->{$method}() is compiled with a key and an optional default");
                    }
                    $default = isset($args[1]) ? $this->val($args[1], $assigned) : 'V::Null';
                    $fn = $method === 'query' ? 'query_value' : 'input';

                    return '{ let __k = ' . $this->val($args[0], $assigned) . "; ctx.{$fn}(&__k, {$default})? }";
                case 'all':
                    return 'ctx.all()?';
                case 'validate':
                    $rules = count($args) === 1 ? $this->validationRules($expr, $raw) : null;
                    if ($rules === null) {
                        throw new Unsupported('$request->validate() is compiled with a constant array of supported rules');
                    }
                    return $this->validation($rules, $raw);
                case 'validated':
                    if (! $this->formValidated || count($args) > 2) {
                        throw new Unsupported('$request->validated() is compiled in controllers that take a FormRequest');
                    }
                    if ($args === []) {
                        return '__validated.clone()';
                    }
                    $key = $this->constants->evaluate($args[0]);
                    if (! is_string($key) || str_contains($key, '.')) {
                        throw new Unsupported('$request->validated() is compiled with a constant key without dots');
                    }

                    return 'php::dim_opt(&__validated, &V::str(' . Rust::string($key) . '))?.unwrap_or_else(|| ' . (isset($args[1]) ? $this->val($args[1], $assigned) : 'V::Null') . ')';
            }
            throw new Unsupported("\$request->{$method}() is not compiled yet");
        }

        if ($expr->var instanceof Expr\FuncCall && $expr->var->name instanceof Name && strtolower($expr->var->name->toString()) === 'now' && $expr->var->args === [] && $args === []) {
            $now = $this->funcCall($expr->var, $assigned);
            if ($method === 'toiso8601string') {
                return "{ let V::Date(__d) = {$now} else { unreachable!() }; V::str(&php::date_iso(__d)) }";
            }
            if ($method === 'todatetimestring') {
                return "{ let V::Date(__d) = {$now} else { unreachable!() }; V::str(&php::date_sql(__d)) }";
            }
        }

        throw new Unsupported("the method {$expr->name->toString()}() is not compiled yet");
    }

    /**
     * A Rust expression of the validated data; on failure it returns the 422 response, or hands
     * the request to PHP when the app renders validation errors its own way.
     *
     * @param array<string, list<string>> $rules field => Rust rule expressions
     * @param array<string, list<string>> $raw field => rule strings
     */
    public function validation(array $rules, array $raw): string
    {
        $list = [];
        foreach ($rules as $field => $fieldRules) {
            $list[] = '(' . Rust::string((string) $field) . ', &[' . implode(', ', $fieldRules) . '][..])';
        }

        $call = 'validate(&ctx.all()?, &[' . implode(', ', $list) . '])?';
        $messages = ValidationMessages::for($raw);
        if ($messages === null) {
            return "match {$call} { Ok(__v) => __v, Err(_) => return fallback(\"validation failed\") }";
        }
        $strings = fn (array $list) => '&[' . implode(', ', array_map(fn (string $m) => Rust::string($m), $list)) . ']';

        return "match {$call} { Ok(__v) => __v, Err(__f) => return ctx.invalid(&__f, " . $strings($messages['fields']) . ', &['
            . implode(', ', array_map(fn (array $m) => $strings($m) . '[..]', $messages['messages'])) . '], ' . $strings($messages['more']) . ') }';
    }

    private function isRequest(Expr $expr): bool
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name) && isset($this->requestVars[$expr->name])) {
            return true;
        }

        return $expr instanceof Expr\FuncCall && $expr->name instanceof Name && strtolower($expr->name->toString()) === 'request' && $expr->args === [];
    }

    /**
     * @return array<string, list<string>>|null field => Rust rule expressions
     */
    private function validationRules(Expr $expr, ?array &$raw = null): ?array
    {
        $raw = [];
        if (! $expr instanceof Expr\MethodCall || ! $expr->name instanceof Node\Identifier || $expr->name->toLowerString() !== 'validate' || ! $this->isRequest($expr->var) || count($expr->args) !== 1 || ! $expr->args[0] instanceof Arg) {
            return null;
        }
        try {
            $rules = $this->constants->evaluate($expr->args[0]->value);
        } catch (Unsupported) {
            return null;
        }
        if (! is_array($rules)) {
            return null;
        }

        return $this->compileRules($rules, $raw);
    }

    /**
     * @param array<mixed> $rules a constant rules array as written in PHP
     * @param array<string, list<string>>|null $raw the same rules, normalized
     * @return array<string, list<string>>|null field => Rust rule expressions
     */
    public function compileRules(array $rules, ?array &$raw = null): ?array
    {
        $raw = [];
        $compiled = [];
        foreach ($rules as $field => $fieldRules) {
            $field = (string) $field;
            if ($field === '' || strpbrk($field, '.*') !== false) {
                return null;
            }
            $list = is_string($fieldRules) ? explode('|', $fieldRules) : $fieldRules;
            if (! is_array($list)) {
                return null;
            }
            $compiled[$field] = [];
            foreach ($list as $rule) {
                if (! is_string($rule)) {
                    return null;
                }
                [$ruleName, $parameter] = array_pad(explode(':', $rule, 2), 2, null);
                $rust = match (strtolower(trim($ruleName))) {
                    'required' => 'Rule::Required', 'nullable' => 'Rule::Nullable', 'sometimes' => 'Rule::Sometimes', 'bail' => 'Rule::Bail',
                    'string' => 'Rule::String', 'integer' => 'Rule::Integer', 'numeric' => 'Rule::Numeric', 'boolean', 'bool' => 'Rule::Boolean',
                    'array' => $parameter === null ? 'Rule::Array' : null,
                    'max', 'min' => is_numeric($parameter) ? 'Rule::' . ucfirst(strtolower(trim($ruleName))) . '(' . var_export((float) $parameter, true) . '_f64)' : null,
                    default => null,
                };
                if ($rust === null) {
                    return null;
                }
                $compiled[$field][] = $rust;
                $raw[$field][] = $rule;
            }
        }

        return $compiled;
    }

    /**
     * @param array<string, true> $assigned
     */
    private function query(Expr $expr, array &$assigned): string
    {
        return $this->queries->compile($expr, $this->leafValue($assigned), $this->leafShape($assigned), $this->registrar());
    }

    /**
     * @param array<string, true> $assigned
     * @return Closure(Expr): string
     */
    private function leafValue(array &$assigned): Closure
    {
        return function (Expr $leaf) use (&$assigned): string {
            return $this->val($leaf, $assigned);
        };
    }

    /**
     * The fields of validated input with a known set of keys, each as a Rust V expression.
     *
     * @param array<string, true> $assigned
     * @return Closure(Expr): (array<string, string>|null)
     */
    private function leafShape(array &$assigned): Closure
    {
        $shapes = $this->shapes;

        return function (Expr $leaf) use ($shapes, &$assigned): ?array {
            $source = null;
            $fields = null;
            if ($leaf instanceof Expr\Variable && is_string($leaf->name) && isset($shapes[$leaf->name]) && isset($assigned[$leaf->name])) {
                [$source, $fields] = [Rust::ident($leaf->name), $shapes[$leaf->name]];
            } elseif ($this->formShape !== null && $leaf instanceof Expr\MethodCall && $leaf->name instanceof Node\Identifier
                && $leaf->name->toLowerString() === 'validated' && $leaf->args === [] && $this->isRequest($leaf->var)) {
                [$source, $fields] = ['__validated', $this->formShape];
            }
            if ($source === null) {
                return null;
            }
            $out = [];
            foreach ($fields as $field) {
                $out[$field] = 'php::dim(&' . $source . ', &V::str(' . Rust::string($field) . '))?';
            }

            return $out;
        };
    }

    /**
     * @return Closure(string): string registers `static NAME: Model = definition;` and returns NAME
     */
    private function registrar(): Closure
    {
        return function (string $definition): string {
            $name = $this->prefix . '_MODEL' . (++$this->counter);
            $this->statics[] = "static {$name}: Model = {$definition};";

            return $name;
        };
    }
}
