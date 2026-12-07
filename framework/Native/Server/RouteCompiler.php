<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\Routing\Route;
use Arknox\Routing\ViewController;
use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionFunction;

final class RouteCompiler
{
    /** @var array<string, array<int, Node>> */
    private array $files = [];

    public function __construct(
        private readonly ConstantEvaluator $constants,
        private readonly QueryCompiler $queries,
        private readonly ViewCompiler $views,
    ) {
    }

    /**
     * @param array<string, string> $groups middleware group name => 'Web' or 'Api' for groups the runtime reproduces
     * @return array{kind: string, function: string, statics: list<string>}
     */
    public function compile(Route $route, string $function, array $groups): array
    {
        if (! in_array('GET', $route->methods(), true)) {
            throw new Unsupported('only GET routes are compiled');
        }
        if (str_contains($route->uri(), '{')) {
            throw new Unsupported('route parameters are not compiled yet');
        }
        if ($route->getDomain() !== null) {
            throw new Unsupported('domain routes are not compiled');
        }

        $middleware = $route->gatherMiddleware();
        if (count($middleware) !== 1 || ! isset($groups[$middleware[0]])) {
            throw new Unsupported('route middleware other than the web or api group is not compiled yet');
        }
        $kind = $groups[$middleware[0]];

        $uses = $route->getAction('uses');
        if ($route->getActionName() === '\\' . ViewController::class || $route->getActionName() === ViewController::class) {
            $defaults = $route->defaults;
            if (($defaults['status'] ?? 200) !== 200 || ($defaults['headers'] ?? []) !== []) {
                throw new Unsupported('view routes with a custom status or headers are not compiled');
            }
            [$body, $statics] = $this->view((string) $defaults['view'], (array) ($defaults['data'] ?? []), $function);
        } elseif ($uses instanceof Closure) {
            [$body, $statics] = $this->closure($uses, $function);
        } else {
            throw new Unsupported('controller actions are not compiled yet');
        }

        return [
            'kind' => $kind,
            'function' => "fn {$function}(ctx: &mut Ctx<'_>) -> Result<Reply> {\nlet _ = &ctx;\n{$body}}\n",
            'statics' => $statics,
        ];
    }

    /**
     * @return array{string, list<string>}
     */
    private function view(string $view, array $data, string $function): array
    {
        $compiled = $this->views->compile($view, $data, $function);

        return ["let mut out = Html::new();\n{$compiled['body']}Ok(Reply::html(out.into_bytes()))\n", $compiled['statics']];
    }

    /**
     * @return array{string, list<string>}
     */
    private function closure(Closure $closure, string $function): array
    {
        $reflection = new ReflectionFunction($closure);
        if ($reflection->getNumberOfParameters() > 0 || $reflection->getClosureUsedVariables() !== []) {
            throw new Unsupported('closures with parameters or use() variables are not compiled yet');
        }

        $expr = $this->returnedExpression($reflection);

        if ($expr instanceof FuncCall && $expr->name instanceof Name && strtolower($expr->name->toString()) === 'view') {
            $args = $expr->args;
            if ($args === [] || count($args) > 2 || ! $args[0] instanceof Node\Arg) {
                throw new Unsupported('view() is compiled with a name and an optional data array');
            }
            $data = isset($args[1]) && $args[1] instanceof Node\Arg ? $this->constants->evaluate($args[1]->value) : [];

            return $this->view((string) $this->constants->evaluate($args[0]->value), (array) $data, $function);
        }

        if ($this->constants->isConstant($expr)) {
            $value = $this->constants->evaluate($expr);

            return match (true) {
                is_array($value) => ['Ok(Reply::json_static(' . Rust::bytes((string) json_encode($value)) . "))\n", []],
                is_string($value), is_int($value) => ['Ok(Reply::html(' . Rust::bytes((string) $value) . ".to_vec()))\n", []],
                default => throw new Unsupported('only arrays, strings and ints are compiled as constant responses'),
            };
        }

        if ($expr instanceof Expr\Array_ || QueryCompiler::looksLikeQuery($expr)) {
            if (! $expr instanceof Expr\Array_ && $this->queries->compile($expr)['kind'] !== 'rows') {
                throw new Unsupported('a single model or a count is not compiled as the whole response yet');
            }

            return ["let mut out = Json::new();\n" . $this->json($expr) . "Ok(Reply::json(out.into_bytes()))\n", []];
        }

        throw new Unsupported('the returned value is not compiled yet');
    }

    private function returnedExpression(ReflectionFunction $reflection): Expr
    {
        $file = (string) $reflection->getFileName();
        $ast = $this->files[$file] ??= $this->parse($file);

        $matches = (new NodeFinder())->find($ast, fn (Node $node) => ($node instanceof Expr\Closure || $node instanceof ArrowFunction)
            && $node->getStartLine() === $reflection->getStartLine()
            && $node->getEndLine() === $reflection->getEndLine());

        if (count($matches) !== 1) {
            throw new Unsupported('the closure source could not be located unambiguously');
        }

        $node = $matches[0];
        if ($node instanceof ArrowFunction) {
            return $node->expr;
        }

        $stmts = array_values(array_filter($node->stmts, fn ($stmt) => ! $stmt instanceof Stmt\Nop));
        if (count($stmts) !== 1 || ! $stmts[0] instanceof Stmt\Return_ || $stmts[0]->expr === null) {
            throw new Unsupported('closures are compiled when their body is a single return statement');
        }

        return $stmts[0]->expr;
    }

    /**
     * @return array<int, Node>
     */
    private function parse(string $file): array
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse((string) file_get_contents($file)) ?? [];
        $traverser = new NodeTraverser(new NameResolver());

        return $traverser->traverse($ast);
    }

    private function json(Expr $expr): string
    {
        if ($this->constants->isConstant($expr)) {
            return 'out.raw(' . Rust::string((string) json_encode($this->constants->evaluate($expr))) . ");\n";
        }

        if (QueryCompiler::looksLikeQuery($expr)) {
            $query = $this->queries->compile($expr);

            return match ($query['kind']) {
                'count' => "out.int(db::scalar_int({$query['sql']}, {$query['params']})?);\n",
                'rows' => "db::rows_json(&mut out, {$query['sql']}, {$query['params']}, {$query['casts']}, false)?;\n",
                'row' => "db::rows_json(&mut out, {$query['sql']}, {$query['params']}, {$query['casts']}, true)?;\n",
            };
        }

        if (! $expr instanceof Expr\Array_) {
            throw new Unsupported('the value ' . $expr->getType() . ' is not compiled in JSON responses yet');
        }

        $keys = [];
        foreach ($expr->items as $item) {
            if ($item === null || $item->byRef || $item->unpack) {
                throw new Unsupported('spread and by-reference array items are not compiled');
            }
            $keys[] = $item->key === null ? null : $this->constants->evaluate($item->key);
        }

        $isList = array_filter($keys, fn ($key) => $key !== null) === [];
        if (! $isList && in_array(null, $keys, true)) {
            throw new Unsupported('arrays that mix keyed and unkeyed items are not compiled');
        }
        if (! $isList && array_filter($keys, 'is_string') !== $keys) {
            throw new Unsupported('arrays with integer keys are not compiled');
        }

        $code = 'out.raw(' . Rust::string($isList ? '[' : '{') . ");\n";
        foreach ($expr->items as $index => $item) {
            $separator = $index > 0 ? ',' : '';
            $prefix = $isList ? $separator : $separator . json_encode((string) $keys[$index]) . ':';
            if ($prefix !== '') {
                $code .= 'out.raw(' . Rust::string($prefix) . ");\n";
            }
            $code .= $this->json($item->value);
        }

        return $code . 'out.raw(' . Rust::string($isList ? ']' : '}') . ");\n";
    }
}
