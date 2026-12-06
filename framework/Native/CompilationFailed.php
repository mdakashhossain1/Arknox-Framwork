<?php

declare(strict_types=1);

namespace Arknox\Native;

use RuntimeException;

final class CompilationFailed extends RuntimeException
{
    /**
     * @param array<int, Diagnostic> $diagnostics
     */
    public function __construct(
        public readonly array $diagnostics,
        public readonly string $source,
    ) {
        $errors = count(array_filter($diagnostics, static fn (Diagnostic $d): bool => $d->isError()));
        parent::__construct("could not compile due to {$errors} previous error" . ($errors === 1 ? '' : 's'));
    }

    public function render(bool $color = true): string
    {
        $out = '';
        foreach ($this->diagnostics as $diagnostic) {
            $out .= $diagnostic->render($this->source, $color) . "\n";
        }

        return $out . ($color ? "\033[1;31merror\033[0m" : 'error') . ": {$this->getMessage()}\n";
    }
}
