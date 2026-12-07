<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\View\Compilers\BladeCompiler;
use Arknox\View\Factory;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Compiles a Blade view to Rust. Blade's own compiler turns the template into PHP first,
 * so whitespace, escaping and directives behave exactly as they do under PHP; that PHP is
 * then translated statement by statement.
 */
final class ViewCompiler
{
    private const LOOP_PROPERTIES = ['index', 'iteration', 'remaining', 'count', 'first', 'last', 'even', 'odd', 'depth'];

    /** @var list<string> */
    private array $statics = [];

    private string $prefix = '';

    private int $depth = 0;

    private ?array $pendingLoop = null;

    public function __construct(
        private readonly Factory $views,
        private readonly BladeCompiler $blade,
        private readonly ConstantEvaluator $constants,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @return array{body: string, statics: list<string>}
     */
    public function compile(string $view, array $data, string $prefix): array
    {
        $path = $this->views->getFinder()->find($view);
        if (! str_ends_with($path, '.blade.php')) {
            throw new Unsupported('only Blade views are compiled');
        }

        $this->statics = [];
        $this->prefix = $prefix;
        $this->depth = 0;
        $this->pendingLoop = null;

        $php = $this->blade->compileString((string) file_get_contents($path));
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($php) ?? [];

        foreach ((new NodeFinder())->findInstanceOf($ast, Variable::class) as $variable) {
            if ($variable->name === 'errors' || $variable->name === 'app') {
                throw new Unsupported("views that use \${$variable->name} are not compiled yet");
            }
        }

        $scope = [];
        foreach ($data as $name => $value) {
            $scope[$name] = $this->bind((string) $name, $value);
        }

        return ['body' => $this->statements($ast, $scope), 'statics' => $this->statics];
    }

    /**
     * @return array{code: string, type: string}
     */
    private function bind(string $name, mixed $value): array
    {
        if (is_int($value)) {
            return ['code' => Rust::int($value), 'type' => 'int'];
        }
        if (is_string($value)) {
            return ['code' => Rust::string($value), 'type' => 'str'];
        }
        if (is_bool($value)) {
            return ['code' => $value ? 'true' : 'false', 'type' => 'bool'];
        }
        if (is_array($value) && array_is_list($value)) {
            $static = strtoupper($this->prefix . '_' . preg_replace('/\W/', '_', $name));
            if ($value === [] || array_filter($value, 'is_int') === $value) {
                $this->statics[] = "static {$static}: [i64; " . count($value) . '] = [' . implode(', ', array_map(Rust::int(...), $value)) . '];';

                return ['code' => $static, 'type' => 'list<int>'];
            }
            if (array_filter($value, 'is_string') === $value) {
                $this->statics[] = "static {$static}: [&str; " . count($value) . '] = [' . implode(', ', array_map(Rust::string(...), $value)) . '];';

                return ['code' => $static, 'type' => 'list<str>'];
            }
        }

        throw new Unsupported("view data \${$name} must be an int, string, bool or a list of ints or strings");
    }

    /**
     * @param array<int, Node> $stmts
     * @param array<string, array{code: string, type: string}> $scope
     */
    private function statements(array $stmts, array $scope): string
    {
        $code = '';
        foreach ($stmts as $stmt) {
            $code .= match (true) {
                $stmt instanceof Stmt\Nop => '',
                $stmt instanceof Stmt\InlineHTML => $stmt->value === '' ? '' : 'out.raw(' . Rust::string($stmt->value) . ");\n",
                $stmt instanceof Stmt\Echo_ => implode('', array_map(fn (Expr $e) => $this->echo($e, $scope), $stmt->exprs)),
                $stmt instanceof Stmt\Expression => $this->expressionStatement($stmt->expr, $scope),
                $stmt instanceof Stmt\Foreach_ => $this->foreach($stmt, $scope),
                $stmt instanceof Stmt\If_ => $this->if($stmt, $scope),
                default => throw new Unsupported('the Blade directive behind ' . $stmt->getType() . ' is not compiled yet'),
            };
        }

        return $code;
    }

    private function expressionStatement(Expr $expr, array $scope): string
    {
        if ($expr instanceof Assign && $expr->var instanceof Variable && $expr->var->name === '__currentLoopData') {
            $source = $this->expr($expr->expr, $scope);
            if (! str_starts_with($source['type'], 'list<')) {
                throw new Unsupported('@foreach is compiled over lists only');
            }
            $this->pendingLoop = $source;

            return '';
        }
        if ($expr instanceof MethodCall && $expr->var instanceof Variable && $expr->var->name === '__env'
            && $expr->name instanceof Identifier && in_array($expr->name->toString(), ['addLoop', 'incrementLoopIndices', 'popLoop'], true)) {
            return '';
        }
        if ($expr instanceof Assign && $expr->var instanceof Variable && $expr->var->name === 'loop') {
            return '';
        }

        throw new Unsupported('PHP statements inside views are not compiled yet');
    }

    private function foreach(Stmt\Foreach_ $stmt, array $scope): string
    {
        if ($this->pendingLoop === null || ! $stmt->expr instanceof Variable || $stmt->expr->name !== '__currentLoopData'
            || ! $stmt->valueVar instanceof Variable || ! is_string($stmt->valueVar->name) || $stmt->byRef) {
            throw new Unsupported('only Blade @foreach loops are compiled');
        }

        $source = $this->pendingLoop;
        $this->pendingLoop = null;
        $depth = ++$this->depth;
        $item = Rust::ident($stmt->valueVar->name);
        $element = substr($source['type'], 5, -1);

        $inner = $scope;
        $inner[$stmt->valueVar->name] = ['code' => $item, 'type' => $element];
        $inner['loop'] = ['code' => (string) $depth, 'type' => 'loop'];
        if ($stmt->keyVar instanceof Variable && is_string($stmt->keyVar->name)) {
            $inner[$stmt->keyVar->name] = ['code' => "(__i{$depth} as i64)", 'type' => 'int'];
        }

        $body = $this->statements($stmt->stmts, $inner);
        $this->depth--;

        return "{\nlet __n{$depth} = {$source['code']}.len() as i64;\nlet _ = __n{$depth};\n"
            . "for (__i{$depth}, {$item}) in {$source['code']}.iter().enumerate() {\nlet {$item} = *{$item};\n{$body}}\n}\n";
    }

    private function if(Stmt\If_ $stmt, array $scope): string
    {
        $code = 'if ' . $this->truthy($this->expr($stmt->cond, $scope)) . " {\n" . $this->statements($stmt->stmts, $scope) . '}';
        foreach ($stmt->elseifs as $elseif) {
            $code .= ' else if ' . $this->truthy($this->expr($elseif->cond, $scope)) . " {\n" . $this->statements($elseif->stmts, $scope) . '}';
        }
        if ($stmt->else !== null) {
            $code .= " else {\n" . $this->statements($stmt->else->stmts, $scope) . '}';
        }

        return $code . "\n";
    }

    private function echo(Expr $expr, array $scope): string
    {
        $escaped = false;
        if ($expr instanceof FuncCall && $this->functionName($expr) === 'e' && count($expr->args) === 1) {
            $escaped = true;
            $expr = $expr->args[0]->value;
        }

        if ($expr instanceof FuncCall && $this->functionName($expr) === 'csrf_field') {
            return "out.raw(\"<input type=\\\"hidden\\\" name=\\\"_token\\\" value=\\\"\");\nout.raw(ctx.csrf_token());\nout.raw(\"\\\" autocomplete=\\\"off\\\">\");\n";
        }

        if (! (new NodeFinder())->findFirstInstanceOf([$expr], Variable::class)) {
            $value = $this->constants->evaluate($expr);
            if (! is_scalar($value) && $value !== null) {
                throw new Unsupported('only scalar values can be echoed');
            }
            $text = $escaped ? e($value) : (string) $value;

            return $text === '' ? '' : 'out.raw(' . Rust::string($text) . ");\n";
        }

        $value = $this->expr($expr, $scope);

        return match ($value['type']) {
            'int' => "out.escaped_int({$value['code']});\n",
            'str', 'String' => ($escaped ? 'out.escaped(' : 'out.raw(') . "&{$value['code']});\n",
            'bool' => "out.raw(if {$value['code']} { \"1\" } else { \"\" });\n",
            default => throw new Unsupported("a {$value['type']} cannot be echoed"),
        };
    }

    /**
     * @return array{code: string, type: string}
     */
    private function expr(Expr $expr, array $scope): array
    {
        if (! (new NodeFinder())->findFirstInstanceOf([$expr], Variable::class) && ! $expr instanceof FuncCall) {
            return $this->constant($this->constants->evaluate($expr));
        }

        return match (true) {
            $expr instanceof Variable => is_string($expr->name) && isset($scope[$expr->name])
                ? $scope[$expr->name]
                : throw new Unsupported('the view uses an undefined variable'),
            $expr instanceof PropertyFetch => $this->loopProperty($expr, $scope),
            $expr instanceof Expr\Ternary => $this->ternary($expr, $scope),
            $expr instanceof Expr\BooleanNot => ['code' => '!' . $this->truthy($this->expr($expr->expr, $scope)), 'type' => 'bool'],
            $expr instanceof BinaryOp => $this->binary($expr, $scope),
            $expr instanceof FuncCall => $this->call($expr, $scope),
            default => throw new Unsupported('the expression ' . $expr->getType() . ' is not compiled yet'),
        };
    }

    private function constant(mixed $value): array
    {
        return match (true) {
            is_int($value) => ['code' => Rust::int($value), 'type' => 'int'],
            is_string($value) => ['code' => Rust::string($value), 'type' => 'str'],
            is_bool($value) => ['code' => $value ? 'true' : 'false', 'type' => 'bool'],
            default => throw new Unsupported('only int, string and bool constants are compiled in views'),
        };
    }

    private function loopProperty(PropertyFetch $expr, array $scope): array
    {
        if (! $expr->var instanceof Variable || $expr->var->name !== 'loop' || ! isset($scope['loop']) || ! $expr->name instanceof Identifier
            || ! in_array($property = $expr->name->toString(), self::LOOP_PROPERTIES, true)) {
            throw new Unsupported('only $loop properties are compiled in views');
        }

        $d = $scope['loop']['code'];
        $i = "(__i{$d} as i64)";

        return match ($property) {
            'index' => ['code' => $i, 'type' => 'int'],
            'iteration' => ['code' => "({$i} + 1)", 'type' => 'int'],
            'remaining' => ['code' => "(__n{$d} - {$i} - 1)", 'type' => 'int'],
            'count' => ['code' => "__n{$d}", 'type' => 'int'],
            'first' => ['code' => "({$i} == 0)", 'type' => 'bool'],
            'last' => ['code' => "({$i} == __n{$d} - 1)", 'type' => 'bool'],
            'even' => ['code' => "(({$i} + 1) % 2 == 0)", 'type' => 'bool'],
            'odd' => ['code' => "(({$i} + 1) % 2 != 0)", 'type' => 'bool'],
            'depth' => ['code' => $d, 'type' => 'int'],
        };
    }

    private function ternary(Expr\Ternary $expr, array $scope): array
    {
        if ($expr->if === null) {
            throw new Unsupported('the ?: operator is not compiled yet');
        }

        $cond = $this->truthy($this->expr($expr->cond, $scope));
        $then = $this->expr($expr->if, $scope);
        $else = $this->expr($expr->else, $scope);

        if ($then['type'] === $else['type'] && in_array($then['type'], ['int', 'bool', 'str', 'String'], true)) {
            return ['code' => "(if {$cond} { {$then['code']} } else { {$else['code']} })", 'type' => $then['type']];
        }
        if ($this->isString($then) && $this->isString($else)) {
            return ['code' => "(if {$cond} { {$this->owned($then)} } else { {$this->owned($else)} })", 'type' => 'String'];
        }

        throw new Unsupported('both branches of ?: must have the same type');
    }

    private function binary(BinaryOp $expr, array $scope): array
    {
        $left = $this->expr($expr->left, $scope);
        $right = $this->expr($expr->right, $scope);
        $ints = $left['type'] === 'int' && $right['type'] === 'int';

        $arithmetic = [BinaryOp\Plus::class => '+', BinaryOp\Minus::class => '-', BinaryOp\Mul::class => '*'];
        $comparison = [BinaryOp\Smaller::class => '<', BinaryOp\SmallerOrEqual::class => '<=', BinaryOp\Greater::class => '>', BinaryOp\GreaterOrEqual::class => '>='];
        $equality = [BinaryOp\Identical::class => '==', BinaryOp\Equal::class => '==', BinaryOp\NotIdentical::class => '!=', BinaryOp\NotEqual::class => '!='];

        if ($ints && isset($arithmetic[$expr::class])) {
            return ['code' => "({$left['code']} {$arithmetic[$expr::class]} {$right['code']})", 'type' => 'int'];
        }
        if ($ints && $expr instanceof BinaryOp\Mod) {
            return ['code' => "({$left['code']}).checked_rem({$right['code']}).ok_or(\"Modulo by zero\")?", 'type' => 'int'];
        }
        if ($ints && isset($comparison[$expr::class])) {
            return ['code' => "({$left['code']} {$comparison[$expr::class]} {$right['code']})", 'type' => 'bool'];
        }
        if (isset($equality[$expr::class])) {
            if ($ints || ($left['type'] === 'bool' && $right['type'] === 'bool')) {
                return ['code' => "({$left['code']} {$equality[$expr::class]} {$right['code']})", 'type' => 'bool'];
            }
            if ($this->isString($left) && $this->isString($right)) {
                return ['code' => "(&*{$left['code']} {$equality[$expr::class]} &*{$right['code']})", 'type' => 'bool'];
            }
        }
        if ($expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd) {
            return ['code' => "({$this->truthy($left)} && {$this->truthy($right)})", 'type' => 'bool'];
        }
        if ($expr instanceof BinaryOp\BooleanOr || $expr instanceof BinaryOp\LogicalOr) {
            return ['code' => "({$this->truthy($left)} || {$this->truthy($right)})", 'type' => 'bool'];
        }
        if ($expr instanceof BinaryOp\Concat) {
            return ['code' => "format!(\"{}{}\", {$this->displayable($left)}, {$this->displayable($right)})", 'type' => 'String'];
        }

        throw new Unsupported('the operator ' . $expr->getOperatorSigil() . " on {$left['type']} and {$right['type']} is not compiled yet");
    }

    private function call(FuncCall $expr, array $scope): array
    {
        $name = $this->functionName($expr);
        if ($name === 'csrf_token' && $expr->args === []) {
            return ['code' => 'ctx.csrf_token()', 'type' => 'str'];
        }
        if (! (new NodeFinder())->findFirstInstanceOf($expr->args, Variable::class)) {
            return $this->constant($this->constants->evaluate($expr));
        }

        $args = array_map(fn ($arg) => $arg instanceof Node\Arg && ! $arg->unpack && $arg->name === null
            ? $this->expr($arg->value, $scope)
            : throw new Unsupported('function arguments must be plain values'), $expr->args);

        return match (true) {
            $name === 'str_repeat' && count($args) === 2 && $this->isString($args[0]) && $args[1]['type'] === 'int'
                => ['code' => "{$args[0]['code']}.repeat(({$args[1]['code']}).max(0) as usize)", 'type' => 'String'],
            $name === 'strtoupper' && count($args) === 1 && $this->isString($args[0])
                => ['code' => "{$args[0]['code']}.to_ascii_uppercase()", 'type' => 'String'],
            $name === 'strtolower' && count($args) === 1 && $this->isString($args[0])
                => ['code' => "{$args[0]['code']}.to_ascii_lowercase()", 'type' => 'String'],
            $name === 'strlen' && count($args) === 1 && $this->isString($args[0])
                => ['code' => "({$args[0]['code']}.len() as i64)", 'type' => 'int'],
            $name === 'count' && count($args) === 1 && str_starts_with($args[0]['type'], 'list<')
                => ['code' => "({$args[0]['code']}.len() as i64)", 'type' => 'int'],
            default => throw new Unsupported("{$name}() is not compiled in views yet"),
        };
    }

    private function functionName(FuncCall $expr): string
    {
        return $expr->name instanceof Name ? strtolower($expr->name->toString()) : throw new Unsupported('dynamic function calls are not compiled');
    }

    private function truthy(array $value): string
    {
        return match ($value['type']) {
            'bool' => $value['code'],
            'int' => "({$value['code']} != 0)",
            'str', 'String' => "{ let s: &str = &{$value['code']}; !s.is_empty() && s != \"0\" }",
            default => throw new Unsupported("a {$value['type']} cannot be used as a condition"),
        };
    }

    private function displayable(array $value): string
    {
        return match ($value['type']) {
            'int', 'str', 'String' => $value['code'],
            'bool' => "(if {$value['code']} { \"1\" } else { \"\" })",
            default => throw new Unsupported("a {$value['type']} cannot be concatenated"),
        };
    }

    private function isString(array $value): bool
    {
        return $value['type'] === 'str' || $value['type'] === 'String';
    }

    private function owned(array $value): string
    {
        return $value['type'] === 'String' ? $value['code'] : "String::from({$value['code']})";
    }
}
