<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;

final class ConstantEvaluator
{
    private const PURE_FUNCTIONS = ['range', 'strtoupper', 'strtolower', 'ucfirst', 'str_repeat', 'implode', 'array_merge', 'count', 'max', 'min', 'abs'];

    private readonly ConstExprEvaluator $evaluator;

    public function __construct()
    {
        $this->evaluator = new ConstExprEvaluator(function (Expr $expr) {
            if ($expr instanceof ConstFetch && ! str_contains($expr->name->toString(), "\\") && defined($expr->name->toString())) {
                return constant($expr->name->toString());
            }
            if ($expr instanceof FuncCall && $expr->name instanceof Name) {
                $name = strtolower($expr->name->toString());
                $args = array_map(fn ($arg) => $arg instanceof Arg && ! $arg->unpack && $arg->name === null
                    ? $this->evaluate($arg->value)
                    : throw new Unsupported('function arguments must be plain values'), $expr->args);

                if ($name === 'config' && count($args) === 1 && is_string($args[0])) {
                    return config($args[0]);
                }
                if (in_array($name, self::PURE_FUNCTIONS, true)) {
                    return $name(...$args);
                }
            }

            throw new Unsupported('this expression is not known at build time');
        });
    }

    public function evaluate(Expr $expr): mixed
    {
        try {
            return $this->evaluator->evaluateDirectly($expr);
        } catch (ConstExprEvaluationException $e) {
            throw new Unsupported($e->getMessage());
        }
    }

    public function isConstant(Expr $expr): bool
    {
        try {
            $this->evaluate($expr);

            return true;
        } catch (Unsupported) {
            return false;
        }
    }
}
