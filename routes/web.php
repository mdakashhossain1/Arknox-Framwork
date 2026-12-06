<?php

use App\Http\Controllers\HomeController;
use Arknox\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/info', [HomeController::class, 'info'])->name('info');
Route::view('/react', 'app', ['title' => 'Arknox + React Vite App'])->name('react');

Route::get('/health', fn () => response()->json([
    'status' => 'ok',
    'timestamp' => now()->toDateTimeString(),
    'framework' => 'Arknox Framework',
    'version' => app()->version(),
    'php_version' => PHP_VERSION,
    'memory_usage' => memory_get_usage(true),
    'peak_memory' => memory_get_peak_usage(true),
]))->name('health');
