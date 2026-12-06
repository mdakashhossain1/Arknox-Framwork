<?php

declare(strict_types=1);

namespace Arknox\Native;

use PhpParser\Node;

final class Diagnostic
{
    public function __construct(
        public readonly string $level,
        public readonly string $code,
        public readonly string $message,
        public readonly string $file,
        public readonly int $startPos,
        public readonly int $endPos,
        public readonly string $label = '',
        public readonly ?string $help = null,
    ) {
    }

    public static function at(string $level, string $code, string $message, string $file, Node $node, string $label = '', ?string $help = null): self
    {
        return new self(
            $level,
            $code,
            $message,
            $file,
            (int) $node->getAttribute('startFilePos', 0),
            (int) $node->getAttribute('endFilePos', 0),
            $label,
            $help,
        );
    }

    public function isError(): bool
    {
        return $this->level === 'error';
    }

    /**
     * @return array{int, int}
     */
    public function lineAndColumn(string $source): array
    {
        $before = substr($source, 0, $this->startPos);
        $line = substr_count($before, "\n") + 1;
        $lineStart = strrpos($before, "\n");
        $column = $this->startPos - ($lineStart === false ? 0 : $lineStart + 1) + 1;

        return [$line, $column];
    }

    public function render(string $source, bool $color = true): string
    {
        [$line, $column] = $this->lineAndColumn($source);
        $lines = explode("\n", $source);
        $text = rtrim($lines[$line - 1] ?? '', "\r");
        $gutter = str_repeat(' ', strlen((string) $line));

        $paint = static fn (string $code, string $s): string => $color ? "\033[{$code}m{$s}\033[0m" : $s;
        $levelColor = $this->isError() ? '1;31' : '1;33';
        $width = max(1, min($this->endPos - $this->startPos + 1, strlen($text) - $column + 1));

        $out = $paint($levelColor, "{$this->level}[{$this->code}]") . $paint('1', ": {$this->message}") . "\n";
        $out .= $paint('1;34', "{$gutter}--> ") . "{$this->file}:{$line}:{$column}\n";
        $out .= $paint('1;34', "{$gutter} |") . "\n";
        $out .= $paint('1;34', "{$line} |") . " {$text}\n";
        $out .= $paint('1;34', "{$gutter} |") . ' ' . str_repeat(' ', $column - 1)
            . $paint($levelColor, str_repeat('^', $width) . ($this->label !== '' ? " {$this->label}" : '')) . "\n";
        if ($this->help !== null) {
            $out .= $paint('1;34', "{$gutter} =") . $paint('1', ' help') . ": {$this->help}\n";
        }

        return $out;
    }
}
