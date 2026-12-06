<?php

declare(strict_types=1);

namespace Arknox\Native;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

final class Analyzer
{
    public const BUILTINS = [
        'intdiv' => [['int', 'int'], 'int'],
        'abs' => [['int'], 'int'],
        'min' => [['int', 'int'], 'int'],
        'max' => [['int', 'int'], 'int'],
    ];

    private const ARITHMETIC = [
        BinaryOp\Plus::class => '+',
        BinaryOp\Minus::class => '-',
        BinaryOp\Mul::class => '*',
        BinaryOp\Mod::class => '%',
        BinaryOp\BitwiseAnd::class => '&',
        BinaryOp\BitwiseOr::class => '|',
        BinaryOp\BitwiseXor::class => '^',
        BinaryOp\ShiftLeft::class => '<<',
        BinaryOp\ShiftRight::class => '>>',
    ];

    private const ORDERING = [
        BinaryOp\Smaller::class => '<',
        BinaryOp\SmallerOrEqual::class => '<=',
        BinaryOp\Greater::class => '>',
        BinaryOp\GreaterOrEqual::class => '>=',
    ];

    private const EQUALITY = [
        BinaryOp\Identical::class => '===',
        BinaryOp\NotIdentical::class => '!==',
        BinaryOp\Equal::class => '==',
        BinaryOp\NotEqual::class => '!=',
    ];

    public const ASSIGN_OPS = [
        AssignOp\Plus::class => BinaryOp\Plus::class,
        AssignOp\Minus::class => BinaryOp\Minus::class,
        AssignOp\Mul::class => BinaryOp\Mul::class,
        AssignOp\Mod::class => BinaryOp\Mod::class,
        AssignOp\BitwiseAnd::class => BinaryOp\BitwiseAnd::class,
        AssignOp\BitwiseOr::class => BinaryOp\BitwiseOr::class,
        AssignOp\BitwiseXor::class => BinaryOp\BitwiseXor::class,
        AssignOp\ShiftLeft::class => BinaryOp\ShiftLeft::class,
        AssignOp\ShiftRight::class => BinaryOp\ShiftRight::class,
    ];

    /** @var array<int, Diagnostic> */
    private array $diagnostics = [];

    /** @var array<string, FunctionInfo> */
    private array $functions = [];

    private ?FunctionInfo $current = null;

    /** @var array<int, array{breaks: bool, continues: bool}> */
    private array $loops = [];

    public function __construct(private readonly string $file)
    {
    }

    /**
     * @param array<int, Stmt> $ast
     * @return array{array<string, FunctionInfo>, array<int, Diagnostic>}
     */
    public function analyze(array $ast, bool $requireMain): array
    {
        $this->checkTopLevel($ast);

        foreach ($this->functions as $function) {
            $this->checkFunction($function);
        }

        if ($requireMain && !isset($this->functions['main'])) {
            $this->diagnostics[] = new Diagnostic('error', 'E0601', '`main` function not found in crate', $this->file, 0, 0, 'consider adding a `main` function',
                'add `function main(): int { return 0; }` — its return value becomes the process exit code');
        }
        if ($requireMain && isset($this->functions['main']) && $this->functions['main']->params !== []) {
            $this->error('E0580', '`main` function has wrong type', $this->functions['main']->node, 'expected no parameters');
        }

        return [$this->functions, $this->diagnostics];
    }

    /**
     * @param array<int, Stmt> $ast
     */
    private function checkTopLevel(array $ast): void
    {
        $strict = false;
        foreach ($ast as $stmt) {
            if ($stmt instanceof Stmt\Declare_) {
                foreach ($stmt->declares as $declare) {
                    if ($declare->key->toString() === 'strict_types' && $declare->value instanceof Scalar\Int_ && $declare->value->value === 1) {
                        $strict = true;
                    }
                }
                continue;
            }
            if ($stmt instanceof Stmt\Nop) {
                continue;
            }
            if ($stmt instanceof Stmt\Function_) {
                $this->declareFunction($stmt);
                continue;
            }
            $this->error('E0658', 'only function declarations are allowed at the top level of a native module', $stmt,
                'statement not allowed here', 'move this code into a function such as `main()`');
        }

        if (!$strict) {
            $this->diagnostics[] = new Diagnostic('error', 'E0001', 'native modules must declare `declare(strict_types=1);`', $this->file, 0, 4,
                'missing strict types declaration', 'add `declare(strict_types=1);` after `<?php`');
        }
    }

    private function declareFunction(Stmt\Function_ $node): void
    {
        $name = $node->name->toString();
        if (isset($this->functions[$name]) || isset(self::BUILTINS[$name])) {
            $this->error('E0428', "the name `{$name}` is defined multiple times", $node->name, "`{$name}` redefined here");
            return;
        }
        if ($node->byRef) {
            $this->error('E0658', 'functions returning by reference are not supported', $node->name);
        }

        $params = [];
        foreach ($node->params as $param) {
            $paramName = $param->var instanceof Variable && is_string($param->var->name) ? $param->var->name : '?';
            if ($param->default !== null || $param->byRef || $param->variadic) {
                $this->error('E0658', 'default, by-reference and variadic parameters are not supported', $param);
            }
            $type = $this->declaredType($param->type, $param, false);
            $params[] = ['name' => $paramName, 'type' => $type ?? 'int'];
        }

        $returnType = $this->declaredType($node->returnType, $node->name, true) ?? 'int';
        $this->functions[$name] = new FunctionInfo($name, $params, $returnType, $node);
    }

    private function declaredType(?Node $type, Node $at, bool $allowVoid): ?string
    {
        if ($type === null) {
            $this->error('E0282', 'type annotations needed', $at, 'cannot infer type', 'every parameter and return value needs an explicit `int` or `bool` type');
            return null;
        }
        $name = $type instanceof Identifier ? $type->toLowerString() : '';
        if ($name === 'int' || $name === 'bool' || ($allowVoid && $name === 'void')) {
            return $name;
        }
        $this->error('E0412', 'unsupported type in native code', $type, 'only `int`, `bool`' . ($allowVoid ? ' and `void`' : '') . ' are supported');

        return null;
    }

    private function checkFunction(FunctionInfo $function): void
    {
        $this->current = $function;
        $this->loops = [];
        $assigned = [];

        foreach ($function->params as $i => $param) {
            $function->locals[$param['name']] = ['slot' => count($function->locals), 'type' => $param['type'], 'reads' => 0, 'node' => $function->node->params[$i]];
            $assigned[$param['name']] = true;
        }

        [, $terminates] = $this->checkBlock($function->node->stmts, $assigned);

        if (!$terminates && $function->returnType !== 'void') {
            $this->error('E0308', 'mismatched types', $function->node->returnType ?? $function->node->name,
                "expected `{$function->returnType}`, found `void`",
                'this function can reach its end without returning a value; add a `return` on every path');
        }

        foreach ($function->locals as $name => $local) {
            if ($local['reads'] === 0 && !str_starts_with($name, '_')) {
                $this->warning('unused_variables', "unused variable: `\${$name}`", $local['node'], '',
                    "if this is intentional, prefix it with an underscore: `\$_{$name}`");
            }
        }
        $this->current = null;
    }

    /**
     * @param array<int, Stmt> $stmts
     * @param array<string, true> $assigned
     * @return array{array<string, true>, bool}
     */
    private function checkBlock(array $stmts, array $assigned): array
    {
        $terminated = false;
        foreach ($stmts as $stmt) {
            if ($terminated) {
                if (!$stmt instanceof Stmt\Nop) {
                    $this->warning('unreachable_code', 'unreachable statement', $stmt, 'unreachable statement');
                    foreach (array_slice($stmts, array_search($stmt, $stmts, true)) as $dead) {
                        $dead->setAttribute('ark_dead', true);
                    }
                }
                break;
            }
            [$assigned, $terminated] = $this->checkStatement($stmt, $assigned);
        }

        return [$assigned, $terminated];
    }

    /**
     * @param array<string, true> $assigned
     * @return array{array<string, true>, bool}
     */
    private function checkStatement(Stmt $stmt, array $assigned): array
    {
        switch (true) {
            case $stmt instanceof Stmt\Expression:
                $this->typeOf($stmt->expr, $assigned, true);
                return [$assigned, false];

            case $stmt instanceof Stmt\Echo_:
                foreach ($stmt->exprs as $expr) {
                    $this->checkPrintable($expr, $assigned);
                }
                return [$assigned, false];

            case $stmt instanceof Stmt\Return_:
                $expected = $this->current->returnType;
                if ($stmt->expr === null) {
                    if ($expected !== 'void') {
                        $this->error('E0069', '`return;` in a function whose return type is not `void`', $stmt, "expected `{$expected}`");
                    }
                } elseif ($expected === 'void') {
                    $this->error('E0308', 'mismatched types', $stmt->expr, 'expected `void`, found a value');
                } else {
                    $this->expect($stmt->expr, $expected, $assigned);
                }
                return [$assigned, true];

            case $stmt instanceof Stmt\If_:
                $this->expect($stmt->cond, 'bool', $assigned);
                $branches = [$this->checkBlock($stmt->stmts, $assigned)];
                foreach ($stmt->elseifs as $elseif) {
                    $this->expect($elseif->cond, 'bool', $assigned);
                    $branches[] = $this->checkBlock($elseif->stmts, $assigned);
                }
                $branches[] = $stmt->else !== null ? $this->checkBlock($stmt->else->stmts, $assigned) : [$assigned, false];
                return $this->mergeBranches($branches, $assigned);

            case $stmt instanceof Stmt\While_:
                $this->expect($stmt->cond, 'bool', $assigned);
                $loop = $this->checkLoopBody($stmt->stmts, $assigned);
                return [$assigned, $this->constantOf($stmt->cond) === true && !$loop['breaks']];

            case $stmt instanceof Stmt\Do_:
                $this->loops[] = ['breaks' => false, 'continues' => false];
                [$after, $bodyTerminates] = $this->checkBlock($stmt->stmts, $assigned);
                $loop = array_pop($this->loops);
                $afterBody = $loop['continues'] || $bodyTerminates ? $assigned : $after;
                $this->expect($stmt->cond, 'bool', $afterBody);
                $infinite = ($this->constantOf($stmt->cond) === true || ($bodyTerminates && !$loop['continues'])) && !$loop['breaks'];
                return [$afterBody, $infinite];

            case $stmt instanceof Stmt\For_:
                foreach ($stmt->init as $expr) {
                    $this->typeOf($expr, $assigned, true);
                    $assigned = $this->assignedBy($expr, $assigned);
                }
                foreach ($stmt->cond as $i => $expr) {
                    $i === count($stmt->cond) - 1 ? $this->expect($expr, 'bool', $assigned) : $this->typeOf($expr, $assigned, true);
                }
                $loop = $this->checkLoopBody($stmt->stmts, $assigned);
                foreach ($stmt->loop as $expr) {
                    $this->typeOf($expr, $loop['assigned'], true);
                }
                $infinite = $stmt->cond === [] && !$loop['breaks'];
                return [$assigned, $infinite];

            case $stmt instanceof Stmt\Break_:
            case $stmt instanceof Stmt\Continue_:
                $keyword = $stmt instanceof Stmt\Break_ ? 'break' : 'continue';
                if ($stmt->num !== null && !($stmt->num instanceof Scalar\Int_ && $stmt->num->value === 1)) {
                    $this->error('E0658', "multi-level `{$keyword}` is not supported", $stmt);
                }
                if ($this->loops === []) {
                    $this->error('E0268', "`{$keyword}` outside of a loop", $stmt, "cannot `{$keyword}` outside of a loop");
                } else {
                    $this->loops[count($this->loops) - 1][$keyword === 'break' ? 'breaks' : 'continues'] = true;
                }
                return [$assigned, true];

            case $stmt instanceof Stmt\Block:
                return $this->checkBlock($stmt->stmts, $assigned);

            case $stmt instanceof Stmt\Nop:
                return [$assigned, false];
        }

        $kind = $stmt->getType();
        $this->error('E0658', "`{$kind}` is not supported in native code", $stmt, 'unsupported statement');

        return [$assigned, false];
    }

    /**
     * @param array<int, Stmt> $stmts
     * @param array<string, true> $assigned
     * @return array{breaks: bool, continues: bool, assigned: array<string, true>}
     */
    private function checkLoopBody(array $stmts, array $assigned): array
    {
        $this->loops[] = ['breaks' => false, 'continues' => false];
        [$after] = $this->checkBlock($stmts, $assigned);
        $loop = array_pop($this->loops);
        $loop['assigned'] = $after;

        return $loop;
    }

    /**
     * @param array<int, array{array<string, true>, bool}> $branches
     * @param array<string, true> $before
     * @return array{array<string, true>, bool}
     */
    private function mergeBranches(array $branches, array $before): array
    {
        $live = array_values(array_filter($branches, static fn (array $b): bool => !$b[1]));
        if ($live === []) {
            return [$before, true];
        }
        $merged = $live[0][0];
        foreach (array_slice($live, 1) as [$set]) {
            $merged = array_intersect_key($merged, $set);
        }

        return [$merged, false];
    }

    /**
     * @param array<string, true> $assigned
     * @return array<string, true>
     */
    private function assignedBy(Expr $expr, array $assigned): array
    {
        if ($expr instanceof Assign && $expr->var instanceof Variable && is_string($expr->var->name)) {
            $assigned[$expr->var->name] = true;
        }

        return $assigned;
    }

    /**
     * @param array<string, true> $assigned
     */
    private function checkPrintable(Expr $expr, array &$assigned): void
    {
        if ($expr instanceof Scalar\String_) {
            return;
        }
        if ($expr instanceof BinaryOp\Concat) {
            $this->checkPrintable($expr->left, $assigned);
            $this->checkPrintable($expr->right, $assigned);
            return;
        }
        if ($expr instanceof Scalar\InterpolatedString) {
            foreach ($expr->parts as $part) {
                if ($part instanceof Expr) {
                    $this->checkPrintable($part, $assigned);
                }
            }
            return;
        }
        $type = $this->typeOf($expr, $assigned);
        if ($type !== null && $type !== 'int') {
            $this->error('E0277', "`{$type}` cannot be printed", $expr, "`{$type}` cannot be formatted with `echo`",
                $type === 'bool' ? 'print it as a number with `(int) $flag`' : null);
        }
    }

    /**
     * @param array<string, true> $assigned
     */
    private function expect(Expr $expr, string $type, array &$assigned): void
    {
        $actual = $this->typeOf($expr, $assigned);
        if ($actual !== null && $actual !== $type) {
            $help = $type === 'bool' && $actual === 'int' ? 'native code has no truthiness: compare explicitly, e.g. `$x !== 0`' : null;
            $this->error('E0308', 'mismatched types', $expr, "expected `{$type}`, found `{$actual}`", $help);
        }
    }

    /**
     * @param array<string, true> $assigned
     */
    private function typeOf(Expr $expr, array &$assigned, bool $statement = false): ?string
    {
        $type = $this->inferType($expr, $assigned, $statement);
        if ($type !== null) {
            $expr->setAttribute('ark_type', $type);
        }

        return $type;
    }

    /**
     * @param array<string, true> $assigned
     */
    private function inferType(Expr $expr, array &$assigned, bool $statement): ?string
    {
        switch (true) {
            case $expr instanceof Scalar\Int_:
                $expr->setAttribute('ark_const', $expr->value);
                return 'int';

            case $expr instanceof Expr\ConstFetch:
                $constant = match ($expr->name->toLowerString()) {
                    'true' => true,
                    'false' => false,
                    'php_int_max' => PHP_INT_MAX,
                    'php_int_min' => PHP_INT_MIN,
                    'php_int_size' => 8,
                    default => null,
                };
                if ($constant === null) {
                    $this->error('E0425', "cannot find value `{$expr->name}` in this scope", $expr, 'not found in this scope');
                    return null;
                }
                $expr->setAttribute('ark_const', $constant);
                return is_bool($constant) ? 'bool' : 'int';

            case $expr instanceof Variable:
                return $this->readVariable($expr, $assigned);

            case $expr instanceof Assign:
                return $this->checkAssign($expr, $assigned);

            case $expr instanceof AssignOp:
                $operator = self::ASSIGN_OPS[$expr::class] ?? null;
                if ($operator === null) {
                    $this->error('E0369', 'unsupported compound assignment in native code', $expr, '', $expr instanceof AssignOp\Div ? 'use `$x = intdiv($x, $y);`' : null);
                    return null;
                }
                $this->requireMutableInt($expr->var, $assigned);
                $this->expect($expr->expr, 'int', $assigned);
                return 'int';

            case $expr instanceof Expr\PreInc:
            case $expr instanceof Expr\PostInc:
            case $expr instanceof Expr\PreDec:
            case $expr instanceof Expr\PostDec:
                $this->requireMutableInt($expr->var, $assigned);
                return 'int';

            case $expr instanceof BinaryOp\BooleanAnd:
            case $expr instanceof BinaryOp\BooleanOr:
            case $expr instanceof BinaryOp\LogicalAnd:
            case $expr instanceof BinaryOp\LogicalOr:
                $this->expect($expr->left, 'bool', $assigned);
                $rightAssigned = $assigned;
                $this->expect($expr->right, 'bool', $rightAssigned);
                $isAnd = $expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd;
                $left = $this->constantOf($expr->left);
                $right = $this->constantOf($expr->right);
                if (is_bool($left) && ($left !== $isAnd || is_bool($right))) {
                    $expr->setAttribute('ark_const', $left !== $isAnd ? $left : $right);
                }
                return 'bool';

            case $expr instanceof BinaryOp\Div:
                $this->typeOf($expr->left, $assigned);
                $this->typeOf($expr->right, $assigned);
                $this->error('E0277', 'cannot divide `int` by `int` with `/`', $expr, '`/` produces a float in PHP',
                    'use `intdiv($a, $b)` for integer division');
                return null;

            case $expr instanceof BinaryOp\Concat:
                $this->error('E0308', 'string concatenation is only supported inside `echo`', $expr, 'strings cannot be stored in native code yet');
                return null;

            case $expr instanceof BinaryOp:
                return $this->checkBinary($expr, $assigned);

            case $expr instanceof Expr\BooleanNot:
                $this->expect($expr->expr, 'bool', $assigned);
                $inner = $this->constantOf($expr->expr);
                if (is_bool($inner)) {
                    $expr->setAttribute('ark_const', !$inner);
                }
                return 'bool';

            case $expr instanceof Expr\UnaryMinus:
            case $expr instanceof Expr\UnaryPlus:
            case $expr instanceof Expr\BitwiseNot:
                $this->expect($expr->expr, 'int', $assigned);
                $inner = $this->constantOf($expr->expr);
                if (is_int($inner)) {
                    if ($expr instanceof Expr\UnaryMinus && $inner === PHP_INT_MIN) {
                        $this->error('arithmetic_overflow', 'this arithmetic operation will overflow', $expr, 'attempt to negate `PHP_INT_MIN`, which would overflow');
                    } else {
                        $expr->setAttribute('ark_const', match (true) {
                            $expr instanceof Expr\UnaryMinus => -$inner,
                            $expr instanceof Expr\BitwiseNot => ~$inner,
                            default => $inner,
                        });
                    }
                }
                return 'int';

            case $expr instanceof Expr\Cast\Int_:
                $inner = $this->typeOf($expr->expr, $assigned);
                if ($inner === 'bool' && is_bool($this->constantOf($expr->expr))) {
                    $expr->setAttribute('ark_const', (int) $this->constantOf($expr->expr));
                }
                return $inner === null ? null : 'int';

            case $expr instanceof Expr\Cast\Bool_:
                $inner = $this->typeOf($expr->expr, $assigned);
                $value = $this->constantOf($expr->expr);
                if ($value !== null) {
                    $expr->setAttribute('ark_const', (bool) $value);
                }
                return $inner === null ? null : 'bool';

            case $expr instanceof Expr\Ternary:
                if ($expr->if === null) {
                    $this->error('E0658', 'the short ternary `?:` is not supported', $expr, '', 'write `$a !== 0 ? $a : $b` explicitly');
                    return null;
                }
                $this->expect($expr->cond, 'bool', $assigned);
                $thenAssigned = $assigned;
                $elseAssigned = $assigned;
                $then = $this->typeOf($expr->if, $thenAssigned);
                $else = $this->typeOf($expr->else, $elseAssigned);
                $assigned = array_intersect_key($thenAssigned, $elseAssigned);
                if ($then !== null && $else !== null && $then !== $else) {
                    $this->error('E0308', '`?:` branches have incompatible types', $expr->else, "expected `{$then}`, found `{$else}`");
                    return null;
                }
                $cond = $this->constantOf($expr->cond);
                if (is_bool($cond)) {
                    $value = $this->constantOf($cond ? $expr->if : $expr->else);
                    if ($value !== null) {
                        $expr->setAttribute('ark_const', $value);
                    }
                }
                return $then ?? $else;

            case $expr instanceof Expr\FuncCall:
                return $this->checkCall($expr, $assigned, $statement);

            case $expr instanceof Scalar\String_:
            case $expr instanceof Scalar\InterpolatedString:
                $this->error('E0308', 'strings are only supported inside `echo`', $expr, 'native code stores only `int` and `bool`');
                return null;
        }

        $kind = $expr->getType();
        $this->error('E0658', "`{$kind}` is not supported in native code", $expr, 'unsupported expression');

        return null;
    }

    /**
     * @param array<string, true> $assigned
     */
    private function readVariable(Variable $expr, array $assigned): ?string
    {
        if (!is_string($expr->name)) {
            $this->error('E0658', 'variable variables are not supported', $expr);
            return null;
        }
        $name = $expr->name;
        if (!isset($this->current->locals[$name])) {
            $this->error('E0425', "cannot find value `\${$name}` in this scope", $expr, 'not found in this scope');
            return null;
        }
        $this->current->locals[$name]['reads']++;
        if (!isset($assigned[$name])) {
            $this->error('E0381', "used binding `\${$name}` is possibly-uninitialized", $expr, "`\${$name}` used here but it is possibly-uninitialized",
                "assign `\${$name}` a value on every path before this use");
        }

        return $this->current->locals[$name]['type'];
    }

    /**
     * @param array<string, true> $assigned
     */
    private function checkAssign(Assign $expr, array &$assigned): ?string
    {
        if (!$expr->var instanceof Variable || !is_string($expr->var->name)) {
            $this->error('E0070', 'invalid left-hand side of assignment', $expr->var, 'cannot assign to this expression');
            return null;
        }
        $type = $this->typeOf($expr->expr, $assigned);
        if ($type === 'void') {
            $this->error('E0308', 'mismatched types', $expr->expr, 'expected a value, found `void`');
            return null;
        }
        $name = $expr->var->name;
        if ($type !== null) {
            if (!isset($this->current->locals[$name])) {
                $this->current->locals[$name] = ['slot' => count($this->current->locals), 'type' => $type, 'reads' => 0, 'node' => $expr->var];
            } elseif ($this->current->locals[$name]['type'] !== $type) {
                $declared = $this->current->locals[$name]['type'];
                $this->error('E0308', 'mismatched types', $expr->expr, "expected `{$declared}`, found `{$type}`",
                    "`\${$name}` was first assigned an `{$declared}`; a variable cannot change its type");
            }
        }
        $assigned[$name] = true;
        $expr->var->setAttribute('ark_type', $type);

        return $type;
    }

    /**
     * @param array<string, true> $assigned
     */
    private function requireMutableInt(Expr $var, array $assigned): void
    {
        if (!$var instanceof Variable) {
            $this->error('E0070', 'invalid left-hand side of assignment', $var, 'cannot assign to this expression');
            return;
        }
        $type = $this->readVariable($var, $assigned);
        if ($type !== null && $type !== 'int') {
            $this->error('E0368', "binary assignment operation cannot be applied to type `{$type}`", $var, "cannot use this operator on `{$type}`");
        }
    }

    /**
     * @param array<string, true> $assigned
     */
    private function checkBinary(BinaryOp $expr, array &$assigned): ?string
    {
        $class = $expr::class;

        if (isset(self::ARITHMETIC[$class]) || isset(self::ORDERING[$class])) {
            $this->expect($expr->left, 'int', $assigned);
            $this->expect($expr->right, 'int', $assigned);
            $this->foldInt($expr);
            return isset(self::ORDERING[$class]) ? 'bool' : 'int';
        }

        if (isset(self::EQUALITY[$class])) {
            $left = $this->typeOf($expr->left, $assigned);
            $right = $this->typeOf($expr->right, $assigned);
            if ($left !== null && $right !== null && $left !== $right) {
                $this->error('E0308', 'mismatched types', $expr->right, "expected `{$left}`, found `{$right}`", 'only values of the same type can be compared');
                return 'bool';
            }
            $a = $this->constantOf($expr->left);
            $b = $this->constantOf($expr->right);
            if ($a !== null && $b !== null) {
                $equal = $a === $b;
                $negated = $expr instanceof BinaryOp\NotIdentical || $expr instanceof BinaryOp\NotEqual;
                $expr->setAttribute('ark_const', $negated ? !$equal : $equal);
            }
            return 'bool';
        }

        $this->typeOf($expr->left, $assigned);
        $this->typeOf($expr->right, $assigned);
        $this->error('E0369', 'binary operation `' . $expr->getOperatorSigil() . '` is not supported in native code', $expr, 'unsupported operator');

        return null;
    }

    private function foldInt(BinaryOp $expr): void
    {
        $a = $this->constantOf($expr->left);
        $b = $this->constantOf($expr->right);
        if (!is_int($b)) {
            return;
        }
        if (($expr instanceof BinaryOp\Mod) && $b === 0) {
            $this->error('unconditional_panic', 'this operation will panic at runtime', $expr, 'attempt to calculate the remainder with a divisor of zero');
            return;
        }
        if (($expr instanceof BinaryOp\ShiftLeft || $expr instanceof BinaryOp\ShiftRight) && $b < 0) {
            $this->error('unconditional_panic', 'this operation will panic at runtime', $expr, 'attempt to shift by a negative amount');
            return;
        }
        if (!is_int($a)) {
            return;
        }
        $result = match ($expr::class) {
            BinaryOp\Plus::class => $a + $b,
            BinaryOp\Minus::class => $a - $b,
            BinaryOp\Mul::class => $a * $b,
            BinaryOp\Mod::class => $b === -1 ? 0 : $a % $b,
            BinaryOp\BitwiseAnd::class => $a & $b,
            BinaryOp\BitwiseOr::class => $a | $b,
            BinaryOp\BitwiseXor::class => $a ^ $b,
            BinaryOp\ShiftLeft::class => $b > 63 ? 0 : $a << $b,
            BinaryOp\ShiftRight::class => $b > 63 ? ($a < 0 ? -1 : 0) : $a >> $b,
            BinaryOp\Smaller::class => $a < $b,
            BinaryOp\SmallerOrEqual::class => $a <= $b,
            BinaryOp\Greater::class => $a > $b,
            BinaryOp\GreaterOrEqual::class => $a >= $b,
        };
        if (is_float($result)) {
            $this->error('arithmetic_overflow', 'this arithmetic operation will overflow', $expr,
                "attempt to compute `{$a} " . $expr->getOperatorSigil() . " {$b}`, which would overflow");
            return;
        }
        $expr->setAttribute('ark_const', $result);
    }

    /**
     * @param array<string, true> $assigned
     */
    private function checkCall(Expr\FuncCall $expr, array &$assigned, bool $statement): ?string
    {
        if (!$expr->name instanceof Name) {
            $this->error('E0658', 'dynamic function calls are not supported', $expr);
            return null;
        }
        $name = $expr->name->toString();
        $lower = strtolower($name);

        if (isset($this->functions[$name])) {
            $function = $this->functions[$name];
            $signature = [array_column($function->params, 'type'), $function->returnType];
        } elseif (isset(self::BUILTINS[$lower])) {
            $signature = self::BUILTINS[$lower];
            $expr->setAttribute('ark_builtin', $lower);
        } else {
            $this->error('E0425', "cannot find function `{$name}` in this scope", $expr->name, 'not found in this scope',
                'native modules can call their own functions and the builtins: ' . implode(', ', array_keys(self::BUILTINS)));
            foreach ($expr->args as $arg) {
                if ($arg instanceof Node\Arg) {
                    $this->typeOf($arg->value, $assigned);
                }
            }
            return null;
        }

        [$paramTypes, $returnType] = $signature;
        if (count($expr->args) !== count($paramTypes)) {
            $this->error('E0061', 'this function takes ' . count($paramTypes) . ' argument' . (count($paramTypes) === 1 ? '' : 's') . ' but ' . count($expr->args) . ' were supplied', $expr,
                'argument count mismatch');
        }
        $constants = [];
        foreach ($expr->args as $i => $arg) {
            if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef) {
                $this->error('E0658', 'named, unpacked and by-reference arguments are not supported', $arg);
                continue;
            }
            isset($paramTypes[$i]) ? $this->expect($arg->value, $paramTypes[$i], $assigned) : $this->typeOf($arg->value, $assigned);
            $constants[] = $this->constantOf($arg->value);
        }

        if ($lower === 'intdiv' && ($constants[1] ?? null) === 0) {
            $this->error('unconditional_panic', 'this operation will panic at runtime', $expr, 'attempt to divide by zero');
        } elseif ($expr->hasAttribute('ark_builtin') && count($constants) === count($paramTypes) && !in_array(null, $constants, true)) {
            $this->foldBuiltin($expr, $lower, $constants);
        }

        if ($returnType === 'void' && !$statement) {
            $this->error('E0308', 'mismatched types', $expr, "expected a value, `{$name}()` returns `void`");
            return null;
        }

        return $returnType;
    }

    /**
     * @param array<int, int|bool> $args
     */
    private function foldBuiltin(Expr\FuncCall $expr, string $name, array $args): void
    {
        [$a, $b] = $args + [1 => 0];
        if ($name === 'intdiv' && $b === 0) {
            $this->error('unconditional_panic', 'this operation will panic at runtime', $expr, 'attempt to divide by zero');
            return;
        }
        if (($name === 'intdiv' && $a === PHP_INT_MIN && $b === -1) || ($name === 'abs' && $a === PHP_INT_MIN)) {
            $this->error('arithmetic_overflow', 'this arithmetic operation will overflow', $expr, 'the result does not fit in `int`');
            return;
        }
        $expr->setAttribute('ark_const', match ($name) {
            'intdiv' => intdiv($a, $b),
            'abs' => abs($a),
            'min' => min($a, $b),
            'max' => max($a, $b),
        });
    }

    private function constantOf(Expr $expr): int|bool|null
    {
        return $expr->getAttribute('ark_const');
    }

    private function error(string $code, string $message, Node $node, string $label = '', ?string $help = null): void
    {
        $this->diagnostics[] = Diagnostic::at('error', $code, $message, $this->file, $node, $label, $help);
    }

    private function warning(string $code, string $message, Node $node, string $label = '', ?string $help = null): void
    {
        $this->diagnostics[] = Diagnostic::at('warning', $code, $message, $this->file, $node, $label, $help);
    }
}
