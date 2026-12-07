# Native compiler

`php arknox build:native` compiles a strict, typed PHP module to x86-64 machine code: a Windows `.exe`, or a `.dll` whose functions PHP calls through FFI. Use it for hot, CPU-bound integer code (scoring, pricing rules, simulations, parsers over integers). It does not speed up database or network work.

## Command

```bash
php arknox build:native module.php                 # .exe; the module needs function main(): int
php arknox build:native module.php --dll           # .dll exporting every function
php arknox build:native module.php --backend=x64   # pure-PHP emitter, no external tools
php arknox build:native module.php --backend=rust  # Rust + LLVM -O3, needs rustc on PATH
php arknox build:native module.php --out=build/lib.dll
```

`--backend=auto` (default) uses Rust when `rustc` is installed, otherwise the x64 emitter.

## The accepted language

A module contains only `declare(strict_types=1);` and function declarations.

Allowed:
- Types `int` and `bool` for parameters and return values (`void` for functions without a result).
- Local variables, `if`/`else`, `while`, `do`/`while`, `for`, `break`, `continue`, `return`, recursion and calls between module functions.
- Arithmetic `+ - * / % ` (integer division), comparisons, `&& || !`, bitwise `& | ^ ~ << >>`, `++`/`--`, compound assignment, the ternary operator, `(int)` and `(bool)` casts.
- `echo` of integers and string literals (for `.exe` programs).

Not allowed (compile error E0658 or a type error): strings as values, arrays, floats, objects and classes, closures, references, default or variadic parameters, globals, includes, and calls to PHP's standard library.

Integer overflow and division by zero stop the program with a panic, like Rust.

## Calling a DLL from PHP

```php
use Arknox\Native\NativeLibrary;

$lib = NativeLibrary::load(base_path('native/pricing.dll'));
$total = $lib->priceWithRules(12000, 3, 1);
```

Requires the `ffi` extension with `ffi.enable=1` (or `preload`) in php.ini. Load the library once (for example in a singleton) and reuse it.

## Errors

Diagnostics follow rustc's format and codes, for example:

```text
error[E0308]: mismatched types
 --> pricing.php:7:12
  |
7 |     return true;
  |            ^^^^ expected `int`, found `bool`
```

Common codes: E0308 type mismatch, E0381 use of an uninitialised variable, E0425 unknown name, E0061 wrong argument count, E0601 missing `main`, E0658 unsupported feature.

## Measured speed

Against the same function in PHP 8.2: `fib(32)` 34x (Rust backend) and 16x (x64 backend); loop-heavy code 10x to 23x. Against PHP with JIT, simple loops gain little (1.0x to 1.3x) while recursion still gains 5x to 10x. A compiled `.exe` uses 2.4 to 2.7 MB of RAM.

## Platform

Output is Windows x64 only (PE format). On Linux and macOS, keep the PHP implementation as the fallback and load the DLL only when `PHP_OS_FAMILY === 'Windows'`.
