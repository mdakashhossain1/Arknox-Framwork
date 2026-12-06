<?php

declare(strict_types=1);

namespace Arknox\Http\Middleware;

use Arknox\Contracts\Config\Repository;
use Arknox\Http\Request;
use Closure;
use Symfony\Component\HttpFoundation\Response;

class SetSecurityHeaders
{
    public function __construct(protected Repository $config)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = (array) $this->config->get('security.headers', []);

        if (! ($headers['enabled'] ?? true)) {
            return $response;
        }

        unset($headers['enabled']);
        foreach ($headers as $name => $value) {
            if ($value !== null && $value !== '' && ! $response->headers->has($name)) {
                $response->headers->set($name, (string) $value);
            }
        }

        $hsts = (array) $this->config->get('security.hsts', []);
        if (($hsts['enabled'] ?? false) && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age='.(int) ($hsts['max_age'] ?? 31536000)
                .(($hsts['include_subdomains'] ?? false) ? '; includeSubDomains' : '')
                .(($hsts['preload'] ?? false) ? '; preload' : ''));
        }

        return $response;
    }
}
