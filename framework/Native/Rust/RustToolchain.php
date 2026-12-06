<?php

declare(strict_types=1);

namespace Arknox\Native\Rust;

use RuntimeException;

final class RustToolchain
{
    public function __construct(private readonly string $rustc)
    {
    }

    public static function find(): ?self
    {
        $candidates = array_filter([
            getenv('ARKNOX_RUSTC') ?: null,
            'rustc',
            ($home = getenv('USERPROFILE') ?: getenv('HOME')) ? $home . '/.cargo/bin/rustc' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '') : null,
        ]);

        foreach ($candidates as $candidate) {
            [$code, $output] = self::run([$candidate, '--version']);
            if ($code === 0 && str_starts_with($output, 'rustc ')) {
                return new self($candidate);
            }
        }

        return null;
    }

    public function version(): string
    {
        return trim(self::run([$this->rustc, '--version'])[1]);
    }

    public function compile(string $rustSource, string $output, bool $isDll): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'arknox-native-' . bin2hex(random_bytes(6));
        mkdir($workDir, 0700, true);
        $sourcePath = $workDir . DIRECTORY_SEPARATOR . 'module.rs';
        file_put_contents($sourcePath, $rustSource);
        $artifact = $workDir . DIRECTORY_SEPARATOR . 'module.' . ($isDll ? 'dll' : 'exe');

        try {
            [$code, $log] = self::run([
                $this->rustc,
                '--edition', '2021',
                '--crate-name', 'arknox_native',
                '--crate-type', $isDll ? 'cdylib' : 'bin',
                '-C', 'opt-level=3',
                '-C', 'overflow-checks=on',
                '-C', 'codegen-units=1',
                '-C', 'debuginfo=0',
                '-C', 'strip=symbols',
                '-o', $artifact,
                $sourcePath,
            ]);
            if ($code !== 0 || !is_file($artifact)) {
                throw new RuntimeException("rustc rejected the generated code (this is an Arknox compiler bug):\n{$log}");
            }
            if (!@copy($artifact, $output)) {
                throw new RuntimeException("cannot write {$output}");
            }
        } finally {
            foreach (glob($workDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($workDir);
        }
    }

    /**
     * @param array<int, string> $command
     * @return array{int, string}
     */
    private static function run(array $command): array
    {
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            return [-1, ''];
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }
}
