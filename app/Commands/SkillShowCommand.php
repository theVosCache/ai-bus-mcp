<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Skill\SkillText;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Output\OutputInterface;

class SkillShowCommand extends Command
{
    protected $signature = 'skill:show';

    protected $description = 'Print the skill for agents: how to use aibus, the rules, the tools and the message standard';

    public function handle(SkillText $text): int
    {
        $this->output->write($text->render()."\n", false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
