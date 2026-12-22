<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Skill\Standard;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Output\OutputInterface;

class SkillStandardCommand extends Command
{
    protected $signature = 'skill:standard {--standard-version= : The version of the standard; the newest when left out}';

    protected $description = 'Print the aibus message standard';

    public function handle(): int
    {
        try {
            $text = Standard::text((int) ($this->option('standard-version') ?? Standard::LATEST));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->output->write($text, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
