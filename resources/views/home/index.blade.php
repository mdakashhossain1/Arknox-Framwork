@extends('layouts.main')

@section('head')
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 0;
            background-color: #f4f4f4;
        }
        .home-container {
            background: white;
            padding: 2rem;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            text-align: center;
            max-width: 720px;
            margin: 2rem auto;
        }
        .home-container h1 {
            color: #333;
            margin-bottom: 1rem;
        }
        .home-container p {
            color: #666;
            line-height: 1.6;
        }
        .framework-info {
            background: #e8f4fd;
            padding: 1rem;
            border-radius: 4px;
            margin-top: 1rem;
        }
        .feature-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1rem;
            margin-top: 2rem;
        }
        .feature-card {
            background: #f8f9fa;
            padding: 1.5rem;
            border-radius: 6px;
            border-left: 4px solid #007bff;
        }
        .feature-card h4 {
            margin-top: 0;
            color: #007bff;
        }
    </style>
@endsection

@section('content')
    <div class="home-container">
        <h1>{{ $title ?? 'Welcome to Arknox Framework' }}</h1>
        <p>{{ $message ?? 'Welcome to your fresh Arknox Framework with Blade support!' }}</p>

        <div class="framework-info">
            <h3>🚀 Getting Started with Arknox Framework</h3>
            <p>Your Arknox Framework is now ready for development with the Blade template engine:</p>
            <ul style="text-align: left; display: inline-block;">
                <li>Create controllers in <code>app/Http/Controllers/</code></li>
                <li>Create models in <code>app/Models/</code></li>
                <li>Create Blade views in <code>resources/views/</code> with <code>.blade.php</code> extension</li>
                <li>Define routes in <code>routes/web.php</code></li>
                <li>Use the <code>arknox</code> CLI for rapid development</li>
            </ul>
        </div>

        <div class="feature-grid">
            <div class="feature-card">
                <h4>🎨 Blade Templates</h4>
                <p>Laravel-compatible, compiled, and fast template engine with layouts, directives, and components.</p>
                <small>Example: <code>@{{ strtoupper($title) }}</code></small>
            </div>

            <div class="feature-card">
                <h4>🔒 Security First</h4>
                <p>Built-in CSRF protection, XSS auto-escaping, and secure session handling.</p>
                <small>Use: <code>@@csrf</code></small>
            </div>

            <div class="feature-card">
                <h4>⚡ High Performance</h4>
                <p>Compiled Blade views + AOT kernel compilation for maximum throughput.</p>
                <small>Cache: <code>{{ config('view.cache', true) ? 'Enabled' : 'Disabled' }}</code></small>
            </div>

            <div class="feature-card">
                <h4>🛠️ Developer Tools</h4>
                <p>Powerful CLI, debugging tools, and comprehensive documentation.</p>
                <small>Debug: <code>{{ !empty($debug) ? 'ON' : 'OFF' }}</code></small>
            </div>
        </div>

        @if(!empty($debug))
            <div style="margin-top: 2rem; padding: 1rem; background: #fff3cd; border-radius: 4px;">
                <h4>🐛 Debug Information</h4>
                <p><strong>Framework:</strong> {{ $app_name ?? config('app.name') }} v{{ $app_version ?? app()->version() }}</p>
                <p><strong>Template Engine:</strong> Blade (Compiled PHP)</p>
                <p><strong>PHP Version:</strong> {{ PHP_VERSION }}</p>
                <p><strong>Environment:</strong> {{ env('APP_ENV', 'development') }}</p>
            </div>
        @endif
    </div>
@endsection

@section('scripts')
    <script>
        console.log('🎉 Arknox Framework with Blade is ready!');
    </script>
@endsection
