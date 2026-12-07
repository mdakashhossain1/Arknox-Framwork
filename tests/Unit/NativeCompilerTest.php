<?php

namespace Tests\Unit;

use Arknox\Native\CompilationFailed;
use Arknox\Native\NativeCompiler;
use PHPUnit\Framework\TestCase;

class NativeCompilerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/arknox-native-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
    }

    public function test_a_typed_module_compiles_to_a_windows_x64_image(): void
    {
        $source = $this->module('fib.php', <<<'PHP'
            <?php
            declare(strict_types=1);

            function fib(int $n): int
            {
                return $n < 2 ? $n : fib($n - 1) + fib($n - 2);
            }
            PHP);

        $result = (new NativeCompiler())->compileFile($source, NativeCompiler::TARGET_DLL, backend: NativeCompiler::BACKEND_X64);

        $this->assertContains('fib', $result['functions']);
        $this->assertSame('MZ', file_get_contents($result['output'], length: 2));
    }

    public function test_a_type_mismatch_is_reported_like_rustc(): void
    {
        $source = $this->module('bad.php', <<<'PHP'
            <?php
            declare(strict_types=1);

            function broken(int $n): int
            {
                return true;
            }
            PHP);

        try {
            (new NativeCompiler())->compileFile($source, NativeCompiler::TARGET_DLL, backend: NativeCompiler::BACKEND_X64);
            $this->fail('The module should not compile.');
        } catch (CompilationFailed $failure) {
            $errors = array_values(array_filter($failure->diagnostics, fn ($diagnostic) => $diagnostic->isError()));
            $this->assertSame('E0308', $errors[0]->code);
            $this->assertStringContainsString('error[E0308]', $failure->render(false));
        }
    }

    private function module(string $name, string $code): string
    {
        file_put_contents($path = $this->directory.'/'.$name, $code);

        return $path;
    }
}
