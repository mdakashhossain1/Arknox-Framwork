<?php

namespace Arknox\Support\Facades;

use Arknox\Contracts\Broadcasting\Factory as BroadcastingFactoryContract;

/**
 * @method static void routes(array|null $attributes = null)
 * @method static void userRoutes(array|null $attributes = null)
 * @method static void channelRoutes(array|null $attributes = null)
 * @method static string|null socket(\Arknox\Http\Request|null $request = null)
 * @method static \Arknox\Broadcasting\AnonymousEvent on(\Arknox\Broadcasting\Channel|array|string $channels)
 * @method static \Arknox\Broadcasting\AnonymousEvent private(string $channel)
 * @method static \Arknox\Broadcasting\AnonymousEvent presence(string $channel)
 * @method static \Arknox\Broadcasting\PendingBroadcast event(mixed $event = null)
 * @method static void queue(mixed $event)
 * @method static mixed connection(string|null $driver = null)
 * @method static mixed driver(string|null $name = null)
 * @method static \Pusher\Pusher pusher(array $config)
 * @method static \Ably\AblyRest ably(array $config)
 * @method static string getDefaultDriver()
 * @method static void setDefaultDriver(string $name)
 * @method static void purge(string|null $name = null)
 * @method static \Arknox\Broadcasting\BroadcastManager extend(string $driver, \Closure $callback)
 * @method static \Arknox\Contracts\Foundation\Application getApplication()
 * @method static \Arknox\Broadcasting\BroadcastManager setApplication(\Arknox\Contracts\Foundation\Application $app)
 * @method static \Arknox\Broadcasting\BroadcastManager forgetDrivers()
 * @method static mixed auth(\Arknox\Http\Request $request)
 * @method static mixed validAuthenticationResponse(\Arknox\Http\Request $request, mixed $result)
 * @method static void broadcast(array $channels, string $event, array $payload = [])
 * @method static array|null resolveAuthenticatedUser(\Arknox\Http\Request $request)
 * @method static void resolveAuthenticatedUserUsing(\Closure $callback)
 * @method static \Arknox\Broadcasting\Broadcasters\Broadcaster channel(\Arknox\Contracts\Broadcasting\HasBroadcastChannel|string $channel, callable|string $callback, array $options = [])
 * @method static \Arknox\Support\Collection getChannels()
 *
 * @see \Arknox\Broadcasting\BroadcastManager
 * @see \Arknox\Broadcasting\Broadcasters\Broadcaster
 */
class Broadcast extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return BroadcastingFactoryContract::class;
    }
}
