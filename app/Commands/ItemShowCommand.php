<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class ItemShowCommand extends Command
{
    use TalksToServer;

    protected $signature = 'item:show {item : <bus>/<id>, or an id on the default bus}';

    protected $description = 'Show an item with its thread';

    public function handle(): int
    {
        [$bus, $id] = str_contains($this->argument('item'), '/') ? explode('/', $this->argument('item'), 2) : [null, $this->argument('item')];
        $item = $this->request('message.get', ['bus' => $bus, 'id' => $id]);
        if ($item === null) {
            return self::FAILURE;
        }

        $this->line("{$item['bus']}/{$item['id']}  {$item['type']}  {$item['state']}".($item['holder'] ? "  held by {$item['holder']}" : ''));
        foreach ($item['thread'] as $event) {
            $this->newLine();
            $this->line("<fg=gray>#{$event['event']} {$event['created_at']}</>".self::remoteNote($event));
            $this->line($event['text']);
        }

        return self::SUCCESS;
    }

    /**
     * On a remote bus: what is not on the remote (yet).
     *
     * @param  array<string, mixed>  $event
     */
    public static function remoteNote(array $event): string
    {
        return match ($event['remote'] ?? null) {
            'pending' => '  <fg=yellow>waiting to be sent</>',
            'refused' => '  <fg=red>refused by the remote, does not count: '.implode(' ', $event['remote_problems'] ?? []).'</>',
            default => '',
        };
    }
}
