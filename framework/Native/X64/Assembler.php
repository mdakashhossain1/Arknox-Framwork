<?php

declare(strict_types=1);

namespace Arknox\Native\X64;

use RuntimeException;

final class Assembler
{
    public const RAX = 0;
    public const RCX = 1;
    public const RDX = 2;
    public const RBX = 3;
    public const RSP = 4;
    public const RBP = 5;
    public const RSI = 6;
    public const RDI = 7;
    public const R8 = 8;
    public const R9 = 9;
    public const R10 = 10;
    public const R11 = 11;
    public const R12 = 12;
    public const R13 = 13;
    public const R14 = 14;
    public const R15 = 15;

    public const CC_O = 0x0;
    public const CC_B = 0x2;
    public const CC_E = 0x4;
    public const CC_NE = 0x5;
    public const CC_S = 0x8;
    public const CC_NS = 0x9;
    public const CC_L = 0xC;
    public const CC_GE = 0xD;
    public const CC_LE = 0xE;
    public const CC_G = 0xF;

    public const ALU_ADD = 0x01;
    public const ALU_OR = 0x09;
    public const ALU_AND = 0x21;
    public const ALU_SUB = 0x29;
    public const ALU_XOR = 0x31;
    public const ALU_CMP = 0x39;

    private const ARG_REGISTERS = [self::RCX, self::RDX, self::R8, self::R9];

    private string $code = '';

    /** @var array<string, int> */
    private array $labels = [];

    /** @var array<int, array{int, string}> */
    private array $labelFixups = [];

    /** @var array<int, array{int, string}> */
    private array $symbolFixups = [];

    private int $labelSequence = 0;

    public static function argumentRegister(int $index): int
    {
        return self::ARG_REGISTERS[$index];
    }

    public function newLabel(string $hint = 'L'): string
    {
        return $hint . '#' . (++$this->labelSequence);
    }

    public function bind(string $label): void
    {
        if (isset($this->labels[$label])) {
            throw new RuntimeException("Label {$label} bound twice");
        }
        $this->labels[$label] = strlen($this->code);
    }

    public function labelOffset(string $label): int
    {
        return $this->labels[$label] ?? throw new RuntimeException("Unbound label {$label}");
    }

    public function size(): int
    {
        return strlen($this->code);
    }

    public function movRegReg(int $dst, int $src): void
    {
        $this->rex(true, $src, $dst);
        $this->bytes(0x89, 0xC0 | (($src & 7) << 3) | ($dst & 7));
    }

    public function load(int $dst, int $base, int $disp): void
    {
        $this->rex(true, $dst, $base);
        $this->bytes(0x8B);
        $this->memory($dst, $base, $disp);
    }

    public function store(int $base, int $disp, int $src): void
    {
        $this->rex(true, $src, $base);
        $this->bytes(0x89);
        $this->memory($src, $base, $disp);
    }

    public function storeImm(int $base, int $disp, int $imm32): void
    {
        $this->rex(true, 0, $base);
        $this->bytes(0xC7);
        $this->memory(0, $base, $disp);
        $this->imm32($imm32);
    }

    public function storeByte(int $base, int $disp, int $src): void
    {
        $this->rex(false, $src, $base, $src >= 4 && $src <= 7);
        $this->bytes(0x88);
        $this->memory($src, $base, $disp);
    }

    public function storeByteImm(int $base, int $disp, int $imm8): void
    {
        $this->rex(false, 0, $base);
        $this->bytes(0xC6);
        $this->memory(0, $base, $disp);
        $this->bytes($imm8);
    }

    public function lea(int $dst, int $base, int $disp): void
    {
        $this->rex(true, $dst, $base);
        $this->bytes(0x8D);
        $this->memory($dst, $base, $disp);
    }

    public function movImm(int $dst, int $value): void
    {
        if ($value === 0) {
            $this->aluRegReg(self::ALU_XOR, $dst, $dst);
            return;
        }
        $this->rex(true, 0, $dst);
        if ($value >= -2147483648 && $value <= 2147483647) {
            $this->bytes(0xC7, 0xC0 | ($dst & 7));
            $this->imm32($value);
            return;
        }
        $this->bytes(0xB8 + ($dst & 7));
        $this->code .= pack('P', $value);
    }

    public function aluRegReg(int $opcode, int $dst, int $src): void
    {
        $this->rex(true, $src, $dst);
        $this->bytes($opcode, 0xC0 | (($src & 7) << 3) | ($dst & 7));
    }

    public function aluImm(int $opcode, int $reg, int $imm32): void
    {
        $extension = match ($opcode) {
            self::ALU_ADD => 0,
            self::ALU_OR => 1,
            self::ALU_AND => 4,
            self::ALU_SUB => 5,
            self::ALU_XOR => 6,
            self::ALU_CMP => 7,
            default => throw new RuntimeException('Unsupported ALU immediate opcode'),
        };
        $this->rex(true, 0, $reg);
        $this->bytes(0x81, 0xC0 | ($extension << 3) | ($reg & 7));
        $this->imm32($imm32);
    }

    public function imul(int $dst, int $src): void
    {
        $this->rex(true, $dst, $src);
        $this->bytes(0x0F, 0xAF, 0xC0 | (($dst & 7) << 3) | ($src & 7));
    }

    public function imulImm(int $dst, int $src, int $imm32): void
    {
        $this->rex(true, $dst, $src);
        $this->bytes(0x69, 0xC0 | (($dst & 7) << 3) | ($src & 7));
        $this->imm32($imm32);
    }

    public function cqo(): void
    {
        $this->bytes(0x48, 0x99);
    }

    public function idiv(int $reg): void
    {
        $this->unaryGroup3(7, $reg);
    }

    public function div(int $reg): void
    {
        $this->unaryGroup3(6, $reg);
    }

    public function neg(int $reg): void
    {
        $this->unaryGroup3(3, $reg);
    }

    public function not(int $reg): void
    {
        $this->unaryGroup3(2, $reg);
    }

    public function shlCl(int $reg): void
    {
        $this->rex(true, 0, $reg);
        $this->bytes(0xD3, 0xE0 | ($reg & 7));
    }

    public function sarCl(int $reg): void
    {
        $this->rex(true, 0, $reg);
        $this->bytes(0xD3, 0xF8 | ($reg & 7));
    }

    public function sarImm(int $reg, int $count): void
    {
        $this->rex(true, 0, $reg);
        $this->bytes(0xC1, 0xF8 | ($reg & 7), $count);
    }

    public function test(int $a, int $b): void
    {
        $this->rex(true, $b, $a);
        $this->bytes(0x85, 0xC0 | (($b & 7) << 3) | ($a & 7));
    }

    public function setccRax(int $cc): void
    {
        $this->bytes(0x0F, 0x90 | $cc, 0xC0);
        $this->zeroExtendAl();
    }

    public function zeroExtendAl(): void
    {
        $this->bytes(0x0F, 0xB6, 0xC0);
    }

    public function cmovcc(int $cc, int $dst, int $src): void
    {
        $this->rex(true, $dst, $src);
        $this->bytes(0x0F, 0x40 | $cc, 0xC0 | (($dst & 7) << 3) | ($src & 7));
    }

    public function push(int $reg): void
    {
        if ($reg >= 8) {
            $this->bytes(0x41);
        }
        $this->bytes(0x50 + ($reg & 7));
    }

    public function pop(int $reg): void
    {
        if ($reg >= 8) {
            $this->bytes(0x41);
        }
        $this->bytes(0x58 + ($reg & 7));
    }

    public function ret(): void
    {
        $this->bytes(0xC3);
    }

    public function jmp(string $label): void
    {
        $this->bytes(0xE9);
        $this->labelRel32($label);
    }

    public function jcc(int $cc, string $label): void
    {
        $this->bytes(0x0F, 0x80 | $cc);
        $this->labelRel32($label);
    }

    public function call(string $label): void
    {
        $this->bytes(0xE8);
        $this->labelRel32($label);
    }

    public function callImport(string $symbol): void
    {
        $this->bytes(0xFF, 0x15);
        $this->symbolRel32($symbol);
    }

    public function leaSymbol(int $dst, string $symbol): void
    {
        $this->rex(true, $dst, 0);
        $this->bytes(0x8D, (($dst & 7) << 3) | 0x05);
        $this->symbolRel32($symbol);
    }

    /**
     * @param array<int, int> $savedRegisters
     */
    public function prologue(int $frameBytes, array $savedRegisters = []): void
    {
        $this->push(self::RBP);
        $this->movRegReg(self::RBP, self::RSP);
        foreach ($savedRegisters as $register) {
            $this->push($register);
        }
        if ($frameBytes > 0) {
            $this->aluImm(self::ALU_SUB, self::RSP, $frameBytes);
        }
    }

    /**
     * @param array<int, int> $savedRegisters
     */
    public function epilogue(array $savedRegisters = []): void
    {
        if ($savedRegisters === []) {
            $this->movRegReg(self::RSP, self::RBP);
        } else {
            $this->lea(self::RSP, self::RBP, -8 * count($savedRegisters));
            foreach (array_reverse($savedRegisters) as $register) {
                $this->pop($register);
            }
        }
        $this->pop(self::RBP);
        $this->ret();
    }

    /**
     * @param callable(string): int $symbolRva
     */
    public function link(int $textRva, callable $symbolRva): string
    {
        $code = $this->code;
        foreach ($this->labelFixups as [$offset, $label]) {
            $code = substr_replace($code, pack('V', ($this->labelOffset($label) - ($offset + 4)) & 0xFFFFFFFF), $offset, 4);
        }
        foreach ($this->symbolFixups as [$offset, $symbol]) {
            $relative = $symbolRva($symbol) - ($textRva + $offset + 4);
            $code = substr_replace($code, pack('V', $relative & 0xFFFFFFFF), $offset, 4);
        }

        return $code;
    }

    private function unaryGroup3(int $extension, int $reg): void
    {
        $this->rex(true, 0, $reg);
        $this->bytes(0xF7, 0xC0 | ($extension << 3) | ($reg & 7));
    }

    private function memory(int $reg, int $base, int $disp): void
    {
        $this->bytes(0x80 | (($reg & 7) << 3) | ($base & 7));
        if (($base & 7) === self::RSP) {
            $this->bytes(0x24);
        }
        $this->imm32($disp);
    }

    private function rex(bool $wide, int $reg, int $rm, bool $force = false): void
    {
        $rex = 0x40 | ($wide ? 0x08 : 0) | ((($reg >> 3) & 1) << 2) | (($rm >> 3) & 1);
        if ($rex !== 0x40 || $force) {
            $this->bytes($rex);
        }
    }

    private function labelRel32(string $label): void
    {
        $this->labelFixups[] = [strlen($this->code), $label];
        $this->code .= "\0\0\0\0";
    }

    private function symbolRel32(string $symbol): void
    {
        $this->symbolFixups[] = [strlen($this->code), $symbol];
        $this->code .= "\0\0\0\0";
    }

    private function imm32(int $value): void
    {
        $this->code .= pack('V', $value & 0xFFFFFFFF);
    }

    private function bytes(int ...$bytes): void
    {
        foreach ($bytes as $byte) {
            $this->code .= chr($byte & 0xFF);
        }
    }
}
