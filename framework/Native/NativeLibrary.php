<?php

declare(strict_types=1);

namespace Arknox\Native;

use FFI;
use RuntimeException;

final class NativeLibrary
{
    private const C_TYPES = ['int' => 'int64_t', 'bool' => 'bool', 'void' => 'void'];

    private function __construct(private readonly FFI $ffi)
    {
    }

    public static function load(string $dllPath): self
    {
        if (!extension_loaded('ffi')) {
            throw new RuntimeException('The FFI extension is required to call native modules: enable `extension=ffi` in php.ini');
        }
        $manifestPath = $dllPath . '.json';
        $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
        if (!is_array($manifest)) {
            throw new RuntimeException("Missing native manifest {$manifestPath}; rebuild with `php arknox build:native --dll`");
        }

        $declarations = '';
        foreach ($manifest['functions'] as $function) {
            $params = array_map(static fn (string $type, int $i): string => self::C_TYPES[$type] . " a{$i}", $function['params'], array_keys($function['params']));
            $declarations .= self::C_TYPES[$function['return']] . " {$function['name']}(" . ($params === [] ? 'void' : implode(', ', $params)) . ");\n";
        }

        return new self(FFI::cdef($declarations, realpath($dllPath) ?: $dllPath));
    }

    public function __call(string $function, array $arguments): mixed
    {
        return $this->ffi->{$function}(...$arguments);
    }
}
