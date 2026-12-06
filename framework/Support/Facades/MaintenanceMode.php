<?php

namespace Arknox\Support\Facades;

use Arknox\Foundation\MaintenanceModeManager;

/**
 * @method static string getDefaultDriver()
 * @method static mixed driver(string|null $driver = null)
 * @method static \Arknox\Foundation\MaintenanceModeManager extend(string $driver, \Closure $callback)
 * @method static array getDrivers()
 * @method static \Arknox\Contracts\Container\Container getContainer()
 * @method static \Arknox\Foundation\MaintenanceModeManager setContainer(\Arknox\Contracts\Container\Container $container)
 * @method static \Arknox\Foundation\MaintenanceModeManager forgetDrivers()
 *
 * @see \Arknox\Foundation\MaintenanceModeManager
 */
class MaintenanceMode extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return MaintenanceModeManager::class;
    }
}
