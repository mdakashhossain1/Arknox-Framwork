<?php

namespace Arknox\Support\Facades;

use Closure;
use Arknox\Process\Factory;

/**
 * @method static \Arknox\Process\PendingProcess command(array|string $command)
 * @method static \Arknox\Process\PendingProcess path(string $path)
 * @method static \Arknox\Process\PendingProcess timeout(int $timeout)
 * @method static \Arknox\Process\PendingProcess idleTimeout(int $timeout)
 * @method static \Arknox\Process\PendingProcess forever()
 * @method static \Arknox\Process\PendingProcess env(array $environment)
 * @method static \Arknox\Process\PendingProcess input(\Traversable|resource|string|int|float|bool|null $input)
 * @method static \Arknox\Process\PendingProcess quietly()
 * @method static \Arknox\Process\PendingProcess tty(bool $tty = true)
 * @method static \Arknox\Process\PendingProcess options(array $options)
 * @method static \Arknox\Contracts\Process\ProcessResult run(array|string|null $command = null, callable|null $output = null)
 * @method static \Arknox\Process\InvokedProcess start(array|string|null $command = null, callable|null $output = null)
 * @method static bool supportsTty()
 * @method static \Arknox\Process\PendingProcess withFakeHandlers(array $fakeHandlers)
 * @method static \Arknox\Process\PendingProcess|mixed when(\Closure|mixed|null $value = null, callable|null $callback = null, callable|null $default = null)
 * @method static \Arknox\Process\PendingProcess|mixed unless(\Closure|mixed|null $value = null, callable|null $callback = null, callable|null $default = null)
 * @method static \Arknox\Process\FakeProcessResult result(array|string $output = '', array|string $errorOutput = '', int $exitCode = 0)
 * @method static \Arknox\Process\FakeProcessDescription describe()
 * @method static \Arknox\Process\FakeProcessSequence sequence(array $processes = [])
 * @method static bool isRecording()
 * @method static \Arknox\Process\Factory recordIfRecording(\Arknox\Process\PendingProcess $process, \Arknox\Contracts\Process\ProcessResult $result)
 * @method static \Arknox\Process\Factory record(\Arknox\Process\PendingProcess $process, \Arknox\Contracts\Process\ProcessResult $result)
 * @method static \Arknox\Process\Factory preventStrayProcesses(bool $prevent = true)
 * @method static bool preventingStrayProcesses()
 * @method static \Arknox\Process\Factory assertRan(\Closure|string $callback)
 * @method static \Arknox\Process\Factory assertRanTimes(\Closure|string $callback, int $times = 1)
 * @method static \Arknox\Process\Factory assertNotRan(\Closure|string $callback)
 * @method static \Arknox\Process\Factory assertDidntRun(\Closure|string $callback)
 * @method static \Arknox\Process\Factory assertNothingRan()
 * @method static \Arknox\Process\Pool pool(callable $callback)
 * @method static \Arknox\Contracts\Process\ProcessResult pipe(callable|array $callback, callable|null $output = null)
 * @method static \Arknox\Process\ProcessPoolResults concurrently(callable $callback, callable|null $output = null)
 * @method static \Arknox\Process\PendingProcess newPendingProcess()
 * @method static void macro(string $name, object|callable $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool hasMacro(string $name)
 * @method static void flushMacros()
 * @method static mixed macroCall(string $method, array $parameters)
 *
 * @see \Arknox\Process\PendingProcess
 * @see \Arknox\Process\Factory
 */
class Process extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return Factory::class;
    }

    /**
     * Indicate that the process factory should fake processes.
     *
     * @param  \Closure|array|null  $callback
     * @return \Arknox\Process\Factory
     */
    public static function fake(Closure|array|null $callback = null)
    {
        return tap(static::getFacadeRoot(), function ($fake) use ($callback) {
            static::swap($fake->fake($callback));
        });
    }
}
