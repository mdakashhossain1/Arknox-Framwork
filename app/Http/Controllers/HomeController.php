<?php

namespace App\Http\Controllers;

use Arknox\Contracts\View\View;

class HomeController extends Controller
{
    public function index(): View
    {
        $data = [
            'title' => 'Welcome to Arknox Framework',
            'subtitle' => 'Full-stack PHP 8.2+ framework with a native compiler, turbo server, Blade, React/Vite and built-in AI SEO',
            'version' => app()->version(),
            'php_version' => PHP_VERSION,
            'features' => [
                [
                    'icon' => '⚡',
                    'title' => 'Native Machine-Code Compiler',
                    'description' => 'php arknox build:native compiles strict PHP modules to x86-64 .exe/.dll with Rust-style diagnostics'
                ],
                [
                    'icon' => '🚀',
                    'title' => 'Turbo Persistent Server',
                    'description' => 'serve --turbo boots the application once and keeps it in memory between requests'
                ],
                [
                    'icon' => '🎨',
                    'title' => 'Blade Templates',
                    'description' => 'Full Blade compiler with layouts, components, compiled view cache, and @vite'
                ],
                [
                    'icon' => '⚛️',
                    'title' => 'React 19 + Vite Ready',
                    'description' => 'Seamless Node.js Vite bundling via @vite and @viteReactRefresh Blade directives'
                ],
                [
                    'icon' => '🔍',
                    'title' => 'Traditional & AI SEO Core',
                    'description' => 'Automatic meta/OpenGraph/JSON-LD plus /robots.txt, /sitemap.xml, and /llms.txt'
                ],
                [
                    'icon' => '🏗️',
                    'title' => 'Eloquent ORM & Multi-DB',
                    'description' => 'MySQL, PostgreSQL, SQLite, and SQL Server with migrations and query builder'
                ],
                [
                    'icon' => '🛡️',
                    'title' => 'Security & Encryption',
                    'description' => 'CSRF, rate limiting, session & token auth, Argon2id hashing, encryption and security headers'
                ],
                [
                    'icon' => '🔄',
                    'title' => 'PHP 8.2 → 8.5+ Ready',
                    'description' => 'Built-in upgrade:check and upgrade:fix commands keep user code forward-compatible'
                ],
            ],
            'quick_start' => [
                [
                    'step' => 1,
                    'title' => 'Configure Environment',
                    'command' => 'cp .env.example .env && php arknox key:generate',
                    'description' => 'Create .env and configure your application and database settings'
                ],
                [
                    'step' => 2,
                    'title' => 'Check PHP Forward Compatibility',
                    'command' => 'php arknox upgrade:check',
                    'description' => 'Verify codebase safety across PHP 8.2 through 8.5+'
                ],
                [
                    'step' => 3,
                    'title' => 'Compile to Machine Code',
                    'command' => 'php arknox build:native module.php --dll',
                    'description' => 'Turn hot, CPU-bound functions into a native DLL callable from PHP'
                ],
                [
                    'step' => 4,
                    'title' => 'Launch Turbo Server',
                    'command' => 'php arknox serve --turbo',
                    'description' => 'Start the persistent keep-alive HTTP worker'
                ],
            ],
            'stats' => [
                [
                    'value' => '4–5x',
                    'label' => 'Turbo Throughput',
                    'description' => 'serve --turbo vs php -S on the same app with database sessions'
                ],
                [
                    'value' => '10–34x',
                    'label' => 'Native Compiler',
                    'description' => 'CPU-bound functions compiled to machine code vs plain PHP'
                ],
                [
                    'value' => '2.7 MB',
                    'label' => 'Native Binary RAM',
                    'description' => 'Peak memory of a compiled .exe vs 21–27 MB for the same PHP script'
                ],
                [
                    'value' => '8.2–8.5+',
                    'label' => 'PHP Support',
                    'description' => 'Forward-compatible core & automated upgrade analyzer'
                ],
            ],
            'next_steps' => [
                [
                    'title' => 'System Information',
                    'description' => 'Inspect active PHP extensions and runtime status',
                    'link' => '/info',
                    'icon' => 'ℹ️'
                ],
                [
                    'title' => 'React + Vite Starter',
                    'description' => 'Preview live Vite-bundled React 19 frontend',
                    'link' => '/react',
                    'icon' => '⚛️'
                ],
                [
                    'title' => 'AI & Search SEO',
                    'description' => 'Inspect core /llms.txt AI discovery manifest',
                    'link' => '/llms.txt',
                    'icon' => '🔍'
                ],
                [
                    'title' => 'Health Endpoint',
                    'description' => 'JSON runtime memory and framework status',
                    'link' => '/health',
                    'icon' => '💚'
                ],
            ],
        ];

        return view('welcome.index', $data);
    }

    public function info(): View
    {
        $data = [
            'title' => 'System Information',
            'system_info' => [
                'Framework Name' => 'Arknox Framework',
                'Framework Version' => app()->version(),
                'Template Engine' => 'Blade (Compiled PHP)',
                'PHP Version' => PHP_VERSION,
                'Operating System' => PHP_OS,
                'Server Software' => $_SERVER['SERVER_SOFTWARE'] ?? 'PHP CLI',
                'Memory Limit' => ini_get('memory_limit'),
                'Max Execution Time' => ini_get('max_execution_time') . 's',
                'Upload Max Filesize' => ini_get('upload_max_filesize'),
                'Post Max Size' => ini_get('post_max_size'),
            ],
            'extensions' => [
                'PDO' => extension_loaded('pdo') ? '✅ Enabled' : '❌ Disabled',
                'PDO MySQL' => extension_loaded('pdo_mysql') ? '✅ Enabled' : '❌ Disabled',
                'PDO PostgreSQL' => extension_loaded('pdo_pgsql') ? '✅ Enabled' : '❌ Disabled',
                'PDO SQLite' => extension_loaded('pdo_sqlite') ? '✅ Enabled' : '❌ Disabled',
                'OpenSSL' => extension_loaded('openssl') ? '✅ Enabled' : '❌ Disabled',
                'Mbstring' => extension_loaded('mbstring') ? '✅ Enabled' : '❌ Disabled',
                'JSON' => extension_loaded('json') ? '✅ Enabled' : '❌ Disabled',
                'cURL' => extension_loaded('curl') ? '✅ Enabled' : '❌ Disabled',
                'GD' => extension_loaded('gd') ? '✅ Enabled' : '❌ Disabled',
                'Zip' => extension_loaded('zip') ? '✅ Enabled' : '❌ Disabled',
                'OPcache' => extension_loaded('opcache') ? '✅ Enabled' : '❌ Disabled',
                'Redis' => extension_loaded('redis') ? '✅ Enabled' : '❌ Disabled',
            ],
        ];

        return view('welcome.info', $data);
    }
}
