<?php

namespace Arknox\Support\Facades;

use Arknox\Concurrency\ConcurrencyManager;

/**
 * @method static mixed driver(string|null $name = null)
 * @method static \Arknox\Concurrency\ProcessDriver createProcessDriver()
 * @method static \Arknox\Concurrency\ForkDriver createForkDriver()
 * @method static \Arknox\Concurrency\SyncDriver createSyncDriver()
 * @method static string getDefaultInstance()
 * @method static void setDefaultInstance(string $name)
 * @method static array getInstanceConfig(string $name)
 * @method static mixed instance(string|null $name = null)
 * @method static \Arknox\Concurrency\ConcurrencyManager forgetInstance(array|string|null $name = null)
 * @method static void purge(string|null $name = null)
 * @method static \Arknox\Concurrency\ConcurrencyManager extend(string $name, \Closure $callback)
 * @method static \Arknox\Concurrency\ConcurrencyManager setApplication(\Arknox\Contracts\Foundation\Application $app)
 * @method static array run(\Closure|array $tasks)
 * @method static \Arknox\Support\Defer\DeferredCallback defer(\Closure|array $tasks)
 *
 * @see \Arknox\Concurrency\ConcurrencyManager
 */
class Concurrency extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return ConcurrencyManager::class;
    }
}
