<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Skill\SkillInstaller;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class SkillUninstallCommand extends Command
{
    protected $signature = 'skill:uninstall {--ai=all : claude, codex, hermes or all}';

    protected $description = 'Remove the aibus skill that skill:install wrote';

    public function handle(SkillInstaller $installer): int
    {
        $ais = $this->option('ai') === 'all' ? SkillInstaller::ais() : [(string) $this->option('ai')];
        $ok = true;

        foreach ($ais as $ai) {
            try {
                $what = $installer->uninstall($ai);
                $this->line("{$ai}: {$what} ".SkillInstaller::path($ai));
            } catch (RuntimeException $exception) {
                $this->error("{$ai}: {$exception->getMessage()}");
                $ok = false;
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
