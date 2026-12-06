<?php

declare(strict_types=1);

namespace Arknox\Native\Rust;

use Arknox\Native\Analyzer;
use Arknox\Native\FunctionInfo;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use RuntimeException;

/**
 * Generated Rust keeps every statement on the same line number as its PHP source,
 * so rustc's panic locations point straight back at the PHP file.
 */
final class RustEmitter
{
    private const RUST_TYPES = ['int' => 'i64', 'bool' => 'bool', 'void' => '()'];

    private const OPERATORS = [
        BinaryOp\Plus::class => '+',
        BinaryOp\Minus::class => '-',
        BinaryOp\Mul::class => '*',
        BinaryOp\BitwiseAnd::class => '&',
        BinaryOp\BitwiseOr::class => '|',
        BinaryOp\BitwiseXor::class => '^',
        BinaryOp\Smaller::class => '<',
        BinaryOp\SmallerOrEqual::class => '<=',
        BinaryOp\Greater::class => '>',
        BinaryOp\GreaterOrEqual::class => '>=',
        BinaryOp\Identical::class => '==',
        BinaryOp\Equal::class => '==',
        BinaryOp\NotIdentical::class => '!=',
        BinaryOp\NotEqual::class => '!=',
        BinaryOp\BooleanAnd::class => '&&',
        BinaryOp\LogicalAnd::class => '&&',
        BinaryOp\BooleanOr::class => '||',
        BinaryOp\LogicalOr::class => '||',
    ];

    private const HELPERS = [
        BinaryOp\Mod::class => 'php_rem',
        BinaryOp\ShiftLeft::class => 'php_shl',
        BinaryOp\ShiftRight::class => 'php_shr',
    ];

    private string $out = '';
    private int $line = 1;
    private int $labels = 0;

    /** @var array<int, array{string, string}> */
    private array $loops = [];

    /**
     * @param array<string, FunctionInfo> $functions
     */
    public function emit(array $functions, string $phpFile, bool $isDll): string
    {
        $this->out = '#![allow(unused_mut, unused_variables, unused_assignments, unused_parens, unused_braces, unreachable_code, dead_code, non_snake_case, while_true)] use std::io::Write;';
        $this->line = 1;

        foreach ($functions as $function) {
            $this->function($function);
        }

        $this->out .= "\n\n" . $this->runtime($phpFile);
        $this->out .= $isDll ? $this->exports($functions) : $this->entryPoint($functions['main']);

        return $this->out;
    }

    private function function(FunctionInfo $function): void
    {
        $this->moveTo($function->node);
        $params = array_map(
            static fn (array $p): string => 'mut v_' . $p['name'] . ': ' . self::RUST_TYPES[$p['type']],
            $function->params,
        );
        $this->out .= 'fn f_' . $function->name . '(' . implode(', ', $params) . ') -> ' . self::RUST_TYPES[$function->returnType] . ' {';

        foreach ($function->locals as $name => $local) {
            if (!in_array($name, array_column($function->params, 'name'), true)) {
                $this->out .= ' let mut v_' . $name . ': ' . self::RUST_TYPES[$local['type']] . ' = ' . ($local['type'] === 'bool' ? 'false' : '0') . ';';
            }
        }

        $this->statements($function->node->stmts);
        $this->out .= $function->returnType === 'void' ? ' }' : ' unreachable!() }';
    }

    /**
     * @param array<int, Stmt> $stmts
     */
    private function statements(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt->getAttribute('ark_dead') === true) {
                return;
            }
            $this->statement($stmt);
        }
    }

    private function statement(Stmt $stmt): void
    {
        $this->moveTo($stmt);

        switch (true) {
            case $stmt instanceof Stmt\Expression:
                $this->out .= ' let _ = ' . $this->expr($stmt->expr) . ';';
                return;

            case $stmt instanceof Stmt\Echo_:
                foreach ($stmt->exprs as $expr) {
                    $this->echo($expr);
                }
                return;

            case $stmt instanceof Stmt\Return_:
                $this->out .= $stmt->expr === null ? ' return;' : ' return ' . $this->expr($stmt->expr) . ';';
                return;

            case $stmt instanceof Stmt\If_:
                $this->out .= ' if ' . $this->expr($stmt->cond) . ' {';
                $this->statements($stmt->stmts);
                foreach ($stmt->elseifs as $elseif) {
                    $this->moveTo($elseif);
                    $this->out .= ' } else if ' . $this->expr($elseif->cond) . ' {';
                    $this->statements($elseif->stmts);
                }
                if ($stmt->else !== null) {
                    $this->moveTo($stmt->else);
                    $this->out .= ' } else {';
                    $this->statements($stmt->else->stmts);
                }
                $this->out .= ' }';
                return;

            case $stmt instanceof Stmt\While_:
                $loop = $this->label();
                $this->out .= " {$loop}: while " . $this->expr($stmt->cond) . ' {';
                $this->loopBody($stmt->stmts, $loop, "continue {$loop}");
                $this->out .= ' }';
                return;

            case $stmt instanceof Stmt\Do_:
                $loop = $this->label();
                $body = $this->label();
                $this->out .= " {$loop}: loop { {$body}: {";
                $this->loopBody($stmt->stmts, $loop, "break {$body}");
                $this->out .= ' } if !' . $this->expr($stmt->cond) . " { break {$loop}; } }";
                return;

            case $stmt instanceof Stmt\For_:
                foreach ($stmt->init as $expr) {
                    $this->out .= ' let _ = ' . $this->expr($expr) . ';';
                }
                $loop = $this->label();
                $body = $this->label();
                $this->out .= " {$loop}: loop {";
                foreach ($stmt->cond as $i => $expr) {
                    $this->out .= $i < count($stmt->cond) - 1
                        ? ' let _ = ' . $this->expr($expr) . ';'
                        : ' if !' . $this->expr($expr) . " { break {$loop}; }";
                }
                $this->out .= " {$body}: {";
                $this->loopBody($stmt->stmts, $loop, "break {$body}");
                $this->out .= ' }';
                foreach ($stmt->loop as $expr) {
                    $this->out .= ' let _ = ' . $this->expr($expr) . ';';
                }
                $this->out .= ' }';
                return;

            case $stmt instanceof Stmt\Break_:
                $this->out .= ' break ' . $this->loops[count($this->loops) - 1][0] . ';';
                return;

            case $stmt instanceof Stmt\Continue_:
                $this->out .= ' ' . $this->loops[count($this->loops) - 1][1] . ';';
                return;

            case $stmt instanceof Stmt\Block:
                $this->out .= ' {';
                $this->statements($stmt->stmts);
                $this->out .= ' }';
                return;

            case $stmt instanceof Stmt\Nop:
                return;
        }

        throw new RuntimeException('Unsupported statement reached the Rust backend: ' . $stmt->getType());
    }

    /**
     * @param array<int, Stmt> $stmts
     */
    private function loopBody(array $stmts, string $breakLabel, string $continueStatement): void
    {
        $this->loops[] = [$breakLabel, $continueStatement];
        $this->statements($stmts);
        array_pop($this->loops);
    }

    private function echo(Expr $expr): void
    {
        $values = [];
        $writes = [];
        $literal = '';
        foreach ($this->printableParts($expr) as $part) {
            if (is_string($part)) {
                $literal .= $part;
                continue;
            }
            if ($literal !== '') {
                $writes[] = 'php_out(' . self::byteString($literal) . ');';
                $literal = '';
            }
            $name = 'e' . count($values);
            $values[] = "let {$name} = " . $this->expr($part) . ';';
            $writes[] = "php_int({$name});";
        }
        if ($literal !== '') {
            $writes[] = 'php_out(' . self::byteString($literal) . ');';
        }
        $this->out .= ' { ' . implode(' ', [...$values, ...$writes]) . ' }';
    }

    /**
     * @return array<int, string|Expr>
     */
    private function printableParts(Expr $expr): array
    {
        if ($expr instanceof Scalar\String_) {
            return [$expr->value];
        }
        if ($expr instanceof BinaryOp\Concat) {
            return [...$this->printableParts($expr->left), ...$this->printableParts($expr->right)];
        }
        if ($expr instanceof Scalar\InterpolatedString) {
            $parts = [];
            foreach ($expr->parts as $part) {
                $parts = [...$parts, ...($part instanceof InterpolatedStringPart ? [$part->value] : $this->printableParts($part))];
            }
            return $parts;
        }
        $constant = $expr->getAttribute('ark_const');

        return [is_int($constant) ? (string) $constant : $expr];
    }

    private function expr(Expr $expr): string
    {
        $constant = $expr->getAttribute('ark_const');
        if ($constant !== null && !$expr instanceof Expr\Assign) {
            return self::literal($constant);
        }

        switch (true) {
            case $expr instanceof Variable:
                return 'v_' . $expr->name;

            case $expr instanceof Expr\Assign:
                $name = 'v_' . $expr->var->name;
                return "({ {$name} = " . $this->expr($expr->expr) . "; {$name} })";

            case $expr instanceof Expr\AssignOp:
                $name = 'v_' . $expr->var->name;
                return "({ {$name} = " . $this->binary(Analyzer::ASSIGN_OPS[$expr::class], $name, $this->expr($expr->expr)) . "; {$name} })";

            case $expr instanceof Expr\PreInc:
                return "({ v_{$expr->var->name} += 1; v_{$expr->var->name} })";
            case $expr instanceof Expr\PreDec:
                return "({ v_{$expr->var->name} -= 1; v_{$expr->var->name} })";
            case $expr instanceof Expr\PostInc:
                return "({ let t = v_{$expr->var->name}; v_{$expr->var->name} += 1; t })";
            case $expr instanceof Expr\PostDec:
                return "({ let t = v_{$expr->var->name}; v_{$expr->var->name} -= 1; t })";

            case $expr instanceof BinaryOp:
                return $this->binary($expr::class, $this->expr($expr->left), $this->expr($expr->right));

            case $expr instanceof Expr\BooleanNot:
            case $expr instanceof Expr\BitwiseNot:
                return '(!' . $this->expr($expr->expr) . ')';

            case $expr instanceof Expr\UnaryMinus:
                return '(-' . $this->expr($expr->expr) . ')';

            case $expr instanceof Expr\UnaryPlus:
                return $this->expr($expr->expr);

            case $expr instanceof Expr\Cast\Int_:
                $inner = $this->expr($expr->expr);
                return $expr->expr->getAttribute('ark_type') === 'bool' ? "({$inner} as i64)" : $inner;

            case $expr instanceof Expr\Cast\Bool_:
                $inner = $this->expr($expr->expr);
                return $expr->expr->getAttribute('ark_type') === 'int' ? "({$inner} != 0)" : $inner;

            case $expr instanceof Expr\Ternary:
                return '(if ' . $this->expr($expr->cond) . ' { ' . $this->expr($expr->if) . ' } else { ' . $this->expr($expr->else) . ' })';

            case $expr instanceof Expr\FuncCall:
                $args = array_map(fn (Node\Arg $arg): string => $this->expr($arg->value), $expr->args);
                $builtin = $expr->getAttribute('ark_builtin');
                return ($builtin !== null ? 'php_' . $builtin : 'f_' . $expr->name->toString()) . '(' . implode(', ', $args) . ')';
        }

        throw new RuntimeException('Unsupported expression reached the Rust backend: ' . $expr->getType());
    }

    private function binary(string $operator, string $left, string $right): string
    {
        if (isset(self::HELPERS[$operator])) {
            return self::HELPERS[$operator] . "({$left}, {$right})";
        }

        return "({$left} " . self::OPERATORS[$operator] . " {$right})";
    }

    private function moveTo(Node $node): void
    {
        $target = $node->getStartLine();
        if ($target > $this->line) {
            $this->out .= str_repeat("\n", $target - $this->line);
            $this->line = $target;
        }
    }

    private function label(): string
    {
        return "'c" . (++$this->labels);
    }

    private static function literal(int|bool $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === PHP_INT_MIN) {
            return 'i64::MIN';
        }

        return $value < 0 ? "({$value}i64)" : "{$value}i64";
    }

    private static function byteString(string $bytes): string
    {
        $escaped = '';
        foreach (str_split($bytes) as $char) {
            $code = ord($char);
            $escaped .= match (true) {
                $char === '"' => '\\"',
                $char === '\\' => '\\\\',
                $code >= 0x20 && $code < 0x7F => $char,
                default => sprintf('\\x%02x', $code),
            };
        }

        return "b\"{$escaped}\"";
    }

    private function runtime(string $phpFile): string
    {
        $file = addcslashes($phpFile, '\\"');

        return <<<RUST
            const PHP_FILE: &str = "{$file}";

            fn php_install_hook() {
                static HOOK: std::sync::Once = std::sync::Once::new();
                HOOK.call_once(|| {
                    std::panic::set_hook(Box::new(|info| {
                        let line = info.location().map(|l| l.line()).unwrap_or(0);
                        let message = info.payload_as_str().unwrap_or("explicit panic");
                        let mut out = std::io::stdout().lock();
                        let _ = write!(out, "thread 'main' panicked at {}:{}:\\n{}\\n", PHP_FILE, line, message);
                        let _ = out.flush();
                    }));
                });
            }

            fn php_out(bytes: &[u8]) {
                let mut out = std::io::stdout().lock();
                let _ = out.write_all(bytes);
                let _ = out.flush();
            }

            fn php_int(value: i64) {
                php_out(value.to_string().as_bytes());
            }

            #[track_caller]
            #[inline]
            fn php_rem(a: i64, b: i64) -> i64 {
                if b == 0 { panic!("attempt to calculate the remainder with a divisor of zero"); }
                if b == -1 { 0 } else { a % b }
            }

            #[track_caller]
            #[inline]
            fn php_intdiv(a: i64, b: i64) -> i64 {
                if b == 0 { panic!("attempt to divide by zero"); }
                match a.checked_div(b) { Some(v) => v, None => panic!("attempt to divide with overflow") }
            }

            #[track_caller]
            #[inline]
            fn php_shl(a: i64, b: i64) -> i64 {
                if b < 0 { panic!("attempt to shift by a negative amount"); }
                if b > 63 { 0 } else { a << b }
            }

            #[track_caller]
            #[inline]
            fn php_shr(a: i64, b: i64) -> i64 {
                if b < 0 { panic!("attempt to shift by a negative amount"); }
                if b > 63 { if a < 0 { -1 } else { 0 } } else { a >> b }
            }

            #[track_caller]
            #[inline]
            fn php_abs(a: i64) -> i64 {
                match a.checked_abs() { Some(v) => v, None => panic!("attempt to negate with overflow") }
            }

            #[inline]
            fn php_min(a: i64, b: i64) -> i64 { if b < a { b } else { a } }

            #[inline]
            fn php_max(a: i64, b: i64) -> i64 { if b > a { b } else { a } }

            RUST;
    }

    private function entryPoint(FunctionInfo $main): string
    {
        $exit = $main->returnType === 'void' ? 'f_main(); std::process::exit(0);' : 'let code = f_main(); std::process::exit(code as i32);';

        return "fn main() {\n    php_install_hook();\n    {$exit}\n}\n";
    }

    /**
     * @param array<string, FunctionInfo> $functions
     */
    private function exports(array $functions): string
    {
        $out = '';
        foreach ($functions as $function) {
            $params = [];
            $args = [];
            foreach ($function->params as $param) {
                $params[] = "a_{$param['name']}: " . self::RUST_TYPES[$param['type']];
                $args[] = "a_{$param['name']}";
            }
            $out .= "#[no_mangle]\npub extern \"C\" fn {$function->name}(" . implode(', ', $params) . ') -> ' . self::RUST_TYPES[$function->returnType]
                . " {\n    php_install_hook();\n    f_{$function->name}(" . implode(', ', $args) . ")\n}\n\n";
        }

        return $out;
    }
}
