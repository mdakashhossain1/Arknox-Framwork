<?php

namespace Arknox\Support\Facades;

use Laravel\Ui\UiServiceProvider;
use RuntimeException;

/**
 * @method static \Arknox\Contracts\Auth\Guard|\Arknox\Contracts\Auth\StatefulGuard guard(string|null $name = null)
 * @method static \Arknox\Auth\SessionGuard createSessionDriver(string $name, array $config)
 * @method static \Arknox\Auth\TokenGuard createTokenDriver(string $name, array $config)
 * @method static string getDefaultDriver()
 * @method static void shouldUse(string $name)
 * @method static void setDefaultDriver(string $name)
 * @method static \Arknox\Auth\AuthManager viaRequest(string $driver, callable $callback)
 * @method static \Closure userResolver()
 * @method static \Arknox\Auth\AuthManager resolveUsersUsing(\Closure $userResolver)
 * @method static \Arknox\Auth\AuthManager extend(string $driver, \Closure $callback)
 * @method static \Arknox\Auth\AuthManager provider(string $name, \Closure $callback)
 * @method static bool hasResolvedGuards()
 * @method static \Arknox\Auth\AuthManager forgetGuards()
 * @method static \Arknox\Auth\AuthManager setApplication(\Arknox\Contracts\Foundation\Application $app)
 * @method static \Arknox\Contracts\Auth\UserProvider|null createUserProvider(string|null $provider = null)
 * @method static string getDefaultUserProvider()
 * @method static bool check()
 * @method static bool guest()
 * @method static \Arknox\Contracts\Auth\Authenticatable|null user()
 * @method static int|string|null id()
 * @method static bool validate(array $credentials = [])
 * @method static bool hasUser()
 * @method static \Arknox\Contracts\Auth\Guard setUser(\Arknox\Contracts\Auth\Authenticatable $user)
 * @method static bool attempt(array $credentials = [], bool $remember = false)
 * @method static bool once(array $credentials = [])
 * @method static void login(\Arknox\Contracts\Auth\Authenticatable $user, bool $remember = false)
 * @method static \Arknox\Contracts\Auth\Authenticatable|false loginUsingId(mixed $id, bool $remember = false)
 * @method static \Arknox\Contracts\Auth\Authenticatable|false onceUsingId(mixed $id)
 * @method static bool viaRemember()
 * @method static void logout()
 * @method static \Symfony\Component\HttpFoundation\Response|null basic(string $field = 'email', array $extraConditions = [])
 * @method static \Symfony\Component\HttpFoundation\Response|null onceBasic(string $field = 'email', array $extraConditions = [])
 * @method static bool attemptWhen(array $credentials = [], array|callable|null $callbacks = null, bool $remember = false)
 * @method static string hashPasswordForCookie(string $passwordHash)
 * @method static void logoutCurrentDevice()
 * @method static \Arknox\Contracts\Auth\Authenticatable|null logoutOtherDevices(string $password)
 * @method static void attempting(mixed $callback)
 * @method static \Arknox\Contracts\Auth\Authenticatable getLastAttempted()
 * @method static string getName()
 * @method static string getRecallerName()
 * @method static \Arknox\Auth\SessionGuard setRememberDuration(int $minutes)
 * @method static \Arknox\Contracts\Cookie\QueueingFactory getCookieJar()
 * @method static void setCookieJar(\Arknox\Contracts\Cookie\QueueingFactory $cookie)
 * @method static \Arknox\Contracts\Events\Dispatcher getDispatcher()
 * @method static void setDispatcher(\Arknox\Contracts\Events\Dispatcher $events)
 * @method static \Arknox\Contracts\Session\Session getSession()
 * @method static \Arknox\Contracts\Auth\Authenticatable|null getUser()
 * @method static \Symfony\Component\HttpFoundation\Request getRequest()
 * @method static \Arknox\Auth\SessionGuard setRequest(\Symfony\Component\HttpFoundation\Request $request)
 * @method static \Arknox\Support\Timebox getTimebox()
 * @method static \Arknox\Contracts\Auth\Authenticatable authenticate()
 * @method static \Arknox\Auth\SessionGuard forgetUser()
 * @method static \Arknox\Contracts\Auth\UserProvider getProvider()
 * @method static void setProvider(\Arknox\Contracts\Auth\UserProvider $provider)
 * @method static void macro(string $name, object|callable $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool hasMacro(string $name)
 * @method static void flushMacros()
 *
 * @see \Arknox\Auth\AuthManager
 * @see \Arknox\Auth\SessionGuard
 */
class Auth extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return 'auth';
    }

    /**
     * Register the typical authentication routes for an application.
     *
     * @param  array  $options
     * @return void
     *
     * @throws \RuntimeException
     */
    public static function routes(array $options = [])
    {
        if (! static::$app->providerIsLoaded(UiServiceProvider::class)) {
            throw new RuntimeException('In order to use the Auth::routes() method, please install the laravel/ui package.');
        }

        static::$app->make('router')->auth($options);
    }
}
