<?php

declare(strict_types=1);

namespace Arknox\Compatibility;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Arknox Tokenizer-Powered Compatibility Scanner & Auto-Upgrader
 *
 * Inspects PHP application files for PHP 8.2 -> 8.5+ deprecations and legacy
 * framework patterns, and safely auto-fixes compatible constructs in-place
 * with automatic backups and `php -l` verification.
 */
class CodeUpgrader
{
    protected string $basePath;
    protected string $targetVersion;

    public function __construct(?string $basePath = null, string $targetVersion = '8.4')
    {
        $this->basePath = rtrim($basePath ?? dirname(__DIR__, 2), '/\\');
        $this->targetVersion = $targetVersion;
    }

    public function getTargetVersion(): string
    {
        return $this->targetVersion;
    }

    /**
     * Scan target directories/files and return findings without modifying anything.
     *
     * @return array{files_scanned:int, issues:array<int, array<string, mixed>>, fixable_count:int, manual_count:int, composer_issues:array<int, array<string, mixed>>}
     */
    public function scan(array $paths = ['app', 'config', 'routes', 'database', 'bootstrap']): array
    {
        $files = $this->collectPhpFiles($paths);
        $issues = [];

        foreach ($files as $file) {
            $content = (string) file_get_contents($file);
            $rel = $this->relativePath($file);
            foreach ($this->analyzeContent($content, $rel) as $issue) {
                $issues[] = $issue;
            }
        }

        $composerIssues = $this->checkComposerCompatibility();
        $fixableCount = count(array_filter($issues, static fn (array $i): bool => (bool) $i['auto_fixable']));
        $manualCount = count($issues) - $fixableCount;

        return [
            'files_scanned' => count($files),
            'issues' => $issues,
            'fixable_count' => $fixableCount + count(array_filter($composerIssues, static fn (array $i): bool => (bool) $i['auto_fixable'])),
            'manual_count' => $manualCount,
            'composer_issues' => $composerIssues,
        ];
    }

    /**
     * Apply all safe auto-fixes across target files and verify `php -l`.
     *
     * @return array{files_modified:int, fixes_applied:int, rolled_back:int, backup_dir:?string, details:array<int, array<string, mixed>>, remaining_manual:array<int, array<string, mixed>>}
     */
    public function fix(array $paths = ['app', 'config', 'routes', 'database', 'bootstrap'], bool $backup = true): array
    {
        $files = $this->collectPhpFiles($paths);
        $backupDir = null;

        if ($backup) {
            $backupDir = $this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework'
                . DIRECTORY_SEPARATOR . 'upgrade-backups' . DIRECTORY_SEPARATOR . date('Ymd_His');
            if (!is_dir($backupDir)) {
                mkdir($backupDir, 0755, true);
            }
        }

        $filesModified = 0;
        $fixesApplied = 0;
        $rolledBack = 0;
        $details = [];
        $remainingManual = [];

        foreach ($files as $file) {
            $original = (string) file_get_contents($file);
            $rel = $this->relativePath($file);
            $result = $this->transformContent($original, $rel);

            foreach ($result['manual'] as $manual) {
                $remainingManual[] = $manual;
            }

            if ($result['changes'] === 0 || $result['content'] === $original) {
                continue;
            }

            if ($backupDir !== null) {
                $backupTarget = $backupDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                $bDir = dirname($backupTarget);
                if (!is_dir($bDir)) {
                    mkdir($bDir, 0755, true);
                }
                file_put_contents($backupTarget, $original);
            }

            file_put_contents($file, $result['content']);

            // Verify syntax immediately using php -l; rollback automatically if anything broke
            if (!$this->lintFile($file)) {
                file_put_contents($file, $original);
                $rolledBack++;
                $details[] = [
                    'file' => $rel,
                    'status' => 'rolled_back',
                    'changes' => 0,
                    'rules' => $result['rules'],
                ];
                continue;
            }

            $filesModified++;
            $fixesApplied += $result['changes'];
            $details[] = [
                'file' => $rel,
                'status' => 'fixed',
                'changes' => $result['changes'],
                'rules' => $result['rules'],
            ];
        }

        // Also auto-fix composer.json if PHP constraint or platform lock restricts future upgrades
        $composerFixed = $this->fixComposerCompatibility($backupDir);
        if ($composerFixed > 0) {
            $filesModified++;
            $fixesApplied += $composerFixed;
            $details[] = [
                'file' => 'composer.json',
                'status' => 'fixed',
                'changes' => $composerFixed,
                'rules' => ['composer.forward_compatible_php'],
            ];
        }

        return [
            'files_modified' => $filesModified,
            'fixes_applied' => $fixesApplied,
            'rolled_back' => $rolledBack,
            'backup_dir' => $filesModified > 0 ? $backupDir : null,
            'details' => $details,
            'remaining_manual' => $remainingManual,
        ];
    }

    /**
     * Analyze a single PHP source string and return structured findings.
     *
     * @return array<int, array<string, mixed>>
     */
    public function analyzeContent(string $source, string $fileLabel = 'memory.php'): array
    {
        $res = $this->transformContent($source, $fileLabel, true);
        return $res['findings'];
    }

    /**
     * Core token-accurate analyzer + transformer.
     *
     * @return array{content:string, changes:int, rules:array<int, string>, findings:array<int, array<string, mixed>>, manual:array<int, array<string, mixed>>}
     */
    public function transformContent(string $source, string $fileLabel = 'memory.php', bool $analyzeOnly = false): array
    {
        $tokens = @token_get_all($source);
        if (!is_array($tokens) || empty($tokens)) {
            return ['content' => $source, 'changes' => 0, 'rules' => [], 'findings' => [], 'manual' => []];
        }

        $changes = 0;
        $rules = [];
        $findings = [];
        $manual = [];

        $record = static function (
            string $rule,
            string $phpSince,
            int $line,
            string $message,
            string $before,
            string $after,
            bool $autoFixable
        ) use (&$findings, &$manual, &$rules, &$changes, $fileLabel): void {
            $entry = [
                'file' => $fileLabel,
                'line' => $line,
                'rule' => $rule,
                'php_version' => $phpSince,
                'severity' => $autoFixable ? 'auto-fixable' : 'manual',
                'message' => $message,
                'before' => trim($before),
                'after' => trim($after),
                'auto_fixable' => $autoFixable,
            ];
            $findings[] = $entry;
            if ($autoFixable) {
                $changes++;
                if (!in_array($rule, $rules, true)) {
                    $rules[] = $rule;
                }
            } else {
                $manual[] = $entry;
            }
        };

        // Pass 1: Token-level transformations (implicit nullable params, ${var} interpolation, get_class(), utf8_encode/decode, short open tag, Illuminate imports)
        $outTokens = [];
        $n = count($tokens);
        $currentLine = 1;

        for ($i = 0; $i < $n; $i++) {
            $tok = $tokens[$i];
            $tokText = is_array($tok) ? $tok[1] : $tok;
            $tokId = is_array($tok) ? $tok[0] : null;
            $tokLine = is_array($tok) ? $tok[2] : $currentLine;

            // Track current line accurately
            if ($tokText !== '') {
                $currentLine = $tokLine + substr_count($tokText, "\n");
            }

            // Rule: PHP 8.2+ deprecated ${var} string interpolation -> {$var}
            if ($tokId === T_DOLLAR_OPEN_CURLY_BRACES) {
                $next = $tokens[$i + 1] ?? null;
                $close = $tokens[$i + 2] ?? null;
                if (
                    is_array($next)
                    && $next[0] === T_STRING_VARNAME
                    && $close === '}'
                ) {
                    $before = '${' . $next[1] . '}';
                    $after = '{$' . $next[1] . '}';
                    $record(
                        'php82.dynamic_string_interpolation',
                        '8.2+',
                        $tokLine,
                        'Deprecated ${var} string interpolation should use {$var}.',
                        $before,
                        $after,
                        true
                    );
                    if (!$analyzeOnly) {
                        $outTokens[] = '{$' . $next[1] . '}';
                        $i += 2;
                        continue;
                    }
                }
            }

            // Rule: Short open tag <? -> <?php
            if ($tokId === T_OPEN_TAG && trim($tokText) === '<?') {
                $record(
                    'php8x.short_open_tag',
                    '8.2+',
                    $tokLine,
                    'Replace short open tag `<?` with full `<?php` for cross-environment portability.',
                    '<?',
                    '<?php',
                    true
                );
                if (!$analyzeOnly) {
                    $outTokens[] = str_replace('<?', '<?php', $tokText);
                    continue;
                }
            }

            // Rule: Deprecated get_class() / get_parent_class() without arguments (PHP 8.3+)
            if ($tokId === T_STRING && in_array(strtolower($tokText), ['get_class', 'get_parent_class'], true)) {
                $prevSig = $this->prevSignificantToken($tokens, $i);
                $prevText = is_array($prevSig) ? $prevSig[1] : $prevSig;
                $prevId = is_array($prevSig) ? $prevSig[0] : null;

                if ($prevId !== T_OBJECT_OPERATOR && $prevId !== T_NULLSAFE_OBJECT_OPERATOR && $prevId !== T_DOUBLE_COLON && $prevId !== T_FUNCTION) {
                    $openIdx = $this->nextSignificantIndex($tokens, $i);
                    if ($openIdx !== null && $tokens[$openIdx] === '(') {
                        $closeIdx = $this->nextSignificantIndex($tokens, $openIdx);
                        if ($closeIdx !== null && $tokens[$closeIdx] === ')') {
                            $fnLower = strtolower($tokText);
                            $replacement = $fnLower === 'get_class' ? 'static::class' : 'get_parent_class(static::class)';
                            $record(
                                'php83.get_class_no_args',
                                '8.3+',
                                $tokLine,
                                "Calling {$fnLower}() without arguments is deprecated in PHP 8.3+.",
                                "{$fnLower}()",
                                $replacement,
                                true
                            );
                            if (!$analyzeOnly) {
                                $outTokens[] = $replacement;
                                $i = $closeIdx;
                                continue;
                            }
                        }
                    }
                }
            }

            // Rule: Deprecated utf8_encode($x) / utf8_decode($x) (PHP 8.2+, removed 9.0)
            if ($tokId === T_STRING && in_array(strtolower($tokText), ['utf8_encode', 'utf8_decode'], true)) {
                $prevSig = $this->prevSignificantToken($tokens, $i);
                $prevId = is_array($prevSig) ? $prevSig[0] : null;
                if ($prevId !== T_OBJECT_OPERATOR && $prevId !== T_NULLSAFE_OBJECT_OPERATOR && $prevId !== T_DOUBLE_COLON && $prevId !== T_FUNCTION) {
                    $openIdx = $this->nextSignificantIndex($tokens, $i);
                    if ($openIdx !== null && $tokens[$openIdx] === '(') {
                        $closeIdx = $this->findMatchingParen($tokens, $openIdx);
                        if ($closeIdx !== null) {
                            $inner = $this->sliceTokensText($tokens, $openIdx + 1, $closeIdx - 1);
                            if (!str_contains($inner, ',')) {
                                $fnLower = strtolower($tokText);
                                $after = $fnLower === 'utf8_encode'
                                    ? "mb_convert_encoding({$inner}, 'UTF-8', 'ISO-8859-1')"
                                    : "mb_convert_encoding({$inner}, 'ISO-8859-1', 'UTF-8')";
                                $record(
                                    'php82.utf8_encode_decode',
                                    '8.2+',
                                    $tokLine,
                                    "{$fnLower}() is deprecated in PHP 8.2+ and removed in PHP 9.0.",
                                    "{$fnLower}({$inner})",
                                    $after,
                                    true
                                );
                                if (!$analyzeOnly) {
                                    $outTokens[] = $after;
                                    $i = $closeIdx;
                                    continue;
                                }
                            }
                        }
                    }
                }
            }

            // Rule: Manual warning for removed/deprecated functions (strftime, gmstrftime, each, create_function, mysql_connect)
            if ($tokId === T_STRING && in_array(strtolower($tokText), ['strftime', 'gmstrftime', 'each', 'create_function', 'mysql_connect'], true)) {
                $prevSig = $this->prevSignificantToken($tokens, $i);
                $prevId = is_array($prevSig) ? $prevSig[0] : null;
                $openIdx = $this->nextSignificantIndex($tokens, $i);
                if ($prevId !== T_OBJECT_OPERATOR && $prevId !== T_DOUBLE_COLON && $prevId !== T_FUNCTION && $openIdx !== null && $tokens[$openIdx] === '(') {
                    $fnLower = strtolower($tokText);
                    $hint = match ($fnLower) {
                        'strftime', 'gmstrftime' => 'Use Carbon/DateTimeImmutable::format() or IntlDateFormatter',
                        'each' => 'Use foreach ($array as $k => $v)',
                        'create_function' => 'Use closure fn(...) / function(...)',
                        'mysql_connect' => 'Use DB / PDO MySQL connection',
                        default => 'Replace deprecated function',
                    };
                    $record(
                        'php8x.legacy_function_' . $fnLower,
                        '8.2+',
                        $tokLine,
                        "Function {$fnLower}() is deprecated/removed: {$hint}.",
                        "{$fnLower}(...)",
                        $hint,
                        false
                    );
                }
            }

            // Rule: PHP 8.4+ implicitly nullable parameter detection/fix: `function foo(Type $x = null)` / `fn(Type $x = null)` -> `?Type $x = null`
            if ($tokId === T_FUNCTION || $tokId === T_FN) {
                $openIdx = $this->nextSignificantIndex($tokens, $i);
                if ($tokId === T_FUNCTION && $openIdx !== null && is_array($tokens[$openIdx]) && $tokens[$openIdx][0] === T_STRING) {
                    // Named function/method
                    $openIdx = $this->nextSignificantIndex($tokens, $openIdx);
                }
                if ($openIdx !== null && $tokens[$openIdx] === '(') {
                    $closeIdx = $this->findMatchingParen($tokens, $openIdx);
                    if ($closeIdx !== null) {
                        $paramFixes = $this->analyzeImplicitNullableParams($tokens, $openIdx, $closeIdx);
                        if (!empty($paramFixes)) {
                            foreach ($paramFixes as $fix) {
                                $record(
                                    'php84.implicit_nullable_param',
                                    '8.4+',
                                    $fix['line'],
                                    'Implicitly nullable parameter declarations are deprecated in PHP 8.4+.',
                                    $fix['before'],
                                    $fix['after'],
                                    true
                                );
                            }
                            if (!$analyzeOnly) {
                                // Emit `function` token through parameter list applying ? prefixes at recorded indices
                                $fixMap = [];
                                foreach ($paramFixes as $fix) {
                                    $fixMap[$fix['type_start_idx']] = true;
                                }
                                for ($k = $i; $k <= $closeIdx; $k++) {
                                    if (isset($fixMap[$k])) {
                                        $outTokens[] = '?';
                                    }
                                    $kt = $tokens[$k];
                                    $outTokens[] = is_array($kt) ? $kt[1] : $kt;
                                }
                                $i = $closeIdx;
                                continue;
                            }
                        }
                    }
                }
            }

            // Rule: Legacy Model::boot() without `: void` when extending Model
            if ($tokId === T_STRING && $tokText === 'boot') {
                $prevSig = $this->prevSignificantToken($tokens, $i);
                if (is_array($prevSig) && $prevSig[0] === T_FUNCTION && str_contains($source, 'extends Model')) {
                    $openIdx = $this->nextSignificantIndex($tokens, $i);
                    if ($openIdx !== null && $tokens[$openIdx] === '(') {
                        $closeIdx = $this->findMatchingParen($tokens, $openIdx);
                        $afterParen = $closeIdx !== null ? $this->nextSignificantIndex($tokens, $closeIdx) : null;
                        if ($closeIdx !== null && $afterParen !== null && $tokens[$afterParen] === '{') {
                            $record(
                                'arknox.model_boot_void',
                                '8.2+',
                                $tokLine,
                                'Model::boot() overrides should declare `: void` return type.',
                                'function boot()',
                                'function boot(): void',
                                true
                            );
                            if (!$analyzeOnly) {
                                for ($k = $i; $k <= $closeIdx; $k++) {
                                    $kt = $tokens[$k];
                                    $outTokens[] = is_array($kt) ? $kt[1] : $kt;
                                }
                                $outTokens[] = ': void';
                                $i = $closeIdx;
                                continue;
                            }
                        }
                    }
                }
            }

            // Rule: Legacy Illuminate\* imports -> Arknox\*
            if (($tokId === T_NAME_QUALIFIED || $tokId === T_NAME_FULLY_QUALIFIED) && str_contains($tokText, 'Illuminate\\')) {
                $replaced = str_replace('Illuminate\\', 'Arknox\\', $tokText);
                $record(
                    'arknox.legacy_namespace',
                    '8.2+',
                    $tokLine,
                    'Upgrade legacy Illuminate namespace import to Arknox.',
                    $tokText,
                    $replaced,
                    true
                );
                if (!$analyzeOnly) {
                    $outTokens[] = $replaced;
                    continue;
                }
            }

            if (!$analyzeOnly) {
                $outTokens[] = $tokText;
            }
        }

        $newSource = $analyzeOnly ? $source : implode('', $outTokens);

        return [
            'content' => $newSource,
            'changes' => $changes,
            'rules' => $rules,
            'findings' => $findings,
            'manual' => $manual,
        ];
    }

    protected function analyzeImplicitNullableParams(array $tokens, int $openIdx, int $closeIdx): array
    {
        $fixes = [];
        $depth = 0;
        $segments = [];
        $segStart = $openIdx + 1;

        for ($i = $openIdx + 1; $i < $closeIdx; $i++) {
            $t = $tokens[$i];
            if ($t === '(' || $t === '[') {
                $depth++;
            } elseif ($t === ')' || $t === ']') {
                $depth--;
            } elseif ($t === ',' && $depth === 0) {
                $segments[] = [$segStart, $i - 1];
                $segStart = $i + 1;
            }
        }
        if ($segStart <= $closeIdx - 1) {
            $segments[] = [$segStart, $closeIdx - 1];
        }

        foreach ($segments as [$start, $end]) {
            // Find T_VARIABLE and '=' inside parameter segment at depth 0
            $varIdx = null;
            $eqIdx = null;
            $d = 0;
            for ($k = $start; $k <= $end; $k++) {
                $tk = $tokens[$k];
                if ($tk === '(' || $tk === '[') {
                    $d++;
                } elseif ($tk === ')' || $tk === ']') {
                    $d--;
                } elseif ($d === 0 && is_array($tk) && $tk[0] === T_VARIABLE && $varIdx === null) {
                    $varIdx = $k;
                } elseif ($d === 0 && $tk === '=' && $varIdx !== null && $eqIdx === null) {
                    $eqIdx = $k;
                    break;
                }
            }

            if ($varIdx === null || $eqIdx === null) {
                continue;
            }

            // Check if default value is literal null
            $valIdx = $this->nextSignificantIndex($tokens, $eqIdx);
            if ($valIdx === null || $valIdx > $end) {
                continue;
            }
            $valTok = $tokens[$valIdx];
            $afterVal = $this->nextSignificantIndex($tokens, $valIdx);
            if (!is_array($valTok) || strtolower($valTok[1]) !== 'null' || ($afterVal !== null && $afterVal <= $end)) {
                continue;
            }

            // Inspect type tokens between $start (skipping #[Attributes] and modifiers/&) and $varIdx
            $typeIndices = [];
            $inAttr = false;
            $attrDepth = 0;
            for ($k = $start; $k < $varIdx; $k++) {
                $tk = $tokens[$k];
                $id = is_array($tk) ? $tk[0] : null;
                $txt = is_array($tk) ? $tk[1] : $tk;

                if ($id === T_ATTRIBUTE) {
                    $inAttr = true;
                    $attrDepth = 1;
                    continue;
                }
                if ($inAttr) {
                    if ($txt === '[') {
                        $attrDepth++;
                    } elseif ($txt === ']') {
                        $attrDepth--;
                        if ($attrDepth <= 0) {
                            $inAttr = false;
                        }
                    }
                    continue;
                }

                if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                    continue;
                }
                if ($id === T_PUBLIC || $id === T_PROTECTED || $id === T_PRIVATE || $id === T_READONLY) {
                    continue;
                }
                if ($txt === '&' || $txt === '...') {
                    continue;
                }

                $typeIndices[] = $k;
            }

            if (empty($typeIndices)) {
                continue;
            }

            $firstIdx = $typeIndices[0];
            $firstTxt = is_array($tokens[$firstIdx]) ? $tokens[$firstIdx][1] : $tokens[$firstIdx];
            if ($firstTxt === '?') {
                continue; // already nullable
            }

            $typeStr = '';
            foreach ($typeIndices as $ti) {
                $typeStr .= is_array($tokens[$ti]) ? $tokens[$ti][1] : $tokens[$ti];
            }

            $lowerType = strtolower($typeStr);
            if ($lowerType === 'mixed' || $lowerType === 'null' || str_contains($typeStr, '|') || str_contains($typeStr, '&')) {
                continue; // mixed/null/union/intersection don't get leading ?
            }

            $varName = $tokens[$varIdx][1];
            $line = is_array($tokens[$firstIdx]) ? $tokens[$firstIdx][2] : $tokens[$varIdx][2];

            $fixes[] = [
                'type_start_idx' => $firstIdx,
                'line' => $line,
                'before' => "{$typeStr} {$varName} = null",
                'after' => "?{$typeStr} {$varName} = null",
            ];
        }

        return $fixes;
    }

    protected function checkComposerCompatibility(): array
    {
        $path = $this->basePath . DIRECTORY_SEPARATOR . 'composer.json';
        if (!is_file($path)) {
            return [];
        }

        $json = json_decode((string) file_get_contents($path), true);
        if (!is_array($json)) {
            return [];
        }

        $issues = [];
        $phpReq = $json['require']['php'] ?? '';
        if (is_string($phpReq) && $phpReq !== '' && !str_starts_with($phpReq, '>=')) {
            $issues[] = [
                'file' => 'composer.json',
                'line' => 1,
                'rule' => 'composer.php_constraint',
                'php_version' => '8.2+',
                'severity' => 'auto-fixable',
                'message' => "Composer PHP constraint '{$phpReq}' restricts upgrades; change to '>=8.2'.",
                'before' => $phpReq,
                'after' => '>=8.2',
                'auto_fixable' => true,
            ];
        }

        if (isset($json['config']['platform']['php'])) {
            $pin = (string) $json['config']['platform']['php'];
            $issues[] = [
                'file' => 'composer.json',
                'line' => 1,
                'rule' => 'composer.platform_pin',
                'php_version' => '8.2+',
                'severity' => 'auto-fixable',
                'message' => "Composer config.platform.php='{$pin}' pins dependencies; remove pin for automatic runtime adaptation.",
                'before' => $pin,
                'after' => '(unset)',
                'auto_fixable' => true,
            ];
        }

        return $issues;
    }

    protected function fixComposerCompatibility(?string $backupDir): int
    {
        $issues = $this->checkComposerCompatibility();
        if (empty($issues)) {
            return 0;
        }

        $path = $this->basePath . DIRECTORY_SEPARATOR . 'composer.json';
        $raw = (string) file_get_contents($path);
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return 0;
        }

        if ($backupDir !== null) {
            if (!is_dir($backupDir)) {
                mkdir($backupDir, 0755, true);
            }
            file_put_contents($backupDir . DIRECTORY_SEPARATOR . 'composer.json', $raw);
        }

        $count = 0;
        if (isset($json['require']['php']) && !str_starts_with((string) $json['require']['php'], '>=')) {
            $json['require']['php'] = '>=8.2';
            $count++;
        }
        if (isset($json['config']['platform']['php'])) {
            unset($json['config']['platform']['php']);
            if (empty($json['config']['platform'])) {
                unset($json['config']['platform']);
            }
            $count++;
        }

        if ($count > 0) {
            file_put_contents($path, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }

        return $count;
    }

    protected function lintFile(string $file): bool
    {
        $out = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        return $code === 0;
    }

    protected function collectPhpFiles(array $paths): array
    {
        $files = [];
        foreach ($paths as $rel) {
            $full = $this->basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (is_file($full) && str_ends_with(strtolower($full), '.php')) {
                $files[] = $full;
            } elseif (is_dir($full)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, RecursiveDirectoryIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->isFile() && strtolower($f->getExtension()) === 'php') {
                        $p = str_replace('\\', '/', $f->getPathname());
                        // Avoid rewriting Compatibility codemod rule strings inside CodeUpgrader itself
                        if (!str_ends_with($p, 'CodeUpgrader.php')) {
                            $files[] = $f->getPathname();
                        }
                    }
                }
            }
        }
        sort($files);
        return array_values(array_unique($files));
    }

    protected function relativePath(string $fullPath): string
    {
        $normFull = str_replace('\\', '/', $fullPath);
        $normBase = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/';
        return str_starts_with($normFull, $normBase) ? substr($normFull, strlen($normBase)) : $normFull;
    }

    protected function prevSignificantToken(array $tokens, int $idx): array|string|null
    {
        for ($k = $idx - 1; $k >= 0; $k--) {
            $t = $tokens[$k];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $t;
        }
        return null;
    }

    protected function nextSignificantIndex(array $tokens, int $idx): ?int
    {
        $n = count($tokens);
        for ($k = $idx + 1; $k < $n; $k++) {
            $t = $tokens[$k];
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $k;
        }
        return null;
    }

    protected function findMatchingParen(array $tokens, int $openIdx): ?int
    {
        $n = count($tokens);
        $depth = 0;
        for ($k = $openIdx; $k < $n; $k++) {
            $t = $tokens[$k];
            if ($t === '(') {
                $depth++;
            } elseif ($t === ')') {
                $depth--;
                if ($depth === 0) {
                    return $k;
                }
            }
        }
        return null;
    }

    protected function sliceTokensText(array $tokens, int $from, int $to): string
    {
        $s = '';
        for ($k = $from; $k <= $to; $k++) {
            $t = $tokens[$k];
            $s .= is_array($t) ? $t[1] : $t;
        }
        return trim($s);
    }
}
