<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class ItemCloseCommand extends Command
{
    use TalksToServer;

    protected $signature = 'item:close {item : <bus>/<id>, or an id on the default bus} {--reason= : Why, or the answer you found; an ASK nobody answered needs it}';

    protected $description = 'Close an item as yourself (user@<person>), with a CLOSED in its thread';

    public function handle(): int
    {
        [$bus, $id] = str_contains($this->argument('item'), '/') ? explode('/', $this->argument('item'), 2) : [null, $this->argument('item')];
        $posted = $this->request('message.close', ['bus' => $bus, 'id' => $id, 'tldr' => 'Closed by the user', 'body' => $this->option('reason')]);
        if ($posted === null) {
            return self::FAILURE;
        }

        $this->info("Closed {$posted['bus']}/{$posted['id']}.");
        $this->remoteResult($posted);

        return self::SUCCESS;
    }
}
