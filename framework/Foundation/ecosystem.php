<?php

// Packages written for the Laravel ecosystem reference Illuminate\* classes; resolve them to Arknox\*.
spl_autoload_register(static function (string $class): void {
    if (! str_starts_with($class, 'Illuminate\\')) {
        return;
    }

    $target = 'Arknox\\'.substr($class, 11);

    if (class_exists($target) || interface_exists($target) || trait_exists($target) || enum_exists($target)) {
        class_alias($target, $class);
    }
});
