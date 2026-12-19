<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Skill\SkillInstaller;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class SkillInstallCommand extends Command
{
    protected $signature = 'skill:install {--ai=all : claude, codex, hermes or all}';

    protected $description = 'Write the small aibus skill (it points to the full skill on the MCP server) where each AI reads skills, and copy the standard to the home folder';

    public function handle(SkillInstaller $installer): int
    {
        $ais = $this->option('ai') === 'all' ? SkillInstaller::ais() : [(string) $this->option('ai')];
        $ok = true;

        foreach ($ais as $ai) {
            try {
                $what = $installer->install($ai);
                $this->line("{$ai}: {$what} ".SkillInstaller::path($ai));
            } catch (RuntimeException $exception) {
                $this->error("{$ai}: {$exception->getMessage()}");
                $ok = false;
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
