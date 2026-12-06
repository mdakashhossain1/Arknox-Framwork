<?php

declare(strict_types=1);

namespace Arknox\Native\Console;

use Arknox\Console\Command;
use Arknox\Native\CompilationFailed;
use Arknox\Native\NativeCompiler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'build:native')]
class BuildNativeCommand extends Command
{
    protected $signature = 'build:native
        {file : The strict PHP module to compile}
        {--dll : Build a DLL exporting every function, callable from PHP via Arknox\Native\NativeLibrary}
        {--backend=auto : rust (rustc + LLVM), x64 (pure-PHP emitter) or auto}
        {--out= : The output path}';

    protected $description = 'Compile a strict PHP module to native x86-64 machine code (.exe or .dll)';

    public function handle(NativeCompiler $compiler): int
    {
        $backend = (string) $this->option('backend');
        if (! in_array($backend, [NativeCompiler::BACKEND_AUTO, NativeCompiler::BACKEND_RUST, NativeCompiler::BACKEND_X64], true)) {
            $this->components->error("Unknown backend [{$backend}]: use auto, rust or x64.");

            return self::FAILURE;
        }

        $source = (string) $this->argument('file');
        $target = $this->option('dll') ? NativeCompiler::TARGET_DLL : NativeCompiler::TARGET_EXE;
        $color = $this->output->isDecorated();

        try {
            $result = $compiler->compileFile($source, $target, $this->option('out'), $source, $backend);
        } catch (CompilationFailed $e) {
            $this->output->write($e->render($color), false, OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['warnings'] as $warning) {
            $this->output->writeln($warning->render($result['source'], $color), OutputInterface::OUTPUT_RAW);
        }

        $this->components->info(sprintf(
            'Compiled %s → %s (%s bytes, %d %s, %s, backend: %s) in %.1f ms',
            $source,
            $result['output'],
            number_format($result['bytes']),
            count($result['functions']),
            str('function')->plural(count($result['functions'])),
            strtoupper($target),
            $result['backend'],
            $result['millis'],
        ));

        if ($result['manifest'] !== null) {
            $this->components->twoColumnDetail('FFI manifest', $result['manifest']);
        }

        return self::SUCCESS;
    }
}
