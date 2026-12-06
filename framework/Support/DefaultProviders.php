<?php

namespace Arknox\Support;

use Arknox\Foundation\Providers\ArknoxServiceProvider;

class DefaultProviders
{
    /**
     * The current providers.
     *
     * @var array
     */
    protected $providers;

    /**
     * Create a new default provider collection.
     */
    public function __construct(?array $providers = null)
    {
        $this->providers = $providers ?: [
            \Arknox\Auth\AuthServiceProvider::class,
            \Arknox\Broadcasting\BroadcastServiceProvider::class,
            \Arknox\Bus\BusServiceProvider::class,
            \Arknox\Cache\CacheServiceProvider::class,
            \Arknox\Foundation\Providers\ConsoleSupportServiceProvider::class,
            \Arknox\Concurrency\ConcurrencyServiceProvider::class,
            \Arknox\Cookie\CookieServiceProvider::class,
            \Arknox\Database\DatabaseServiceProvider::class,
            \Arknox\Encryption\EncryptionServiceProvider::class,
            \Arknox\Filesystem\FilesystemServiceProvider::class,
            \Arknox\Foundation\Providers\FoundationServiceProvider::class,
            \Arknox\Hashing\HashServiceProvider::class,
            \Arknox\Mail\MailServiceProvider::class,
            \Arknox\Notifications\NotificationServiceProvider::class,
            \Arknox\Pagination\PaginationServiceProvider::class,
            \Arknox\Auth\Passwords\PasswordResetServiceProvider::class,
            \Arknox\Pipeline\PipelineServiceProvider::class,
            \Arknox\Queue\QueueServiceProvider::class,
            \Arknox\Redis\RedisServiceProvider::class,
            \Arknox\Session\SessionServiceProvider::class,
            \Arknox\Translation\TranslationServiceProvider::class,
            \Arknox\Validation\ValidationServiceProvider::class,
            \Arknox\View\ViewServiceProvider::class,
            ArknoxServiceProvider::class,
        ];
    }

    /**
     * Merge the given providers into the provider collection.
     *
     * @param  array  $providers
     * @return static
     */
    public function merge(array $providers)
    {
        $this->providers = array_merge($this->providers, $providers);

        return new static($this->providers);
    }

    /**
     * Replace the given providers with other providers.
     *
     * @param  array  $replacements
     * @return static
     */
    public function replace(array $replacements)
    {
        $current = new Collection($this->providers);

        foreach ($replacements as $from => $to) {
            $key = $current->search($from);

            $current = is_int($key) ? $current->replace([$key => $to]) : $current;
        }

        return new static($current->values()->toArray());
    }

    /**
     * Disable the given providers.
     *
     * @param  array  $providers
     * @return static
     */
    public function except(array $providers)
    {
        return new static((new Collection($this->providers))
            ->reject(fn ($p) => in_array($p, $providers))
            ->values()
            ->toArray());
    }

    /**
     * Convert the provider collection to an array.
     *
     * @return array
     */
    public function toArray()
    {
        return $this->providers;
    }
}
