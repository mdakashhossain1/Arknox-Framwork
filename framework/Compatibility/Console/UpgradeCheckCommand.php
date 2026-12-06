<?php

declare(strict_types=1);

namespace Arknox\Compatibility\Console;

use Arknox\Compatibility\CodeUpgrader;
use Arknox\Compatibility\CompatibilityLayer;
use Arknox\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'upgrade:check')]
class UpgradeCheckCommand extends Command
{
    protected $signature = 'upgrade:check
        {--target=8.4 : The PHP version to check forward-compatibility against}
        {--fix : Apply every safe automatic fix after the report}';

    protected $description = 'Scan application code for PHP 8.2 → 8.5+ deprecations and legacy patterns';

    public function handle(): int
    {
        if ($this->option('fix')) {
            return $this->call('upgrade:fix', ['--target' => $this->option('target')]);
        }

        $runtime = CompatibilityLayer::reportRuntime($this->arknox->basePath('composer.json'));
        $report = (new CodeUpgrader($this->arknox->basePath(), (string) $this->option('target')))->scan();

        $this->components->twoColumnDetail('Runtime PHP', $runtime['current_php']);
        $this->components->twoColumnDetail('Composer constraint', $runtime['composer_php_constraint']);
        $this->components->twoColumnDetail('Forward compatible', $runtime['forward_compatible'] ? '<fg=green>yes</>' : '<fg=red>no</>');
        $this->components->twoColumnDetail('Platform lock', $runtime['platform_php_locked'] ? $runtime['platform_php_value'] : 'none');
        $this->components->twoColumnDetail('Files scanned', (string) $report['files_scanned']);
        $this->newLine();

        $issues = array_merge($report['composer_issues'], $report['issues']);
        if ($issues === []) {
            $this->components->info('No deprecations or legacy patterns found.');

            return self::SUCCESS;
        }

        $this->table(
            ['Location', 'Rule', 'PHP', 'Mode', 'Suggested change'],
            array_map(static fn (array $issue) => [
                $issue['file'].':'.$issue['line'],
                $issue['rule'],
                $issue['php_version'],
                $issue['severity'],
                mb_strimwidth($issue['before'].' → '.$issue['after'], 0, 56, '…'),
            ], array_slice($issues, 0, 50)),
        );

        if (count($issues) > 50) {
            $this->components->warn('Showing the first 50 of '.count($issues).' findings.');
        }

        $this->components->info(sprintf('%d auto-fixable, %d to review manually.', $report['fixable_count'], $report['manual_count']));

        if ($report['fixable_count'] > 0) {
            $this->components->bulletList(['Run <comment>php arknox upgrade:fix</comment> to apply the safe fixes (with backup and lint check).']);
        }

        return self::SUCCESS;
    }
}
