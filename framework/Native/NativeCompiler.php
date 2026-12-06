<?php

declare(strict_types=1);

namespace Arknox\Native;

use Arknox\Native\Rust\RustEmitter;
use Arknox\Native\Rust\RustToolchain;
use PhpParser\Error as ParseError;
use PhpParser\ParserFactory;
use RuntimeException;

final class NativeCompiler
{
    public const TARGET_EXE = 'exe';
    public const TARGET_DLL = 'dll';
    public const BACKEND_AUTO = 'auto';
    public const BACKEND_RUST = 'rust';
    public const BACKEND_X64 = 'x64';

    /**
     * @return array{output: string, manifest: ?string, backend: string, bytes: int, functions: array<int, string>, warnings: array<int, Diagnostic>, source: string, millis: float}
     */
    public function compileFile(
        string $path,
        string $target = self::TARGET_EXE,
        ?string $output = null,
        ?string $displayName = null,
        string $backend = self::BACKEND_AUTO,
    ): array {
        $started = hrtime(true);
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new RuntimeException("cannot read source file {$path}");
        }
        $file = $displayName ?? $path;

        try {
            $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        } catch (ParseError $e) {
            $start = $e->hasColumnInfo() ? (int) $e->getAttributes()['startFilePos'] : 0;
            $end = $e->hasColumnInfo() ? (int) $e->getAttributes()['endFilePos'] : $start;
            throw new CompilationFailed([new Diagnostic('error', 'E0000', $e->getRawMessage(), $file, $start, $end, 'syntax error')], $source);
        }

        [$functions, $diagnostics] = (new Analyzer($file))->analyze($ast, $target === self::TARGET_EXE);
        usort($diagnostics, static fn (Diagnostic $a, Diagnostic $b): int => $a->startPos <=> $b->startPos);

        $errors = array_filter($diagnostics, static fn (Diagnostic $d): bool => $d->isError());
        if ($errors !== []) {
            throw new CompilationFailed($diagnostics, $source);
        }

        $output ??= preg_replace('/\.php$/i', '', $path) . '.' . $target;
        $isDll = $target === self::TARGET_DLL;
        $toolchain = $backend === self::BACKEND_X64 ? null : RustToolchain::find();
        if ($backend === self::BACKEND_RUST && $toolchain === null) {
            throw new RuntimeException('the Rust backend needs rustc: install it from https://rustup.rs or use --backend=x64');
        }

        if ($toolchain !== null) {
            $usedBackend = self::BACKEND_RUST . ' (' . $toolchain->version() . ', LLVM -O3)';
            $toolchain->compile((new RustEmitter())->emit($functions, $file, $isDll), $output, $isDll);
        } else {
            $usedBackend = self::BACKEND_X64 . ' (pure PHP)';
            $binary = (new CodeGenerator($file, $source))->generate($functions, $isDll, basename($output));
            if (@file_put_contents($output, $binary) === false) {
                throw new RuntimeException("cannot write {$output}");
            }
        }

        $manifest = null;
        if ($isDll) {
            $manifest = $output . '.json';
            file_put_contents($manifest, json_encode([
                'module' => basename($output),
                'functions' => array_map(static fn (FunctionInfo $f): array => [
                    'name' => $f->name,
                    'params' => array_column($f->params, 'type'),
                    'return' => $f->returnType,
                ], array_values($functions)),
            ], JSON_PRETTY_PRINT));
        }

        return [
            'output' => $output,
            'manifest' => $manifest,
            'backend' => $usedBackend,
            'bytes' => (int) filesize($output),
            'functions' => array_keys($functions),
            'warnings' => array_values($diagnostics),
            'source' => $source,
            'millis' => (hrtime(true) - $started) / 1e6,
        ];
    }
}
