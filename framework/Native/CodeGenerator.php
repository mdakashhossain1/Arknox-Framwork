<?php

declare(strict_types=1);

namespace Arknox\Native;

use Arknox\Native\Pe\PeImage;
use Arknox\Native\X64\Assembler as A;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use RuntimeException;

final class CodeGenerator
{
    private const KERNEL32 = 'kernel32.dll';
    private const RT_WRITE = 'rt_write';
    private const RT_PRINT_INT = 'rt_print_int';
    private const RT_PANIC = 'rt_panic';

    private const ALLOCATABLE_REGISTERS = [A::RBX, A::RSI, A::RDI, A::R12, A::R13, A::R14, A::R15];

    private const IMMEDIATE_ALU = [
        BinaryOp\Plus::class => A::ALU_ADD,
        BinaryOp\Minus::class => A::ALU_SUB,
        BinaryOp\BitwiseAnd::class => A::ALU_AND,
        BinaryOp\BitwiseOr::class => A::ALU_OR,
        BinaryOp\BitwiseXor::class => A::ALU_XOR,
    ];

    private const CONDITION_CODES = [
        BinaryOp\Smaller::class => A::CC_L,
        BinaryOp\SmallerOrEqual::class => A::CC_LE,
        BinaryOp\Greater::class => A::CC_G,
        BinaryOp\GreaterOrEqual::class => A::CC_GE,
        BinaryOp\Identical::class => A::CC_E,
        BinaryOp\Equal::class => A::CC_E,
        BinaryOp\NotIdentical::class => A::CC_NE,
        BinaryOp\NotEqual::class => A::CC_NE,
    ];

    private A $asm;
    private PeImage $image;
    private FunctionInfo $function;
    private string $returnLabel = '';
    private int $depth = 0;

    /** @var array<string, int> */
    private array $registers = [];

    /** @var array<string, int> */
    private array $slots = [];

    /** @var array<int, array{string, string}> */
    private array $loops = [];

    /** @var array<string, string> */
    private array $panics = [];

    /** @var array<string, string> */
    private array $strings = [];

    /** @var array<string, bool> */
    private array $runtime = [];

    public function __construct(
        private readonly string $file,
        private readonly string $source,
    ) {
    }

    /**
     * @param array<string, FunctionInfo> $functions
     */
    public function generate(array $functions, bool $isDll, string $moduleName): string
    {
        $this->asm = new A();
        $this->image = new PeImage($isDll, $moduleName);

        foreach ($functions as $function) {
            $this->generateFunction($function);
            if ($isDll) {
                $this->image->export($function->name, $function->label());
            }
        }

        $this->asm->bind('entry');
        if ($isDll) {
            $this->asm->movImm(A::RAX, 1);
            $this->asm->ret();
        } else {
            $this->asm->aluImm(A::ALU_SUB, A::RSP, 40);
            $this->asm->call($functions['main']->label());
            $functions['main']->returnType === 'void'
                ? $this->asm->movImm(A::RCX, 0)
                : $this->asm->movRegReg(A::RCX, A::RAX);
            $this->asm->callImport($this->image->import(self::KERNEL32, 'ExitProcess'));
        }

        $this->emitPanicStubs();
        $this->emitRuntime();

        return $this->image->build($this->asm, 'entry');
    }

    private function generateFunction(FunctionInfo $function): void
    {
        $this->function = $function;
        $this->returnLabel = $this->asm->newLabel('ret_' . $function->name);
        $this->depth = 0;
        $saved = $this->allocateVariables($function);
        $frame = 8 * count($this->slots);
        $frame += (8 * count($saved) + $frame) % 16;

        $this->asm->bind($function->label());
        $this->asm->prologue($frame, $saved);

        foreach ($function->params as $i => $param) {
            if ($i < 4) {
                $this->asm->movRegReg(A::RAX, A::argumentRegister($i));
            } else {
                $this->asm->load(A::RAX, A::RBP, 48 + 8 * ($i - 4));
            }
            if ($param['type'] === 'bool') {
                $this->asm->zeroExtendAl();
            }
            $this->storeVariable($param['name'], A::RAX);
        }

        $this->statements($function->node->stmts);

        $this->asm->bind($this->returnLabel);
        $this->asm->epilogue($saved);
    }

    /**
     * @return array<int, int> callee-saved registers the function must preserve
     */
    private function allocateVariables(FunctionInfo $function): array
    {
        $weights = array_fill_keys(array_keys($function->locals), 0);
        $this->weighVariables($function->node->stmts, 1, $weights);
        arsort($weights);

        $this->registers = [];
        $this->slots = [];
        $pool = self::ALLOCATABLE_REGISTERS;
        foreach (array_keys($weights) as $name) {
            if ($pool === []) {
                break;
            }
            $this->registers[$name] = array_shift($pool);
        }

        $saved = array_values($this->registers);
        foreach (array_keys($function->locals) as $name) {
            if (!isset($this->registers[$name])) {
                $this->slots[$name] = -8 * (count($saved) + count($this->slots) + 1);
            }
        }

        return $saved;
    }

    /**
     * @param array<string, int> $weights
     */
    private function weighVariables(mixed $node, int $weight, array &$weights): void
    {
        if (is_array($node)) {
            foreach ($node as $child) {
                $this->weighVariables($child, $weight, $weights);
            }
            return;
        }
        if (!$node instanceof Node) {
            return;
        }
        if ($node instanceof Variable && is_string($node->name) && isset($weights[$node->name])) {
            $weights[$node->name] += $weight;
        }
        $inner = $node instanceof Stmt\While_ || $node instanceof Stmt\Do_ || $node instanceof Stmt\For_ ? min($weight * 10, 1_000_000) : $weight;
        foreach ($node->getSubNodeNames() as $name) {
            $this->weighVariables($node->$name, $inner, $weights);
        }
    }

    private function registerOf(Expr $expr): ?int
    {
        return $expr instanceof Variable && is_string($expr->name) ? ($this->registers[$expr->name] ?? null) : null;
    }

    private function loadVariable(int $register, string $name): void
    {
        if (isset($this->registers[$name])) {
            if ($this->registers[$name] !== $register) {
                $this->asm->movRegReg($register, $this->registers[$name]);
            }
            return;
        }
        $this->asm->load($register, A::RBP, $this->slots[$name]);
    }

    private function storeVariable(string $name, int $register): void
    {
        if (isset($this->registers[$name])) {
            $this->asm->movRegReg($this->registers[$name], $register);
            return;
        }
        $this->asm->store(A::RBP, $this->slots[$name], $register);
    }

    private static function fitsImm32(mixed $value): bool
    {
        return $value !== null && (int) $value >= -2147483648 && (int) $value <= 2147483647;
    }

    private function compare(Expr $left, Expr $right): void
    {
        $leftRegister = $this->registerOf($left);
        $constant = $right->getAttribute('ark_const');
        if ($leftRegister !== null && self::fitsImm32($constant)) {
            $this->asm->aluImm(A::ALU_CMP, $leftRegister, (int) $constant);
            return;
        }
        $rightRegister = $this->registerOf($right);
        if ($leftRegister !== null && $rightRegister !== null) {
            $this->asm->aluRegReg(A::ALU_CMP, $leftRegister, $rightRegister);
            return;
        }
        if (self::fitsImm32($constant)) {
            $this->expression($left);
            $this->asm->aluImm(A::ALU_CMP, A::RAX, (int) $constant);
            return;
        }
        $this->operands($left, $right);
        $this->asm->aluRegReg(A::ALU_CMP, A::RAX, A::RCX);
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
        switch (true) {
            case $stmt instanceof Stmt\Expression:
                $this->expression($stmt->expr);
                return;

            case $stmt instanceof Stmt\Echo_:
                foreach ($stmt->exprs as $expr) {
                    $this->echo($expr);
                }
                return;

            case $stmt instanceof Stmt\Return_:
                if ($stmt->expr !== null) {
                    $this->expression($stmt->expr);
                }
                $this->asm->jmp($this->returnLabel);
                return;

            case $stmt instanceof Stmt\If_:
                $this->ifStatement($stmt);
                return;

            case $stmt instanceof Stmt\While_:
                $cond = $stmt->cond->getAttribute('ark_const');
                if ($cond === false) {
                    return;
                }
                $top = $this->asm->newLabel('while');
                $end = $this->asm->newLabel('wend');
                $this->asm->bind($top);
                if ($cond !== true) {
                    $this->jumpIfFalse($stmt->cond, $end);
                }
                $this->loopBody($stmt->stmts, $end, $top);
                $this->asm->jmp($top);
                $this->asm->bind($end);
                return;

            case $stmt instanceof Stmt\Do_:
                $top = $this->asm->newLabel('do');
                $continue = $this->asm->newLabel('dcont');
                $end = $this->asm->newLabel('dend');
                $this->asm->bind($top);
                $this->loopBody($stmt->stmts, $end, $continue);
                $this->asm->bind($continue);
                $cond = $stmt->cond->getAttribute('ark_const');
                if ($cond === true) {
                    $this->asm->jmp($top);
                } elseif ($cond !== false) {
                    $this->jumpIfTrue($stmt->cond, $top);
                }
                $this->asm->bind($end);
                return;

            case $stmt instanceof Stmt\For_:
                foreach ($stmt->init as $expr) {
                    $this->expression($expr);
                }
                $top = $this->asm->newLabel('for');
                $continue = $this->asm->newLabel('fcont');
                $end = $this->asm->newLabel('fend');
                $this->asm->bind($top);
                foreach ($stmt->cond as $i => $expr) {
                    if ($i < count($stmt->cond) - 1) {
                        $this->expression($expr);
                    } elseif ($expr->getAttribute('ark_const') === false) {
                        $this->asm->jmp($end);
                    } elseif ($expr->getAttribute('ark_const') !== true) {
                        $this->jumpIfFalse($expr, $end);
                    }
                }
                $this->loopBody($stmt->stmts, $end, $continue);
                $this->asm->bind($continue);
                foreach ($stmt->loop as $expr) {
                    $this->expression($expr);
                }
                $this->asm->jmp($top);
                $this->asm->bind($end);
                return;

            case $stmt instanceof Stmt\Break_:
                $this->asm->jmp($this->loops[count($this->loops) - 1][0]);
                return;

            case $stmt instanceof Stmt\Continue_:
                $this->asm->jmp($this->loops[count($this->loops) - 1][1]);
                return;

            case $stmt instanceof Stmt\Block:
                $this->statements($stmt->stmts);
                return;

            case $stmt instanceof Stmt\Nop:
                return;
        }

        throw new RuntimeException('Unsupported statement reached code generation: ' . $stmt->getType());
    }

    /**
     * @param array<int, Stmt> $stmts
     */
    private function loopBody(array $stmts, string $break, string $continue): void
    {
        $this->loops[] = [$break, $continue];
        $this->statements($stmts);
        array_pop($this->loops);
    }

    private function ifStatement(Stmt\If_ $stmt): void
    {
        $end = $this->asm->newLabel('endif');
        $branches = [[$stmt->cond, $stmt->stmts]];
        foreach ($stmt->elseifs as $elseif) {
            $branches[] = [$elseif->cond, $elseif->stmts];
        }

        foreach ($branches as [$cond, $body]) {
            $constant = $cond->getAttribute('ark_const');
            if ($constant === false) {
                continue;
            }
            if ($constant === true) {
                $this->statements($body);
                $this->asm->bind($end);
                return;
            }
            $next = $this->asm->newLabel('else');
            $this->jumpIfFalse($cond, $next);
            $this->statements($body);
            $this->asm->jmp($end);
            $this->asm->bind($next);
        }

        if ($stmt->else !== null) {
            $this->statements($stmt->else->stmts);
        }
        $this->asm->bind($end);
    }

    private function jumpIfFalse(Expr $expr, string $label): void
    {
        $constant = $expr->getAttribute('ark_const');
        if (is_bool($constant)) {
            if ($constant === false) {
                $this->asm->jmp($label);
            }
            return;
        }
        if ($expr instanceof Expr\BooleanNot) {
            $this->jumpIfTrue($expr->expr, $label);
            return;
        }
        if ($expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd) {
            $this->jumpIfFalse($expr->left, $label);
            $this->jumpIfFalse($expr->right, $label);
            return;
        }
        if ($expr instanceof BinaryOp\BooleanOr || $expr instanceof BinaryOp\LogicalOr) {
            $taken = $this->asm->newLabel('or');
            $this->jumpIfTrue($expr->left, $taken);
            $this->jumpIfFalse($expr->right, $label);
            $this->asm->bind($taken);
            return;
        }
        if (isset(self::CONDITION_CODES[$expr::class])) {
            $this->compare($expr->left, $expr->right);
            $this->asm->jcc(self::CONDITION_CODES[$expr::class] ^ 1, $label);
            return;
        }
        $this->expression($expr);
        $this->asm->test(A::RAX, A::RAX);
        $this->asm->jcc(A::CC_E, $label);
    }

    private function jumpIfTrue(Expr $expr, string $label): void
    {
        $constant = $expr->getAttribute('ark_const');
        if (is_bool($constant)) {
            if ($constant === true) {
                $this->asm->jmp($label);
            }
            return;
        }
        if ($expr instanceof Expr\BooleanNot) {
            $this->jumpIfFalse($expr->expr, $label);
            return;
        }
        if ($expr instanceof BinaryOp\BooleanOr || $expr instanceof BinaryOp\LogicalOr) {
            $this->jumpIfTrue($expr->left, $label);
            $this->jumpIfTrue($expr->right, $label);
            return;
        }
        if ($expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd) {
            $skip = $this->asm->newLabel('and');
            $this->jumpIfFalse($expr->left, $skip);
            $this->jumpIfTrue($expr->right, $label);
            $this->asm->bind($skip);
            return;
        }
        if (isset(self::CONDITION_CODES[$expr::class])) {
            $this->compare($expr->left, $expr->right);
            $this->asm->jcc(self::CONDITION_CODES[$expr::class], $label);
            return;
        }
        $this->expression($expr);
        $this->asm->test(A::RAX, A::RAX);
        $this->asm->jcc(A::CC_NE, $label);
    }

    private function expression(Expr $expr): void
    {
        $constant = $expr->getAttribute('ark_const');
        if ($constant !== null && !$expr instanceof Expr\Assign) {
            $this->asm->movImm(A::RAX, (int) $constant);
            return;
        }

        switch (true) {
            case $expr instanceof Variable:
                $this->loadVariable(A::RAX, $expr->name);
                return;

            case $expr instanceof Expr\Assign:
                $this->expression($expr->expr);
                $this->storeVariable($expr->var->name, A::RAX);
                return;

            case $expr instanceof Expr\AssignOp:
                $this->operands($expr->var, $expr->expr);
                $this->arithmetic(Analyzer::ASSIGN_OPS[$expr::class], $expr, $expr->expr);
                $this->storeVariable($expr->var->name, A::RAX);
                return;

            case $expr instanceof Expr\PreInc:
            case $expr instanceof Expr\PreDec:
            case $expr instanceof Expr\PostInc:
            case $expr instanceof Expr\PostDec:
                $this->incrementDecrement($expr);
                return;

            case $expr instanceof BinaryOp\BooleanAnd:
            case $expr instanceof BinaryOp\BooleanOr:
            case $expr instanceof BinaryOp\LogicalAnd:
            case $expr instanceof BinaryOp\LogicalOr:
                $false = $this->asm->newLabel('bfalse');
                $end = $this->asm->newLabel('bend');
                $this->jumpIfFalse($expr, $false);
                $this->asm->movImm(A::RAX, 1);
                $this->asm->jmp($end);
                $this->asm->bind($false);
                $this->asm->movImm(A::RAX, 0);
                $this->asm->bind($end);
                return;

            case isset(self::CONDITION_CODES[$expr::class]):
                $this->compare($expr->left, $expr->right);
                $this->asm->setccRax(self::CONDITION_CODES[$expr::class]);
                return;

            case $expr instanceof BinaryOp:
                if ($this->immediateArithmetic($expr)) {
                    return;
                }
                $this->operands($expr->left, $expr->right);
                $this->arithmetic($expr::class, $expr, $expr->right);
                return;

            case $expr instanceof Expr\BooleanNot:
                $this->expression($expr->expr);
                $this->asm->aluImm(A::ALU_XOR, A::RAX, 1);
                return;

            case $expr instanceof Expr\UnaryMinus:
                $this->expression($expr->expr);
                $this->asm->neg(A::RAX);
                $this->asm->jcc(A::CC_O, $this->panic('attempt to negate with overflow', $expr));
                return;

            case $expr instanceof Expr\UnaryPlus:
                $this->expression($expr->expr);
                return;

            case $expr instanceof Expr\BitwiseNot:
                $this->expression($expr->expr);
                $this->asm->not(A::RAX);
                return;

            case $expr instanceof Expr\Cast\Int_:
                $this->expression($expr->expr);
                return;

            case $expr instanceof Expr\Cast\Bool_:
                $this->expression($expr->expr);
                if ($expr->expr->getAttribute('ark_type') === 'int') {
                    $this->asm->test(A::RAX, A::RAX);
                    $this->asm->setccRax(A::CC_NE);
                }
                return;

            case $expr instanceof Expr\Ternary:
                $else = $this->asm->newLabel('telse');
                $end = $this->asm->newLabel('tend');
                $this->jumpIfFalse($expr->cond, $else);
                $this->expression($expr->if);
                $this->asm->jmp($end);
                $this->asm->bind($else);
                $this->expression($expr->else);
                $this->asm->bind($end);
                return;

            case $expr instanceof Expr\FuncCall:
                $builtin = $expr->getAttribute('ark_builtin');
                $builtin !== null ? $this->builtin($builtin, $expr) : $this->call($expr);
                return;
        }

        throw new RuntimeException('Unsupported expression reached code generation: ' . $expr->getType());
    }

    private function operands(Expr $left, Expr $right): void
    {
        if ($this->isSimple($right)) {
            $this->expression($left);
            $this->loadSimple(A::RCX, $right);
            return;
        }
        if ($this->isSimple($left)) {
            $this->expression($right);
            $this->asm->movRegReg(A::RCX, A::RAX);
            $this->loadSimple(A::RAX, $left);
            return;
        }
        $this->expression($left);
        $this->asm->push(A::RAX);
        $this->depth++;
        $this->expression($right);
        $this->asm->movRegReg(A::RCX, A::RAX);
        $this->asm->pop(A::RAX);
        $this->depth--;
    }

    private function isSimple(Expr $expr): bool
    {
        return $expr->getAttribute('ark_const') !== null || $expr instanceof Variable;
    }

    private function loadSimple(int $register, Expr $expr): void
    {
        $constant = $expr->getAttribute('ark_const');
        if ($constant !== null) {
            $this->asm->movImm($register, (int) $constant);
            return;
        }
        $this->loadVariable($register, $expr->name);
    }

    private function arithmetic(string $operator, Node $at, Expr $right): void
    {
        $divisor = $right->getAttribute('ark_const');

        switch ($operator) {
            case BinaryOp\Plus::class:
                $this->asm->aluRegReg(A::ALU_ADD, A::RAX, A::RCX);
                $this->asm->jcc(A::CC_O, $this->panic('attempt to add with overflow', $at));
                return;
            case BinaryOp\Minus::class:
                $this->asm->aluRegReg(A::ALU_SUB, A::RAX, A::RCX);
                $this->asm->jcc(A::CC_O, $this->panic('attempt to subtract with overflow', $at));
                return;
            case BinaryOp\Mul::class:
                $this->asm->imul(A::RAX, A::RCX);
                $this->asm->jcc(A::CC_O, $this->panic('attempt to multiply with overflow', $at));
                return;
            case BinaryOp\BitwiseAnd::class:
                $this->asm->aluRegReg(A::ALU_AND, A::RAX, A::RCX);
                return;
            case BinaryOp\BitwiseOr::class:
                $this->asm->aluRegReg(A::ALU_OR, A::RAX, A::RCX);
                return;
            case BinaryOp\BitwiseXor::class:
                $this->asm->aluRegReg(A::ALU_XOR, A::RAX, A::RCX);
                return;
            case BinaryOp\Mod::class:
                $this->signedDivision($at, $divisor, true);
                return;
            case BinaryOp\ShiftLeft::class:
            case BinaryOp\ShiftRight::class:
                $this->shift($operator === BinaryOp\ShiftLeft::class, $at, $divisor);
                return;
        }

        throw new RuntimeException("Unsupported arithmetic operator {$operator}");
    }

    private function signedDivision(Node $at, int|bool|null $divisor, bool $remainder): void
    {
        $end = $this->asm->newLabel('divend');
        if ($divisor === null || $divisor === 0) {
            $this->asm->test(A::RCX, A::RCX);
            $this->asm->jcc(A::CC_E, $this->panic($remainder ? 'attempt to calculate the remainder with a divisor of zero' : 'attempt to divide by zero', $at));
        }
        if ($divisor === null || $divisor === -1) {
            $divide = $this->asm->newLabel('divide');
            $this->asm->aluImm(A::ALU_CMP, A::RCX, -1);
            $this->asm->jcc(A::CC_NE, $divide);
            if ($remainder) {
                $this->asm->movImm(A::RAX, 0);
            } else {
                $this->asm->neg(A::RAX);
                $this->asm->jcc(A::CC_O, $this->panic('attempt to divide with overflow', $at));
            }
            $this->asm->jmp($end);
            $this->asm->bind($divide);
        }
        $this->asm->cqo();
        $this->asm->idiv(A::RCX);
        if ($remainder) {
            $this->asm->movRegReg(A::RAX, A::RDX);
        }
        $this->asm->bind($end);
    }

    private function shift(bool $left, Node $at, int|bool|null $count): void
    {
        if (is_int($count) && $count >= 0 && $count <= 63) {
            $left ? $this->asm->shlCl(A::RAX) : $this->asm->sarCl(A::RAX);
            return;
        }
        $shift = $this->asm->newLabel('shift');
        $end = $this->asm->newLabel('shend');
        $this->asm->test(A::RCX, A::RCX);
        $this->asm->jcc(A::CC_S, $this->panic('attempt to shift by a negative amount', $at));
        $this->asm->aluImm(A::ALU_CMP, A::RCX, 63);
        $this->asm->jcc(A::CC_LE, $shift);
        $left ? $this->asm->movImm(A::RAX, 0) : $this->asm->sarImm(A::RAX, 63);
        $this->asm->jmp($end);
        $this->asm->bind($shift);
        $left ? $this->asm->shlCl(A::RAX) : $this->asm->sarCl(A::RAX);
        $this->asm->bind($end);
    }

    private function incrementDecrement(Expr $expr): void
    {
        $name = $expr->var->name;
        $increment = $expr instanceof Expr\PreInc || $expr instanceof Expr\PostInc;
        $post = $expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec;
        $register = $this->registers[$name] ?? null;
        $target = $register ?? ($post ? A::RCX : A::RAX);

        $this->loadVariable(A::RAX, $name);
        if ($post && $register === null) {
            $this->asm->movRegReg(A::RCX, A::RAX);
        }
        $this->asm->aluImm($increment ? A::ALU_ADD : A::ALU_SUB, $target, 1);
        $this->asm->jcc(A::CC_O, $this->panic($increment ? 'attempt to add with overflow' : 'attempt to subtract with overflow', $expr));
        if ($register === null) {
            $this->storeVariable($name, $target);
        } elseif (!$post) {
            $this->asm->movRegReg(A::RAX, $register);
        }
    }

    private function immediateArithmetic(BinaryOp $expr): bool
    {
        $operand = $expr->left;
        $constant = $expr->right->getAttribute('ark_const');
        $commutative = $expr instanceof BinaryOp\Mul || (isset(self::IMMEDIATE_ALU[$expr::class]) && !$expr instanceof BinaryOp\Minus);
        if (!self::fitsImm32($constant) && $commutative && self::fitsImm32($expr->left->getAttribute('ark_const'))) {
            $operand = $expr->right;
            $constant = $expr->left->getAttribute('ark_const');
        }
        if (!self::fitsImm32($constant)) {
            return false;
        }
        if (isset(self::IMMEDIATE_ALU[$expr::class])) {
            $this->expression($operand);
            $this->asm->aluImm(self::IMMEDIATE_ALU[$expr::class], A::RAX, (int) $constant);
            if ($expr instanceof BinaryOp\Plus || $expr instanceof BinaryOp\Minus) {
                $this->asm->jcc(A::CC_O, $this->panic($expr instanceof BinaryOp\Plus ? 'attempt to add with overflow' : 'attempt to subtract with overflow', $expr));
            }
            return true;
        }
        if ($expr instanceof BinaryOp\Mul) {
            $this->expression($operand);
            $this->asm->imulImm(A::RAX, A::RAX, (int) $constant);
            $this->asm->jcc(A::CC_O, $this->panic('attempt to multiply with overflow', $expr));
            return true;
        }

        return false;
    }

    private function builtin(string $name, Expr\FuncCall $expr): void
    {
        $args = array_map(static fn (Node\Arg $arg): Expr => $arg->value, $expr->args);

        if ($name === 'abs') {
            $this->expression($args[0]);
            $this->asm->movRegReg(A::RCX, A::RAX);
            $this->asm->neg(A::RCX);
            $this->asm->jcc(A::CC_O, $this->panic('attempt to negate with overflow', $expr));
            $this->asm->cmovcc(A::CC_NS, A::RAX, A::RCX);
            return;
        }

        $this->operands($args[0], $args[1]);
        match ($name) {
            'intdiv' => $this->signedDivision($expr, $args[1]->getAttribute('ark_const'), false),
            'min' => $this->minMax(A::CC_G),
            'max' => $this->minMax(A::CC_L),
        };
    }

    private function minMax(int $replaceWhen): void
    {
        $this->asm->aluRegReg(A::ALU_CMP, A::RAX, A::RCX);
        $this->asm->cmovcc($replaceWhen, A::RAX, A::RCX);
    }

    private function call(Expr\FuncCall $expr): void
    {
        $args = array_map(static fn (Node\Arg $arg): Expr => $arg->value, $expr->args);
        $count = count($args);

        foreach ($args as $arg) {
            $this->expression($arg);
            $this->asm->push(A::RAX);
            $this->depth++;
        }

        $area = 32 + 8 * max(0, $count - 4);
        $area += ($this->depth * 8 + $area) % 16;
        $this->asm->aluImm(A::ALU_SUB, A::RSP, $area);

        foreach ($args as $i => $arg) {
            $source = $area + 8 * ($count - 1 - $i);
            if ($i < 4) {
                $this->asm->load(A::argumentRegister($i), A::RSP, $source);
            } else {
                $this->asm->load(A::RAX, A::RSP, $source);
                $this->asm->store(A::RSP, 32 + 8 * ($i - 4), A::RAX);
            }
        }

        $this->asm->call('fn_' . $expr->name->toString());
        $this->asm->aluImm(A::ALU_ADD, A::RSP, $area + 8 * $count);
        $this->depth -= $count;
    }

    private function echo(Expr $expr): void
    {
        $parts = $this->printableParts($expr);
        $values = array_values(array_filter($parts, static fn (string|Expr $part): bool => $part instanceof Expr));
        foreach ($values as $value) {
            $this->expression($value);
            $this->asm->push(A::RAX);
            $this->depth++;
        }

        $literal = '';
        $index = 0;
        foreach ($parts as $part) {
            if (is_string($part)) {
                $literal .= $part;
                continue;
            }
            $this->writeLiteral($literal);
            $literal = '';
            $this->asm->load(A::RCX, A::RSP, 8 * (count($values) - 1 - $index++));
            $this->callRuntime(self::RT_PRINT_INT);
        }
        $this->writeLiteral($literal);

        if ($values !== []) {
            $this->asm->aluImm(A::ALU_ADD, A::RSP, 8 * count($values));
            $this->depth -= count($values);
        }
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

    private function writeLiteral(string $text): void
    {
        if ($text === '') {
            return;
        }
        $this->asm->leaSymbol(A::RCX, $this->stringSymbol($text));
        $this->asm->movImm(A::RDX, strlen($text));
        $this->callRuntime(self::RT_WRITE);
    }

    private function callRuntime(string $routine): void
    {
        $this->runtime[$routine] = true;
        $area = 32 + ($this->depth * 8) % 16;
        $this->asm->aluImm(A::ALU_SUB, A::RSP, $area);
        $this->asm->call($routine);
        $this->asm->aluImm(A::ALU_ADD, A::RSP, $area);
    }

    private function stringSymbol(string $text): string
    {
        if (!isset($this->strings[$text])) {
            $this->strings[$text] = 'str_' . count($this->strings);
            $this->image->addConstant($this->strings[$text], $text);
        }

        return $this->strings[$text];
    }

    private function panic(string $message, Node $at): string
    {
        $position = (int) $at->getAttribute('startFilePos', 0);
        $before = substr($this->source, 0, $position);
        $line = substr_count($before, "\n") + 1;
        $lineStart = strrpos($before, "\n");
        $column = $position - ($lineStart === false ? 0 : $lineStart + 1) + 1;

        $text = "thread 'main' panicked at {$this->file}:{$line}:{$column}:\n{$message}\n";

        return $this->panics[$text] ??= $this->asm->newLabel('panic');
    }

    private function emitPanicStubs(): void
    {
        foreach ($this->panics as $text => $label) {
            $this->runtime[self::RT_PANIC] = true;
            $this->asm->bind($label);
            $this->asm->aluImm(A::ALU_AND, A::RSP, -16);
            $this->asm->leaSymbol(A::RCX, $this->stringSymbol($text));
            $this->asm->movImm(A::RDX, strlen($text));
            $this->asm->aluImm(A::ALU_SUB, A::RSP, 32);
            $this->asm->call(self::RT_PANIC);
        }
    }

    private function emitRuntime(): void
    {
        if (isset($this->runtime[self::RT_PANIC])) {
            $this->runtime[self::RT_WRITE] = true;
            $this->asm->bind(self::RT_PANIC);
            $this->asm->prologue(32);
            $this->asm->call(self::RT_WRITE);
            $this->asm->movImm(A::RCX, 101);
            $this->asm->callImport($this->image->import(self::KERNEL32, 'ExitProcess'));
        }

        if (isset($this->runtime[self::RT_PRINT_INT])) {
            $this->runtime[self::RT_WRITE] = true;
            $positive = $this->asm->newLabel('pos');
            $digit = $this->asm->newLabel('digit');
            $unsigned = $this->asm->newLabel('unsigned');

            $this->asm->bind(self::RT_PRINT_INT);
            $this->asm->prologue(96);
            $this->asm->movRegReg(A::RAX, A::RCX);
            $this->asm->lea(A::R8, A::RBP, -1);
            $this->asm->movImm(A::R9, 0);
            $this->asm->test(A::RAX, A::RAX);
            $this->asm->jcc(A::CC_NS, $positive);
            $this->asm->neg(A::RAX);
            $this->asm->movImm(A::R9, 1);
            $this->asm->bind($positive);
            $this->asm->movImm(A::R10, 10);
            $this->asm->bind($digit);
            $this->asm->movImm(A::RDX, 0);
            $this->asm->div(A::R10);
            $this->asm->aluImm(A::ALU_ADD, A::RDX, ord('0'));
            $this->asm->storeByte(A::R8, 0, A::RDX);
            $this->asm->aluImm(A::ALU_SUB, A::R8, 1);
            $this->asm->test(A::RAX, A::RAX);
            $this->asm->jcc(A::CC_NE, $digit);
            $this->asm->test(A::R9, A::R9);
            $this->asm->jcc(A::CC_E, $unsigned);
            $this->asm->storeByteImm(A::R8, 0, ord('-'));
            $this->asm->aluImm(A::ALU_SUB, A::R8, 1);
            $this->asm->bind($unsigned);
            $this->asm->lea(A::RCX, A::R8, 1);
            $this->asm->lea(A::RDX, A::RBP, -1);
            $this->asm->aluRegReg(A::ALU_SUB, A::RDX, A::R8);
            $this->asm->call(self::RT_WRITE);
            $this->asm->epilogue();
        }

        if (isset($this->runtime[self::RT_WRITE])) {
            $this->asm->bind(self::RT_WRITE);
            $this->asm->prologue(64);
            $this->asm->store(A::RBP, -8, A::RCX);
            $this->asm->store(A::RBP, -16, A::RDX);
            $this->asm->movImm(A::RCX, -11);
            $this->asm->callImport($this->image->import(self::KERNEL32, 'GetStdHandle'));
            $this->asm->movRegReg(A::RCX, A::RAX);
            $this->asm->load(A::RDX, A::RBP, -8);
            $this->asm->load(A::R8, A::RBP, -16);
            $this->asm->lea(A::R9, A::RBP, -24);
            $this->asm->storeImm(A::RSP, 32, 0);
            $this->asm->callImport($this->image->import(self::KERNEL32, 'WriteFile'));
            $this->asm->epilogue();
        }
    }
}
