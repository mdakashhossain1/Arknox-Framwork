<?php

declare(strict_types=1);

namespace Arknox\Native\Pe;

use Arknox\Native\X64\Assembler;
use RuntimeException;

final class PeImage
{
    private const FILE_ALIGNMENT = 0x200;
    private const SECTION_ALIGNMENT = 0x1000;
    private const HEADERS_SIZE = 0x400;
    private const TEXT_RVA = 0x1000;

    /** @var array<string, string> */
    private array $constants = [];

    /** @var array<string, array<int, string>> */
    private array $imports = [];

    /** @var array<string, string> */
    private array $exports = [];

    public function __construct(
        private readonly bool $isDll,
        private readonly string $moduleName,
    ) {
    }

    public function addConstant(string $symbol, string $bytes): void
    {
        $this->constants[$symbol] = $bytes;
    }

    public function import(string $dll, string $function): string
    {
        if (!in_array($function, $this->imports[$dll] ?? [], true)) {
            $this->imports[$dll][] = $function;
        }

        return self::importSymbol($function);
    }

    public static function importSymbol(string $function): string
    {
        return '__imp_' . $function;
    }

    public function export(string $name, string $label): void
    {
        $this->exports[$name] = $label;
    }

    public function build(Assembler $asm, string $entryLabel): string
    {
        $textSize = $asm->size();
        $dataRva = self::TEXT_RVA + self::align($textSize, self::SECTION_ALIGNMENT);

        [$data, $symbols, $directories] = $this->layoutData($dataRva, $asm);

        $text = $asm->link(self::TEXT_RVA, static fn (string $symbol): int => $symbols[$symbol]
            ?? throw new RuntimeException("Undefined data symbol {$symbol}"));

        $textRaw = str_pad($text, self::align(strlen($text), self::FILE_ALIGNMENT), "\xCC");
        $dataRaw = str_pad($data, self::align(max(1, strlen($data)), self::FILE_ALIGNMENT), "\0");
        $imageSize = $dataRva + self::align(max(1, strlen($data)), self::SECTION_ALIGNMENT);

        $headers = $this->headers(
            entryRva: self::TEXT_RVA + $asm->labelOffset($entryLabel),
            textVirtualSize: strlen($text),
            textRawSize: strlen($textRaw),
            dataRva: $dataRva,
            dataVirtualSize: strlen($data),
            dataRawSize: strlen($dataRaw),
            imageSize: $imageSize,
            directories: $directories,
        );

        return $headers . $textRaw . $dataRaw;
    }

    /**
     * @return array{string, array<string, int>, array<int, array{int, int}>}
     */
    private function layoutData(int $dataRva, Assembler $asm): array
    {
        $blob = '';
        $symbols = [];
        $directories = [];

        $place = static function (string $bytes, int $alignment = 8) use (&$blob, $dataRva): int {
            $blob .= str_repeat("\0", self::align(strlen($blob), $alignment) - strlen($blob));
            $rva = $dataRva + strlen($blob);
            $blob .= $bytes;

            return $rva;
        };

        foreach ($this->constants as $symbol => $bytes) {
            $symbols[$symbol] = $place($bytes, 1);
        }

        if ($this->imports !== []) {
            $descriptorRva = $place(str_repeat("\0", 20 * (count($this->imports) + 1)), 4);
            $iatStart = null;
            $iatEnd = 0;
            $descriptors = '';

            foreach ($this->imports as $dll => $functions) {
                $nameRvas = [];
                foreach ($functions as $function) {
                    $nameRvas[] = $place(pack('v', 0) . $function . "\0", 2);
                }
                $dllNameRva = $place($dll . "\0", 1);

                $thunks = '';
                foreach ($nameRvas as $rva) {
                    $thunks .= pack('P', $rva);
                }
                $thunks .= pack('P', 0);

                $lookupRva = $place($thunks, 8);
                $iatRva = $place($thunks, 8);
                $iatStart ??= $iatRva;
                $iatEnd = $iatRva + strlen($thunks);

                foreach ($functions as $i => $function) {
                    $symbols[self::importSymbol($function)] = $iatRva + 8 * $i;
                }

                $descriptors .= pack('VVVVV', $lookupRva, 0, 0, $dllNameRva, $iatRva);
            }

            $blob = substr_replace($blob, $descriptors, $descriptorRva - $dataRva, strlen($descriptors));
            $directories[1] = [$descriptorRva, 20 * (count($this->imports) + 1)];
            $directories[12] = [$iatStart, $iatEnd - $iatStart];
        }

        if ($this->exports !== []) {
            $names = array_keys($this->exports);
            sort($names, SORT_STRING);

            $exportStart = strlen($blob);
            $directoryRva = $place(str_repeat("\0", 40), 4);
            $moduleNameRva = $place($this->moduleName . "\0", 1);

            $functionTable = '';
            foreach ($names as $name) {
                $functionTable .= pack('V', self::TEXT_RVA + $asm->labelOffset($this->exports[$name]));
            }
            $functionsRva = $place($functionTable, 4);

            $nameRvas = [];
            foreach ($names as $name) {
                $nameRvas[] = $place($name . "\0", 1);
            }
            $namesRva = $place(pack('V*', ...$nameRvas), 4);
            $ordinalsRva = $place(pack('v*', ...array_keys($names)), 2);

            $directory = pack(
                'VVvvVVVVVVV',
                0, 0, 0, 0,
                $moduleNameRva,
                1,
                count($names),
                count($names),
                $functionsRva,
                $namesRva,
                $ordinalsRva,
            );
            $blob = substr_replace($blob, $directory, $directoryRva - $dataRva, 40);
            $directories[0] = [$directoryRva, strlen($blob) - $exportStart];
        }

        $relocRva = $place(pack('VVvv', self::TEXT_RVA, 12, 0, 0), 4);
        $directories[5] = [$relocRva, 12];

        return [$blob, $symbols, $directories];
    }

    /**
     * @param array<int, array{int, int}> $directories
     */
    private function headers(
        int $entryRva,
        int $textVirtualSize,
        int $textRawSize,
        int $dataRva,
        int $dataVirtualSize,
        int $dataRawSize,
        int $imageSize,
        array $directories,
    ): string {
        $dos = 'MZ' . str_repeat("\0", 0x3A) . pack('V', 0x40);

        $characteristics = 0x0022 | ($this->isDll ? 0x2000 : 0);
        $coff = 'PE' . "\0\0" . pack('vvVVVvv', 0x8664, 2, 0, 0, 0, 240, $characteristics);

        $dllCharacteristics = 0x0020 | 0x0040 | 0x0100 | ($this->isDll ? 0 : 0x8000);
        $optional = pack(
            'vCCVVVVVPVVvvvvvvVVVVvvPPPPVV',
            0x20B,
            1, 0,
            $textRawSize,
            $dataRawSize,
            0,
            $entryRva,
            self::TEXT_RVA,
            $this->isDll ? 0x180000000 : 0x140000000,
            self::SECTION_ALIGNMENT,
            self::FILE_ALIGNMENT,
            6, 0,
            0, 0,
            6, 0,
            0,
            $imageSize,
            self::HEADERS_SIZE,
            0,
            3,
            $dllCharacteristics,
            0x100000, 0x1000,
            0x100000, 0x1000,
            0,
            16,
        );
        for ($i = 0; $i < 16; $i++) {
            [$rva, $size] = $directories[$i] ?? [0, 0];
            $optional .= pack('VV', $rva, $size);
        }

        $sections = self::sectionHeader('.text', $textVirtualSize, self::TEXT_RVA, $textRawSize, self::HEADERS_SIZE, 0x60000020)
            . self::sectionHeader('.data', max(1, $dataVirtualSize), $dataRva, $dataRawSize, self::HEADERS_SIZE + $textRawSize, 0xC0000040);

        return str_pad($dos . $coff . $optional . $sections, self::HEADERS_SIZE, "\0");
    }

    private static function sectionHeader(string $name, int $virtualSize, int $rva, int $rawSize, int $rawPointer, int $flags): string
    {
        return str_pad($name, 8, "\0") . pack('VVVVVVvvV', $virtualSize, $rva, $rawSize, $rawPointer, 0, 0, 0, 0, $flags);
    }

    private static function align(int $value, int $alignment): int
    {
        return (int) (ceil($value / $alignment) * $alignment);
    }
}
