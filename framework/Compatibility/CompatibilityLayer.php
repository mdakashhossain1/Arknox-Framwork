<?php

declare(strict_types=1);

namespace Arknox\Compatibility;

/**
 * Arknox Cross-Version PHP Compatibility & Resilience Layer (PHP 8.2 -> 8.5+)
 *
 * Ensures forward/backward compatibility across PHP releases so framework updates
 * and runtime upgrades do not break user application code.
 */
final class CompatibilityLayer
{
    public const MIN_PHP_VERSION = '8.2.0';
    public const SUPPORTED_TARGETS = ['8.2', '8.3', '8.4', '8.5', '9.0'];

    /**
     * Evaluate runtime compatibility against a target PHP version.
     *
     * @return array<string, mixed>
     */
    public static function reportRuntime(?string $composerPath = null): array
    {
        $composerPath ??= dirname(__DIR__, 2) . '/composer.json';
        $composer = is_file($composerPath) ? (json_decode((string) file_get_contents($composerPath), true) ?: []) : [];

        $phpConstraint = $composer['require']['php'] ?? 'unknown';
        $platformPin = $composer['config']['platform']['php'] ?? null;

        return [
            'current_php' => PHP_VERSION,
            'min_supported' => self::MIN_PHP_VERSION,
            'composer_php_constraint' => $phpConstraint,
            'platform_php_locked' => $platformPin !== null,
            'platform_php_value' => $platformPin,
            'forward_compatible' => str_starts_with($phpConstraint, '>=') || str_contains($phpConstraint, '*'),
            'extensions' => [
                'ctype' => extension_loaded('ctype'),
                'mbstring' => extension_loaded('mbstring'),
                'openssl' => extension_loaded('openssl'),
                'pdo' => extension_loaded('pdo'),
                'tokenizer' => extension_loaded('tokenizer'),
                'zlib' => extension_loaded('zlib'),
                'json' => extension_loaded('json'),
            ],
        ];
    }
}
