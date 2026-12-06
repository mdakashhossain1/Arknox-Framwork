<?php

use Arknox\Support\Facades\DB;
use Arknox\Support\Facades\Route;

Route::get('/health', function () {
    $database = rescue(fn () => DB::connection()->getPdo() ? 'ok' : 'down', 'down', false);

    return response()->json([
        'status' => $database === 'ok' ? 'healthy' : 'degraded',
        'checks' => [
            'database' => $database,
            'cache' => rescue(fn () => cache()->set('health:ping', 1, 5) ? 'ok' : 'down', 'down', false),
        ],
        'timestamp' => now()->toIso8601String(),
    ]);
});
