<?php

namespace Arknox\Support\Facades;

/**
 * @method static \Arknox\Hashing\BcryptHasher createBcryptDriver()
 * @method static \Arknox\Hashing\ArgonHasher createArgonDriver()
 * @method static \Arknox\Hashing\Argon2IdHasher createArgon2idDriver()
 * @method static array info(string $hashedValue)
 * @method static string make(string $value, array $options = [])
 * @method static bool check(string $value, string $hashedValue, array $options = [])
 * @method static bool needsRehash(string $hashedValue, array $options = [])
 * @method static bool isHashed(string $value)
 * @method static string getDefaultDriver()
 * @method static mixed driver(string|null $driver = null)
 * @method static \Arknox\Hashing\HashManager extend(string $driver, \Closure $callback)
 * @method static array getDrivers()
 * @method static \Arknox\Contracts\Container\Container getContainer()
 * @method static \Arknox\Hashing\HashManager setContainer(\Arknox\Contracts\Container\Container $container)
 * @method static \Arknox\Hashing\HashManager forgetDrivers()
 *
 * @see \Arknox\Hashing\HashManager
 * @see \Arknox\Hashing\AbstractHasher
 */
class Hash extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return 'hash';
    }
}
