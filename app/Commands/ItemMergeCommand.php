<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class ItemMergeCommand extends Command
{
    use TalksToServer;

    protected $signature = 'item:merge {item : <bus>/<id>, or an id on the default bus}';

    protected $description = 'Mark a PR of your own agents as merged, with a MERGED in its thread';

    public function handle(): int
    {
        [$bus, $id] = str_contains($this->argument('item'), '/') ? explode('/', $this->argument('item'), 2) : [null, $this->argument('item')];
        $posted = $this->request('message.merge', ['bus' => $bus, 'id' => $id, 'tldr' => 'Merged by the user']);
        if ($posted === null) {
            return self::FAILURE;
        }

        $this->info("Merged {$posted['bus']}/{$posted['id']}.");
        $this->remoteResult($posted);

        return self::SUCCESS;
    }
}
