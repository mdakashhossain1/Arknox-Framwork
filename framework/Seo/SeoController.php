<?php

declare(strict_types=1);

namespace Arknox\Seo;

use Arknox\Http\Response;

class SeoController
{
    public function __construct(protected SeoManager $seo)
    {
    }

    public function robots(): Response
    {
        return $this->text($this->seo->generateRobotsTxt(), 'text/plain');
    }

    public function sitemap(): Response
    {
        return $this->text($this->seo->generateSitemapXml(), 'application/xml');
    }

    public function llms(): Response
    {
        return $this->text($this->seo->generateLlmsTxt(false), 'text/plain', ['X-Robots-Tag' => 'all']);
    }

    public function llmsFull(): Response
    {
        return $this->text($this->seo->generateLlmsTxt(true), 'text/plain', ['X-Robots-Tag' => 'all']);
    }

    protected function text(string $body, string $type, array $headers = []): Response
    {
        return new Response($body, 200, [
            'Content-Type' => "{$type}; charset=UTF-8",
            'Cache-Control' => 'public, max-age=3600',
        ] + $headers);
    }
}
