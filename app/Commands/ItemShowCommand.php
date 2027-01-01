<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Tui\BusData;
use App\Commands\Concerns\TalksToServer;
use Illuminate\Support\Facades\Date;
use LaravelZero\Framework\Commands\Command;
use TheVosCache\McpSuite\Common\Time\LocalTime;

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

        $this->line("{$item['bus']}/{$item['id']}  {$item['type']}  ".BusData::state($item).($item['holder'] ? "  held by {$item['holder']}" : '').self::places($item));
        foreach ($item['thread'] as $event) {
            $this->newLine();
            $this->line("<fg=gray>#{$event['event']} ".LocalTime::iso(Date::parse($event['created_at'])).'</>'.self::remoteNote($event));
            $this->line($event['text']);
        }

        return self::SUCCESS;
    }

    /**
     * The review places of a PR (version 2): how many are taken, and by whom.
     *
     * @param  array<string, mixed>  $item
     */
    public static function places(array $item): string
    {
        if (! isset($item['reviewers'])) {
            return '';
        }

        return '  reviewers '.count($item['places'])."/{$item['reviewers']}".($item['places'] !== [] ? ': '.implode(', ', $item['places']) : '');
    }

    /**
     * What does not count, and on a remote bus what is not on the remote (yet).
     *
     * @param  array<string, mixed>  $event
     */
    public static function remoteNote(array $event): string
    {
        if (($event['problems'] ?? []) !== []) {
            return '  <fg=red>does not follow the standard, does not count: '.implode(' ', $event['problems']).'</>';
        }

        return match ($event['remote'] ?? null) {
            'pending' => '  <fg=yellow>waiting to be sent</>',
            'refused' => '  <fg=red>refused by the remote, does not count: '.implode(' ', $event['remote_problems'] ?? []).'</>',
            default => '',
        };
    }
}
