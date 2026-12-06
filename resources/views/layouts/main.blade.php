<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    {!! seo_meta(isset($title) ? ['title' => $title] : null) !!}

    <!-- Favicon -->
    <link rel="icon" type="image/png" href="{{ asset('img/arknox.png') }}">

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Font Awesome -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">

    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">

    <!-- Custom CSS -->
    <style>
        body {
            font-family: 'Inter', sans-serif;
            line-height: 1.6;
        }
        .navbar-brand img {
            height: 40px;
        }
        .alert {
            border-radius: 10px;
            border: none;
            margin-bottom: 20px;
        }
        .alert-success {
            background: #d4edda;
            color: #155724;
        }
        .alert-error {
            background: #f8d7da;
            color: #721c24;
        }
        .alert-warning {
            background: #fff3cd;
            color: #856404;
        }
    </style>

    <!-- Add your CSS files here -->

    <!-- Additional head content -->
    @isset($head_content)
        {!! $head_content !!}
    @endisset

    <!-- Section for additional head content -->
    @yield('head')
</head>
<body>
    <!-- Header -->
    @include('layouts.header')

    <!-- Main Content -->
    <main>
        <!-- Flash messages -->
        @if($msg = session('success'))
            <div class="alert alert-success">
                {{ $msg }}
            </div>
        @endif

        @if($msg = session('error'))
            <div class="alert alert-error">
                {{ $msg }}
            </div>
        @endif

        @if($msg = session('warning'))
            <div class="alert alert-warning">
                {{ $msg }}
            </div>
        @endif

        <!-- Page content -->
        @hasSection('content')
            @yield('content')
        @else
            {!! is_string($content ?? null) ? $content : '' !!}
        @endif
    </main>

    <!-- Footer -->
    @include('layouts.footer')

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Add your JavaScript files here -->

    <!-- Additional scripts -->
    @isset($scripts)
        {!! $scripts !!}
    @endisset

    <!-- Section for additional scripts -->
    @yield('scripts')
</body>
</html>
