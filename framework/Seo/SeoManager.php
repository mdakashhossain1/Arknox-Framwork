<?php

declare(strict_types=1);

namespace Arknox\Seo;

use Closure;

/**
 * Arknox Traditional & AI SEO Manager
 *
 * Manages meta tags, OpenGraph, Twitter Cards, canonical URLs, hreflang alternates,
 * Schema.org JSON-LD payloads, SEO-friendly slugs, XML sitemaps, robots.txt,
 * and AI discovery endpoints (/llms.txt and /llms-full.txt).
 */
class SeoManager
{
    protected array $config = [];
    protected string $title = '';
    protected string $description = '';
    protected array $keywords = [];
    protected string $canonical = '';
    protected string $robots = '';
    protected string $image = '';
    protected string $type = 'website';
    protected string $locale = 'en_US';
    protected string $author = '';
    protected array $customMeta = [];
    protected array $openGraph = [];
    protected array $twitter = [];
    protected array $alternates = [];
    protected array $jsonLd = [];

    /**
     * @param  Closure(): list<string>|null  $routeUris
     * @param  Closure(): string|null  $baseUrl
     */
    public function __construct(
        array $config = [],
        protected ?Closure $routeUris = null,
        protected ?Closure $baseUrl = null,
    ) {
        $this->config = $config;
        $this->title = (string) ($config['default_title'] ?? 'Arknox Framework');
        $this->description = (string) ($config['default_description'] ?? '');
        $this->keywords = (array) ($config['default_keywords'] ?? []);
        $this->robots = (string) ($config['robots'] ?? 'index, follow');
        $this->image = (string) ($config['default_image'] ?? '');
        $this->type = (string) ($config['open_graph']['type'] ?? 'website');
        $this->locale = (string) ($config['locale'] ?? 'en_US');
        $this->author = (string) ($config['author'] ?? 'Arknox Team');
    }

    public function setTitle(string $title, bool $appendSiteName = true): static
    {
        $siteName = (string) ($this->config['site_name'] ?? 'Arknox Framework');
        $sep = (string) ($this->config['title_separator'] ?? ' | ');

        if ($appendSiteName && $siteName !== '' && !str_contains($title, $siteName)) {
            $this->title = $title . $sep . $siteName;
        } else {
            $this->title = $title;
        }

        return $this;
    }

    public function setDescription(string $description): static
    {
        $this->description = trim($description);
        return $this;
    }

    public function setKeywords(array|string $keywords): static
    {
        $this->keywords = is_array($keywords)
            ? array_values(array_filter(array_map('trim', $keywords)))
            : array_values(array_filter(array_map('trim', explode(',', $keywords))));
        return $this;
    }

    public function setCanonical(string $url): static
    {
        $this->canonical = $this->resolveUrl($url);
        return $this;
    }

    public function setRobots(string $robots): static
    {
        $this->robots = $robots;
        return $this;
    }

    public function setImage(string $url): static
    {
        $this->image = $this->resolveUrl($url);
        return $this;
    }

    public function setType(string $type): static
    {
        $this->type = $type;
        return $this;
    }

    public function setLocale(string $locale): static
    {
        $this->locale = $locale;
        return $this;
    }

    public function setAuthor(string $author): static
    {
        $this->author = $author;
        return $this;
    }

    public function addMeta(string $name, string $content): static
    {
        $this->customMeta[$name] = $content;
        return $this;
    }

    public function addOpenGraph(string $property, string $content): static
    {
        $this->openGraph[$property] = $content;
        return $this;
    }

    public function addTwitter(string $name, string $content): static
    {
        $this->twitter[$name] = $content;
        return $this;
    }

    public function addAlternate(string $hreflang, string $url): static
    {
        $this->alternates[$hreflang] = $this->resolveUrl($url);
        return $this;
    }

    public function addJsonLd(array $schema): static
    {
        if (!isset($schema['@context'])) {
            $schema = array_merge(['@context' => 'https://schema.org'], $schema);
        }
        $this->jsonLd[] = $schema;
        return $this;
    }

    public function setSeo(array $data): static
    {
        if (isset($data['title'])) {
            $this->setTitle((string) $data['title'], (bool) ($data['append_site_name'] ?? true));
        }
        if (isset($data['description'])) {
            $this->setDescription((string) $data['description']);
        }
        if (isset($data['keywords'])) {
            $this->setKeywords($data['keywords']);
        }
        if (isset($data['canonical'])) {
            $this->setCanonical((string) $data['canonical']);
        }
        if (isset($data['robots'])) {
            $this->setRobots((string) $data['robots']);
        }
        if (isset($data['image'])) {
            $this->setImage((string) $data['image']);
        }
        if (isset($data['type'])) {
            $this->setType((string) $data['type']);
        }
        if (isset($data['json_ld']) && is_array($data['json_ld'])) {
            $this->addJsonLd($data['json_ld']);
        }

        return $this;
    }

    /**
     * Convert text into an SEO-friendly ASCII lowercase URL slug.
     */
    public function slugify(string $text, string $separator = '-', int $maxLength = 120): string
    {
        if (class_exists(\voku\helper\ASCII::class)) {
            $text = \voku\helper\ASCII::to_ascii($text);
        } elseif (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if ($converted !== false) {
                $text = $converted;
            }
        }

        $text = strtolower(trim($text));
        $text = (string) preg_replace('/[^a-z0-9]+/i', $separator, $text);
        $text = trim($text, $separator);

        if ($maxLength > 0 && strlen($text) > $maxLength) {
            $text = rtrim(substr($text, 0, $maxLength), $separator);
        }

        return $text;
    }

    public function getCanonical(): string
    {
        if ($this->canonical !== '') {
            return $this->canonical;
        }

        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
        return $this->resolveUrl($path);
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function renderMetaTags(): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $canonical = $this->getCanonical();
        $siteName = (string) ($this->config['open_graph']['site_name'] ?? $this->config['site_name'] ?? 'Arknox Framework');
        $imageUrl = $this->image !== '' ? $this->resolveUrl($this->image) : '';

        $lines = [];
        $lines[] = '<title>' . $e($this->title) . '</title>';

        if ($this->description !== '') {
            $lines[] = '<meta name="description" content="' . $e($this->description) . '">';
        }
        if (!empty($this->keywords)) {
            $lines[] = '<meta name="keywords" content="' . $e(implode(', ', $this->keywords)) . '">';
        }
        if ($this->author !== '') {
            $lines[] = '<meta name="author" content="' . $e($this->author) . '">';
        }
        if ($this->robots !== '') {
            $lines[] = '<meta name="robots" content="' . $e($this->robots) . '">';
        }

        $lines[] = '<link rel="canonical" href="' . $e($canonical) . '">';

        if (!empty($this->config['ai_seo']['enabled'])) {
            $lines[] = '<link rel="alternate" type="text/plain" title="LLMs.txt" href="' . $e($this->resolveUrl('/llms.txt')) . '">';
        }

        foreach ($this->alternates as $lang => $href) {
            $lines[] = '<link rel="alternate" hreflang="' . $e((string) $lang) . '" href="' . $e($href) . '">';
        }

        foreach ($this->customMeta as $name => $content) {
            $lines[] = '<meta name="' . $e((string) $name) . '" content="' . $e((string) $content) . '">';
        }

        // OpenGraph tags
        $ogDefaults = [
            'og:title' => $this->title,
            'og:description' => $this->description,
            'og:type' => $this->type,
            'og:url' => $canonical,
            'og:site_name' => $siteName,
            'og:locale' => $this->locale,
        ];
        if ($imageUrl !== '') {
            $ogDefaults['og:image'] = $imageUrl;
        }
        foreach (array_merge($ogDefaults, $this->openGraph) as $prop => $val) {
            if ((string) $val !== '') {
                $lines[] = '<meta property="' . $e((string) $prop) . '" content="' . $e((string) $val) . '">';
            }
        }

        // Twitter Card tags
        $twDefaults = [
            'twitter:card' => (string) ($this->config['twitter']['card'] ?? 'summary_large_image'),
            'twitter:title' => $this->title,
            'twitter:description' => $this->description,
        ];
        if (!empty($this->config['twitter']['site'])) {
            $twDefaults['twitter:site'] = (string) $this->config['twitter']['site'];
        }
        if (!empty($this->config['twitter']['creator'])) {
            $twDefaults['twitter:creator'] = (string) $this->config['twitter']['creator'];
        }
        if ($imageUrl !== '') {
            $twDefaults['twitter:image'] = $imageUrl;
        }
        foreach (array_merge($twDefaults, $this->twitter) as $name => $val) {
            if ((string) $val !== '') {
                $lines[] = '<meta name="' . $e((string) $name) . '" content="' . $e((string) $val) . '">';
            }
        }

        // Schema.org JSON-LD structured data (default WebSite + custom graphs)
        $schemas = $this->jsonLd;
        if (empty($schemas)) {
            $schemas[] = [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => $siteName,
                'url' => $this->getBaseUrl(),
                'description' => $this->description,
            ];
        }
        foreach ($schemas as $schema) {
            $encoded = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
            if ($encoded !== false) {
                $lines[] = '<script type="application/ld+json">' . $encoded . '</script>';
            }
        }

        return implode("\n    ", $lines);
    }

    public function generateRobotsTxt(): string
    {
        $lines = [
            '# Arknox Framework Robots & AI Crawler Policy',
            'User-agent: *',
            'Allow: /',
            'Disallow: /storage/',
            'Disallow: /vendor/',
            'Disallow: /config/',
            'Disallow: /app/',
            '',
        ];

        $aiCrawlers = (array) ($this->config['ai_seo']['allow_ai_crawlers'] ?? [
            'GPTBot',
            'OAI-SearchBot',
            'ChatGPT-User',
            'ClaudeBot',
            'anthropic-ai',
            'PerplexityBot',
            'Google-Extended',
        ]);

        foreach ($aiCrawlers as $bot) {
            $lines[] = "User-agent: {$bot}";
            $lines[] = 'Allow: /';
            $lines[] = 'Allow: /llms.txt';
            $lines[] = 'Allow: /llms-full.txt';
            $lines[] = '';
        }

        $lines[] = 'Sitemap: ' . $this->resolveUrl('/sitemap.xml');
        $lines[] = 'Llms-Txt: ' . $this->resolveUrl('/llms.txt');

        return implode("\n", $lines) . "\n";
    }

    public function generateSitemapXml(?array $customUrls = null): string
    {
        $entries = $customUrls ?? $this->collectSitemapEntries();
        $today = gmdate('Y-m-d');

        $xml = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach ($entries as $entry) {
            $loc = htmlspecialchars($this->resolveUrl((string) $entry['loc']), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $lastmod = htmlspecialchars((string) ($entry['lastmod'] ?? $today), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $changefreq = htmlspecialchars((string) ($entry['changefreq'] ?? 'weekly'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $priority = htmlspecialchars((string) ($entry['priority'] ?? '0.7'), ENT_XML1 | ENT_QUOTES, 'UTF-8');

            $xml[] = '  <url>';
            $xml[] = "    <loc>{$loc}</loc>";
            $xml[] = "    <lastmod>{$lastmod}</lastmod>";
            $xml[] = "    <changefreq>{$changefreq}</changefreq>";
            $xml[] = "    <priority>{$priority}</priority>";
            $xml[] = '  </url>';
        }

        $xml[] = '</urlset>';

        return implode("\n", $xml) . "\n";
    }

    /**
     * Generate llms.txt or llms-full.txt Markdown payload for AI search engines and RAG indexers.
     */
    public function generateLlmsTxt(bool $full = false): string
    {
        $ai = (array) ($this->config['ai_seo'] ?? []);
        $title = (string) ($ai['title'] ?? $this->config['site_name'] ?? 'Arknox Framework');
        $summary = (string) ($ai['summary'] ?? $this->description);
        $details = (array) ($ai['details'] ?? []);
        $sections = (array) ($ai['sections'] ?? []);

        $out = [];
        $out[] = "# {$title}";
        $out[] = '';
        if ($summary !== '') {
            $out[] = "> {$summary}";
            $out[] = '';
        }

        foreach ($details as $paragraph) {
            $out[] = (string) $paragraph;
            $out[] = '';
        }

        foreach ($sections as $sectionTitle => $links) {
            $out[] = "## {$sectionTitle}";
            $out[] = '';
            foreach ((array) $links as $link) {
                $linkTitle = (string) ($link['title'] ?? 'Page');
                $linkUrl = $this->resolveUrl((string) ($link['url'] ?? '/'));
                $linkDesc = (string) ($link['description'] ?? '');
                $line = "- [{$linkTitle}]({$linkUrl})";
                if ($linkDesc !== '') {
                    $line .= ": {$linkDesc}";
                }
                $out[] = $line;
            }
            $out[] = '';
        }

        if ($full) {
            $out[] = '## Framework Architecture & Endpoints';
            $out[] = '';
            $out[] = '- Runtime: PHP 8.2+ with full `Arknox\\*` core class library (`Container`, `Database\\Eloquent`, `Routing`, `Auth`, `Cache`, `Queue`, `Mail`, `Validation`, `View`, `Filesystem`, `Testing`).';
            $out[] = '- Routing: O(1) static dispatch + compiled group-regex dynamic matching + SEO-friendly slug generation via `seo_slug()`.';
            $out[] = '- Native Compiler: `php arknox build:native` compiles strict PHP modules to x86-64 machine code (pure-PHP backend, or rustc/LLVM backend when Rust is installed).';
            $out[] = '- Security: AEAD encryption, JWT verification, ThreatDetector middleware, Sliding-Window Rate Limiter, CSRF token verification.';
            $out[] = '';
            $out[] = '### Public Routes';
            $out[] = '';
            foreach ($this->collectSitemapEntries() as $entry) {
                $out[] = '- ' . $this->resolveUrl((string) $entry['loc']) . " (priority: {$entry['priority']}, update: {$entry['changefreq']})";
            }
            $out[] = '';
        }

        return implode("\n", $out);
    }

    protected function collectSitemapEntries(): array
    {
        $configured = (array) ($this->config['sitemap']['pages'] ?? []);
        $seen = [];
        $entries = [];

        foreach ($configured as $item) {
            $loc = (string) ($item['loc'] ?? '/');
            if (!isset($seen[$loc])) {
                $seen[$loc] = true;
                $entries[] = $item;
            }
        }

        if (!empty($this->config['sitemap']['auto_discover_routes'])) {
            $excluded = (array) ($this->config['sitemap']['excluded_prefixes'] ?? []);
            foreach ($this->routeUris ? ($this->routeUris)() : [] as $uri) {
                if (str_contains($uri, '{') || isset($seen[$uri])) {
                    continue;
                }
                foreach ($excluded as $prefix) {
                    if ($uri === $prefix || str_starts_with($uri, rtrim($prefix, '/') . '/')) {
                        continue 2;
                    }
                }
                $seen[$uri] = true;
                $entries[] = ['loc' => $uri, 'changefreq' => 'weekly', 'priority' => '0.6'];
            }
        }

        return $entries;
    }

    protected function getBaseUrl(): string
    {
        $base = (string) ($this->config['canonical_base'] ?? '');
        if ($base !== '') {
            return rtrim($base, '/');
        }

        return $this->baseUrl ? rtrim(($this->baseUrl)(), '/') : 'http://localhost';
    }

    protected function resolveUrl(string $url): string
    {
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }
        return $this->getBaseUrl() . '/' . ltrim($url, '/');
    }
}
