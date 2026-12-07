<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\Foundation\Http\FormRequest;
use Arknox\Http\Request;
use Arknox\Routing\Controller;
use Arknox\Routing\Middleware\SubstituteBindings;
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
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;

final class RouteCompiler
{
    /** @var array<string, array<int, Node>> */
    private array $files = [];

    public function __construct(
        private readonly ConstantEvaluator $constants,
        private readonly QueryCompiler $queries,
        private readonly ViewCompiler $views,
        private readonly CodeCompiler $code,
    ) {
    }

    /**
     * @param array<string, string> $groups middleware group name => 'Web' or 'Api' for groups the runtime reproduces
     * @return array{kind: string, function: string, statics: list<string>, constraints: array<string, string>}
     */
    public function compile(Route $route, string $function, array $groups): array
    {
        if (array_diff($route->methods(), ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE']) !== []) {
            throw new Unsupported('OPTIONS and custom methods are not compiled');
        }
        if ($route->getDomain() !== null) {
            throw new Unsupported('domain routes are not compiled');
        }

        $middleware = $route->gatherMiddleware();
        if (count($middleware) !== 1 || ! isset($groups[$middleware[0]])) {
            throw new Unsupported('route middleware other than the web or api group is not compiled yet');
        }
        $kind = $groups[$middleware[0]];
        if ($kind === 'Web' && ! in_array('GET', $route->methods(), true)) {
            throw new Unsupported('web routes other than GET are not compiled yet');
        }
        $constraints = $this->constraints($route);

        $uses = $route->getAction('uses');
        if ($route->getActionName() === '\\' . ViewController::class || $route->getActionName() === ViewController::class) {
            if ($route->parameterNames() !== []) {
                throw new Unsupported('view routes with parameters are not compiled');
            }
            $defaults = $route->defaults;
            if (($defaults['status'] ?? 200) !== 200 || ($defaults['headers'] ?? []) !== []) {
                throw new Unsupported('view routes with a custom status or headers are not compiled');
            }
            [$body, $statics] = $this->view((string) $defaults['view'], (array) ($defaults['data'] ?? []), $function);
        } elseif ($uses instanceof Closure) {
            [$body, $statics] = $this->closure($uses, $function, $route);
        } else {
            [$body, $statics] = $this->controller($route, $function);
        }

        return [
            'kind' => $kind,
            'function' => "#[allow(unused_assignments, unused_mut, unused_variables)]
fn {$function}(ctx: &mut Ctx<'_>) -> Result<Reply> {\nlet _ = &ctx;\n{$body}}\n",
            'statics' => $statics,
            'constraints' => $constraints,
        ];
    }

    /**
     * @return array<string, string> parameter => Rust Constraint
     */
    private function constraints(Route $route): array
    {
        $constraints = [];
        foreach ($route->parameterNames() as $name) {
            if (str_ends_with($name, '?') || app('router')->getBindingCallback($name) !== null) {
                throw new Unsupported('optional and explicitly bound route parameters are not compiled');
            }
            $pattern = $route->wheres[$name] ?? null;
            $constraints[$name] = match ($pattern) {
                null => 'Constraint::Any',
                '[0-9]+' => 'Constraint::Digits',
                '[a-zA-Z]+' => 'Constraint::Alpha',
                '[a-zA-Z0-9]+' => 'Constraint::AlphaNum',
                default => throw new Unsupported('this route parameter pattern is not compiled'),
            };
        }

        return $constraints;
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
    private function closure(Closure $closure, string $function, Route $route): array
    {
        $reflection = new ReflectionFunction($closure);
        if ($reflection->getClosureUsedVariables() !== []) {
            throw new Unsupported('closures with use() variables are not compiled yet');
        }

        $node = $this->closureNode($reflection);
        $simple = $reflection->getNumberOfParameters() === 0 && $route->methods() === ['GET', 'HEAD'];
        try {
            $expr = $simple ? $this->singleReturn($node) : null;
        } catch (Unsupported) {
            $expr = null;
        }
        if ($expr === null) {
            return $this->dynamic($reflection, $this->closureStatements($node), $route, $function);
        }
        try {
            return $this->staticClosure($expr, $function);
        } catch (Unsupported) {
            return $this->dynamic($reflection, $this->closureStatements($node), $route, $function);
        }
    }

    /**
     * @return list<Stmt>
     */
    private function closureStatements(Expr\Closure|ArrowFunction $node): array
    {
        return $node instanceof ArrowFunction ? [new Stmt\Return_($node->expr)] : $node->stmts;
    }

    /**
     * @return array{string, list<string>}
     */
    private function controller(Route $route, string $function): array
    {
        [$class, $method] = array_pad(explode('@', ltrim($route->getActionName(), '\\'), 2), 2, '__invoke');
        if (! class_exists($class) || ! method_exists($class, $method)) {
            throw new Unsupported('the controller action could not be found');
        }
        $reflection = new ReflectionMethod($class, $method);
        if (! $reflection->isPublic() || $reflection->isStatic() || $reflection->isAbstract()) {
            throw new Unsupported('controller actions are compiled when they are public instance methods');
        }

        $classReflection = new ReflectionClass($class);
        $constructor = $classReflection->getConstructor();
        if ($constructor !== null && ($constructor->getNumberOfParameters() > 0 || ($this->methodNode($constructor)->stmts ?? []) !== [])) {
            throw new Unsupported('controllers with a constructor are not compiled yet');
        }
        if ($classReflection->hasMethod('callAction') && $classReflection->getMethod('callAction')->getDeclaringClass()->getName() !== Controller::class) {
            throw new Unsupported('controllers that override callAction() are not compiled');
        }

        return $this->dynamic($reflection, $this->methodNode($reflection)->stmts ?? [], $route, $function);
    }

    private function methodNode(ReflectionMethod $reflection): Stmt\ClassMethod
    {
        $file = (string) $reflection->getFileName();
        $ast = $this->files[$file] ??= $this->parse($file);
        $matches = (new NodeFinder())->find($ast, fn (Node $node) => $node instanceof Stmt\ClassMethod
            && $node->name->toLowerString() === strtolower($reflection->getName())
            && $node->getStartLine() === $reflection->getStartLine());
        if (count($matches) !== 1) {
            throw new Unsupported('the method source could not be located unambiguously');
        }

        return $matches[0];
    }

    /**
     * The rules of a FormRequest whose only customizations are a constant rules() array and an
     * authorize() that returns true.
     *
     * @param class-string<FormRequest> $class
     * @return array<mixed>
     */
    private function formRequestRules(string $class): array
    {
        $reflection = new ReflectionClass($class);
        foreach ($reflection->getMethods() as $method) {
            $declaring = $method->getDeclaringClass()->getName();
            if (is_subclass_of($declaring, FormRequest::class) && ! in_array($method->getName(), ['rules', 'authorize'], true)) {
                throw new Unsupported("FormRequests that define {$method->getName()}() are not compiled yet");
            }
        }
        if (($reflection->getDefaultProperties()['stopOnFirstFailure'] ?? false) !== false) {
            throw new Unsupported('FormRequests with stopOnFirstFailure are not compiled yet');
        }
        if ($reflection->hasMethod('authorize') && $reflection->getMethod('authorize')->getDeclaringClass()->getName() !== FormRequest::class
            && $this->constants->evaluate($this->returnedValue($this->methodNode($reflection->getMethod('authorize')))) !== true) {
            throw new Unsupported('FormRequests are compiled when authorize() returns true');
        }
        if (! $reflection->hasMethod('rules')) {
            throw new Unsupported('the FormRequest has no rules() method');
        }
        $rules = $this->constants->evaluate($this->returnedValue($this->methodNode($reflection->getMethod('rules'))));
        if (! is_array($rules)) {
            throw new Unsupported('FormRequest rules() must return a constant array');
        }

        return $rules;
    }

    private function returnedValue(Stmt\ClassMethod $method): Expr
    {
        $stmts = array_values(array_filter($method->stmts ?? [], fn ($stmt) => ! $stmt instanceof Stmt\Nop));
        if (count($stmts) !== 1 || ! $stmts[0] instanceof Stmt\Return_ || $stmts[0]->expr === null) {
            throw new Unsupported("{$method->name->toString()}() is compiled when it is a single return statement");
        }

        return $stmts[0]->expr;
    }

    /**
     * @return array{string, list<string>}
     */
    private function dynamic(ReflectionFunctionAbstract $reflection, array $stmts, Route $route, string $function): array
    {
        $names = $route->parameterNames();
        $params = [];
        $requestVars = [];
        $formRules = null;
        $bindings = [];
        $index = 0;
        $strict = str_contains((string) file_get_contents((string) $reflection->getFileName()), 'strict_types=1');
        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                if (is_subclass_of($type->getName(), FormRequest::class)) {
                    if ($formRules !== null) {
                        throw new Unsupported('actions with two FormRequests are not compiled');
                    }
                    $formRules = $this->formRequestRules($type->getName());
                } elseif (ModelCompiler::isModel($type->getName())) {
                    $bindings[$parameter->getName()] = [$type->getName(), $this->bindingIndex($route, $parameter->getName(), $names, $index), $route->bindingFieldFor($parameter->getName())];
                    $index++;

                    continue;
                } elseif ($type->getName() !== Request::class && $type->getName() !== 'Illuminate\\Http\\Request') {
                    throw new Unsupported('class-typed parameters (route model binding) are not compiled yet');
                }
                $requestVars[] = $parameter->getName();

                continue;
            }
            if (! isset($names[$index]) || $parameter->isVariadic() || $parameter->isPassedByReference()) {
                throw new Unsupported('closure parameters must match the route parameters');
            }
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : ($type === null ? 'mixed' : 'union');
            $params[$parameter->getName()] = match (true) {
                $typeName === 'int' && ! $strict => "route_int(ctx.param({$index}))?",
                in_array($typeName, ['string', 'mixed'], true) => "route_str(ctx.param({$index}))",
                default => throw new Unsupported("route parameters typed {$typeName} are not compiled"),
            };
            $index++;
        }

        $compiled = $this->code->compileRoute($stmts, $params, $requestVars, $function, $formRules, $bindings);

        return [$compiled['body'], $compiled['statics']];
    }

    /**
     * @param list<string> $names
     */
    private function bindingIndex(Route $route, string $parameter, array $names, int $index): int
    {
        if (($names[$index] ?? null) !== $parameter) {
            throw new Unsupported('route model binding is compiled when the parameter has the route segment name and position');
        }
        if (app('router')->getBindingCallback($parameter) !== null) {
            throw new Unsupported("the {$parameter} parameter has an explicit binding");
        }
        if (array_intersect(['api', 'web', SubstituteBindings::class], $route->gatherMiddleware()) === []) {
            throw new Unsupported('route model binding needs the SubstituteBindings middleware');
        }
        if ($route->getMissing() !== null || $route->enforcesScopedBindings() || $route->allowsTrashedBindings()) {
            throw new Unsupported('custom missing, scoped or trashed bindings are not compiled');
        }

        return $index;
    }

    /**
     * @return array{string, list<string>}
     */
    private function staticClosure(Expr $expr, string $function): array
    {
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

    private function closureNode(ReflectionFunction $reflection): Expr\Closure|ArrowFunction
    {
        $file = (string) $reflection->getFileName();
        $ast = $this->files[$file] ??= $this->parse($file);

        $matches = (new NodeFinder())->find($ast, fn (Node $node) => ($node instanceof Expr\Closure || $node instanceof ArrowFunction)
            && $node->getStartLine() === $reflection->getStartLine()
            && $node->getEndLine() === $reflection->getEndLine());

        if (count($matches) !== 1) {
            throw new Unsupported('the closure source could not be located unambiguously');
        }

        return $matches[0];
    }

    private function singleReturn(Expr\Closure|ArrowFunction $node): Expr
    {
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
