<?php

declare(strict_types=1);

namespace Arknox\Compatibility\Console;

use Arknox\Compatibility\CodeUpgrader;
use Arknox\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'upgrade:fix')]
class UpgradeFixCommand extends Command
{
    protected $signature = 'upgrade:fix
        {--target=8.4 : The PHP version to upgrade code towards}
        {--no-backup : Do not keep a backup of modified files}
        {--core : Also run composer update for the current PHP version}';

    protected $description = 'Automatically fix PHP 8.2 → 8.5+ deprecations and legacy patterns in application code';

    protected $hidden = true;

    public function handle(): int
    {
        $upgrader = new CodeUpgrader($this->arknox->basePath(), (string) $this->option('target'));
        $result = $upgrader->fix(backup: ! $this->option('no-backup'));

        if ($this->option('core')) {
            $this->components->task('Updating Composer packages for PHP '.PHP_VERSION, function () {
                return (new Process(['composer', 'update', '--no-interaction'], $this->arknox->basePath()))
                    ->setTimeout(null)
                    ->run() === 0;
            });
        }

        if ($result['files_modified'] === 0) {
            $this->components->info('Nothing to fix: the code is already forward-compatible.');
        } else {
            $this->components->info(sprintf(
                'Modified %d %s, applied %d %s (%d rolled back after a failed lint).',
                $result['files_modified'],
                str('file')->plural($result['files_modified']),
                $result['fixes_applied'],
                str('fix')->plural($result['fixes_applied']),
                $result['rolled_back'],
            ));

            if ($result['backup_dir']) {
                $this->components->twoColumnDetail('Backup', $result['backup_dir']);
            }

            $this->table(['File', 'Status', 'Fixes', 'Rules'], array_map(
                static fn (array $detail) => [$detail['file'], $detail['status'], (string) $detail['changes'], implode(', ', $detail['rules'])],
                $result['details'],
            ));
        }

        if ($result['remaining_manual'] !== []) {
            $this->components->warn(count($result['remaining_manual']).' item(s) need manual review:');
            $this->components->bulletList(array_map(
                static fn (array $item) => "{$item['file']}:{$item['line']} [{$item['rule']}] {$item['message']}",
                $result['remaining_manual'],
            ));
        }

        return self::SUCCESS;
    }
}
