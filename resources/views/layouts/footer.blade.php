<footer class="bg-dark text-light py-5 mt-5">
    <div class="container">
        <div class="row">
            <div class="col-lg-5 mb-4">
                <div class="d-flex align-items-center mb-3">
                    <img src="{{ asset('img/arknox.png') }}" alt="Arknox Framework" style="height: 40px; filter: brightness(0) invert(1);" class="me-2">
                    <h5 class="fw-bold mb-0">Arknox Framework</h5>
                </div>
                <p class="text-muted">
                    High-performance PHP 8.2+ framework with Pure-PHP AOT compilation,
                    Laravel-compatible Blade templates, React + Vite, and built-in Traditional &amp; AI SEO.
                </p>
            </div>

            <div class="col-lg-3 col-md-6 mb-4">
                <h6 class="fw-bold">Starter Endpoints</h6>
                <ul class="list-unstyled">
                    <li><a href="/" class="text-muted text-decoration-none">Welcome</a></li>
                    <li><a href="/info" class="text-muted text-decoration-none">System Info</a></li>
                    <li><a href="/react" class="text-muted text-decoration-none">React + Vite App</a></li>
                    <li><a href="/health" class="text-muted text-decoration-none">Health Check</a></li>
                </ul>
            </div>

            <div class="col-lg-4 col-md-6 mb-4">
                <h6 class="fw-bold">SEO &amp; AI Discovery</h6>
                <ul class="list-unstyled">
                    <li><a href="/robots.txt" class="text-muted text-decoration-none">/robots.txt</a></li>
                    <li><a href="/sitemap.xml" class="text-muted text-decoration-none">/sitemap.xml</a></li>
                    <li><a href="/llms.txt" class="text-muted text-decoration-none">/llms.txt</a></li>
                    <li><a href="/llms-full.txt" class="text-muted text-decoration-none">/llms-full.txt</a></li>
                </ul>
            </div>
        </div>

        <hr class="my-4">

        <div class="row align-items-center">
            <div class="col-md-6">
                <p class="mb-0 text-muted">
                    &copy; {{ date('Y') }} <strong class="text-light">Arknox Framework</strong>. MIT License.
                </p>
            </div>
            <div class="col-md-6 text-md-end">
                <small class="text-muted">
                    Arknox Framework v{{ $app_version ?? app()->version() }}
                    | PHP {{ PHP_VERSION }}
                    @if(!empty($debug))
                        | <span class="text-warning">Debug Mode: ON</span>
                    @endif
                </small>
            </div>
        </div>
    </div>
</footer>
