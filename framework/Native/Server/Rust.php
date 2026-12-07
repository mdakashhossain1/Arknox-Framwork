<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

final class Rust
{
    public static function string(string $value): string
    {
        $out = '"';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $byte = $value[$i];
            $code = ord($byte);
            $out .= match (true) {
                $byte === '"' => '\\"',
                $byte === '\\' => '\\\\',
                $byte === "\n" => '\\n',
                $byte === "\r" => '\\r',
                $byte === "\t" => '\\t',
                $code < 0x20 || $code === 0x7f => sprintf('\\x%02x', $code),
                default => $byte,
            };
        }

        return $out . '"';
    }

    public static function bytes(string $value): string
    {
        return 'b' . self::string($value);
    }

    public static function int(int $value): string
    {
        return $value === PHP_INT_MIN ? 'i64::MIN' : (string) $value;
    }

    public static function ident(string $name): string
    {
        return 'v_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name);
    }
}
