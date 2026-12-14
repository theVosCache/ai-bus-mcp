<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class ItemPruneCommand extends Command
{
    use TalksToServer;

    protected $signature = 'item:prune {--days= : Remove items finished more than this many days ago (default: the retention)} {--force : Do not ask first}';

    protected $description = 'Remove closed items and their messages (the server also does this every day with the retention)';

    public function handle(): int
    {
        $days = $this->option('days') !== null ? max(0, (int) $this->option('days')) : (int) config('aibus.retention_days');

        $count = $this->request('prune', ['days' => $days, 'dry_run' => true]);
        if ($count === null) {
            return self::FAILURE;
        }

        if ($count['count'] === 0) {
            $this->line("Nothing to remove: no closed item is older than {$days} days.");

            return self::SUCCESS;
        }

        $items = $count['count'] === 1 ? '1 closed item' : "{$count['count']} closed items";
        if (! $this->option('force') && ! $this->confirm("Remove {$items} finished more than {$days} days ago, with ".($count['count'] === 1 ? 'its' : 'their').' messages? This cannot be undone.')) {
            return self::SUCCESS;
        }

        $result = $this->request('prune', ['days' => $days]);
        if ($result === null) {
            return self::FAILURE;
        }

        $this->info('Removed '.($result['count'] === 1 ? '1 closed item' : "{$result['count']} closed items").'.');

        return self::SUCCESS;
    }
}
