<?php

return [
    'site_name' => env('APP_NAME', 'Arknox Framework'),
    'title_separator' => ' | ',
    'default_title' => 'Arknox Framework - High-Performance PHP Framework',
    'default_description' => 'Arknox is a high-performance, security-first PHP 8.2 framework featuring IoC DI, ORM, fast routing, Blade templates, native compiler acceleration, and built-in Traditional & AI SEO.',
    'default_keywords' => [
        'Arknox Framework',
        'PHP 8.2 Framework',
        'High Performance PHP',
        'SEO Friendly PHP',
        'AI SEO llms.txt',
        'Arknox ORM',
    ],
    'canonical_base' => env('APP_URL', 'http://localhost'),
    'robots' => 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1',
    'author' => 'Arknox Team',
    'locale' => 'en_US',
    'default_image' => '/public/img/arknox.png',

    'open_graph' => [
        'type' => 'website',
        'site_name' => env('APP_NAME', 'Arknox Framework'),
    ],

    'twitter' => [
        'card' => 'summary_large_image',
        'site' => '@arknoxdev',
        'creator' => '@arknoxdev',
    ],

    'json_ld' => [
        'organization_name' => 'Arknox Framework',
        'organization_url' => env('APP_URL', 'http://localhost'),
        'organization_logo' => '/public/img/arknox.png',
    ],

    'sitemap' => [
        'auto_discover_routes' => true,
        'excluded_prefixes' => ['/api', '/health', '/up', '/sitemap.xml', '/robots.txt', '/llms.txt', '/llms-full.txt'],
        'pages' => [
            ['loc' => '/', 'changefreq' => 'daily', 'priority' => '1.0'],
            ['loc' => '/info', 'changefreq' => 'weekly', 'priority' => '0.8'],
            ['loc' => '/react', 'changefreq' => 'weekly', 'priority' => '0.8'],
        ],
    ],

    'ai_seo' => [
        'enabled' => true,
        'title' => 'Arknox Framework',
        'summary' => 'PHP 8.2+ full-stack web framework with a complete full-stack feature set (Eloquent ORM, Blade, queues, events, mail, notifications, broadcasting, scheduling, validation, authentication), plus built-in traditional and AI SEO, a persistent turbo server, PHP upgrade tooling, and a native compiler that turns strict PHP modules into x86-64 machine code.',
        'details' => [
            'Arknox provides zero-config SEO-friendly URL slugging, canonical link generation, OpenGraph, Twitter Cards, JSON-LD Schema.org structured data, XML Sitemaps, robots.txt, and native AI discovery via /llms.txt and /llms-full.txt.',
            'Built for PHP 8.2+ with the full service container, middleware pipeline, migrations, queue workers, event dispatcher, rate limiting, and session/token authentication.',
        ],
        'allow_ai_crawlers' => [
            'GPTBot',
            'OAI-SearchBot',
            'ChatGPT-User',
            'ClaudeBot',
            'anthropic-ai',
            'PerplexityBot',
            'Google-Extended',
            'Applebot-Extended',
        ],
        'sections' => [
            'Core Endpoints' => [
                ['title' => 'Welcome Home', 'url' => '/', 'description' => 'Arknox Framework starter entry point rendered with Blade templates.'],
                ['title' => 'System Information', 'url' => '/info', 'description' => 'Runtime configuration, PHP 8.2+ compatibility, and framework capabilities.'],
                ['title' => 'React + Vite Starter', 'url' => '/react', 'description' => 'React 19 + Vite frontend integrated seamlessly via @vite directives.'],
            ],
            'Machine-Readable Discovery' => [
                ['title' => 'XML Sitemap', 'url' => '/sitemap.xml', 'description' => 'Canonical list of indexable public URLs.'],
                ['title' => 'Robots Directives', 'url' => '/robots.txt', 'description' => 'Search engine and AI crawler indexing directives.'],
                ['title' => 'Full AI Context (llms-full.txt)', 'url' => '/llms-full.txt', 'description' => 'Expanded technical overview formatted for LLM retrieval and RAG indexing.'],
            ],
        ],
    ],
];
