@extends('layouts.main')

@section('head')
    <style>
        .hero-section {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 80px 0;
            text-align: center;
        }
        .hero-logo {
            max-width: 180px;
            margin-bottom: 30px;
            filter: brightness(0) invert(1);
        }
        .hero-title {
            font-size: 3.2rem;
            font-weight: 700;
            margin-bottom: 20px;
        }
        .hero-subtitle {
            font-size: 1.35rem;
            margin-bottom: 30px;
            opacity: 0.9;
        }
        .version-badge {
            background: rgba(255,255,255,0.2);
            padding: 8px 16px;
            border-radius: 20px;
            display: inline-block;
            margin-bottom: 40px;
        }
        .feature-card {
            background: white;
            border-radius: 10px;
            padding: 30px;
            margin-bottom: 30px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.08);
            transition: transform 0.3s ease;
        }
        .feature-card:hover {
            transform: translateY(-5px);
        }
        .feature-icon {
            font-size: 2.75rem;
            margin-bottom: 18px;
        }
        .stats-section {
            background: #f8f9fa;
            padding: 60px 0;
        }
        .stat-card {
            text-align: center;
            padding: 30px;
        }
        .stat-value {
            font-size: 2.8rem;
            font-weight: 700;
            color: #667eea;
            margin-bottom: 10px;
        }
        .stat-label {
            font-size: 1.15rem;
            font-weight: 600;
            margin-bottom: 5px;
        }
        .quick-start {
            background: white;
            padding: 60px 0;
        }
        .step-card {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 25px;
            margin-bottom: 20px;
            border-left: 4px solid #667eea;
        }
        .step-number {
            background: #667eea;
            color: white;
            width: 30px;
            height: 30px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            margin-right: 15px;
            flex-shrink: 0;
        }
        .next-steps {
            background: #667eea;
            color: white;
            padding: 60px 0;
        }
        .next-step-card {
            background: rgba(255,255,255,0.1);
            border-radius: 10px;
            padding: 25px;
            margin-bottom: 20px;
            transition: background 0.3s ease;
        }
        .next-step-card:hover {
            background: rgba(255,255,255,0.2);
        }
        .next-step-card a {
            color: white;
            text-decoration: none;
        }
    </style>
@endsection

@section('content')
<section class="hero-section">
    <div class="container">
        <img src="{{ asset('img/arknox.png') }}" alt="Arknox Framework" class="hero-logo">
        <h1 class="hero-title">{{ $title }}</h1>
        <p class="hero-subtitle">{{ $subtitle }}</p>
        <div class="version-badge">
            Version {{ $version }} • PHP {{ $php_version }} • Blade Engine
        </div>
        <div class="mt-3">
            <a href="/info" class="btn btn-outline-light btn-lg me-3">System Info</a>
            <a href="/react" class="btn btn-light btn-lg">React + Vite Demo</a>
        </div>
    </div>
</section>

<section class="py-5">
    <div class="container">
        <div class="text-center mb-5">
            <h2 class="display-5 fw-bold">Core Architecture</h2>
            <p class="lead text-muted">Laravel-compatible ergonomics with compiled runtime performance</p>
        </div>

        <div class="row">
            @foreach($features as $feature)
            <div class="col-lg-3 col-md-6 mb-4">
                <div class="feature-card text-center h-100">
                    <div class="feature-icon">{{ $feature['icon'] }}</div>
                    <h5 class="fw-bold">{{ $feature['title'] }}</h5>
                    <p class="text-muted">{{ $feature['description'] }}</p>
                </div>
            </div>
            @endforeach
        </div>
    </div>
</section>

<section class="stats-section">
    <div class="container">
        <div class="text-center mb-5">
            <h2 class="display-5 fw-bold">Verified Performance</h2>
            <p class="lead text-muted">Low memory footprint and high request throughput</p>
        </div>

        <div class="row">
            @foreach($stats as $stat)
            <div class="col-lg-3 col-md-6">
                <div class="stat-card">
                    <div class="stat-value">{{ $stat['value'] }}</div>
                    <div class="stat-label">{{ $stat['label'] }}</div>
                    <p class="text-muted small">{{ $stat['description'] }}</p>
                </div>
            </div>
            @endforeach
        </div>
    </div>
</section>

<section class="quick-start">
    <div class="container">
        <div class="text-center mb-5">
            <h2 class="display-5 fw-bold">Quick Start</h2>
            <p class="lead text-muted">Get started in four CLI commands</p>
        </div>

        <div class="row justify-content-center">
            <div class="col-lg-8">
                @foreach($quick_start as $step)
                <div class="step-card">
                    <div class="d-flex align-items-center">
                        <span class="step-number">{{ $step['step'] }}</span>
                        <div>
                            <h5 class="mb-2">{{ $step['title'] }}</h5>
                            <code class="bg-dark text-light p-2 rounded d-block mb-2">{{ $step['command'] }}</code>
                            <p class="text-muted mb-0">{{ $step['description'] }}</p>
                        </div>
                    </div>
                </div>
                @endforeach
            </div>
        </div>
    </div>
</section>

<section class="next-steps">
    <div class="container">
        <div class="text-center mb-5">
            <h2 class="display-5 fw-bold">Explore Endpoints</h2>
            <p class="lead">Built-in starter routes ready out of the box</p>
        </div>

        <div class="row">
            @foreach($next_steps as $step)
            <div class="col-lg-3 col-md-6 mb-4">
                <div class="next-step-card text-center h-100">
                    <a href="{{ $step['link'] }}">
                        <div class="mb-3" style="font-size: 2.75rem;">{{ $step['icon'] }}</div>
                        <h5 class="fw-bold">{{ $step['title'] }}</h5>
                        <p class="mb-0">{{ $step['description'] }}</p>
                    </a>
                </div>
            </div>
            @endforeach
        </div>
    </div>
</section>
@endsection
