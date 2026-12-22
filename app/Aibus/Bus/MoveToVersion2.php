<?php

declare(strict_types=1);

namespace App\Aibus\Bus;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use stdClass;
use TheVosCache\McpSuite\Abms\BusChecks;
use TheVosCache\McpSuite\Abms\Thread;
use TheVosCache\McpSuite\Abms\V1\MessageFormat as MessageFormatV1;
use TheVosCache\McpSuite\Abms\Version;

/**
 * Moves a bus from version 1 of the message standard to version 2: a local bus when the service starts, a remote bus when
 * its remote says it moved. Open threads go on. What still waits to be sent is written again in version 2; what version 2
 * does not allow is refused here, with the reason.
 */
final readonly class MoveToVersion2
{
    public function __construct(
        private BusRegistry $buses,
        private BusStore $store,
        private MessageFormatV1 $v1 = new MessageFormatV1,
        private BusChecks $checks = new BusChecks,
    ) {}

    /**
     * Every local bus that is still on version 1 (made by aibus before 0.6.0, or on a remote until now).
     */
    public function localBuses(): void
    {
        foreach ($this->buses->all() as $bus) {
            if ($bus['remote'] === null && $bus['standard'] === Version::V1->value) {
                $this->move($bus['name']);
            }
        }
    }

    /**
     * @return list<stdClass> the events that waited to be sent and are refused now
     */
    public function move(string $bus): array
    {
        return $this->db()->transaction(function () use ($bus): array {
            $before = $this->states($bus);
            $this->buses->setStandard($bus, Version::V2);
            $refused = $this->rewriteWaiting($bus);

            $items = $this->db()->table('events')->where('bus', $bus)->whereNotNull('item_id')->distinct()->pluck('item_id');
            foreach ($items as $item) {
                $this->store->rebuildItem($bus, (string) $item);
            }

            $after = $this->states($bus);
            foreach ($before as $item => [$state, $updatedAt]) {
                $now = $after[$item][0] ?? 'gone';
                if ($now === $state) {
                    // Nothing happened in it: only the way it is kept changed.
                    $this->db()->table('items')->where('bus', $bus)->where('id', $item)->update(['updated_at' => $updatedAt]);
                } else {
                    $this->store->logActivity($bus, 'aibus', "version 2: {$item} {$state} -> {$now}", true);
                }
            }

            return $refused;
        });
    }

    /**
     * @return array<string, array{string, string}> per item its state and when it was updated
     */
    private function states(string $bus): array
    {
        return $this->db()->table('items')->where('bus', $bus)->get(['id', 'state', 'updated_at'])
            ->mapWithKeys(fn (stdClass $item): array => [(string) $item->id => [(string) $item->state, (string) $item->updated_at]])->all();
    }

    /**
     * Oldest first, each checked in its thread as it is with what waited before it.
     *
     * @return list<stdClass>
     */
    private function rewriteWaiting(string $bus): array
    {
        $refused = [];
        $waiting = $this->db()->table('events')->where('bus', $bus)->where('remote_state', BusStore::PENDING)->orderBy('id')->get();

        foreach ($waiting as $event) {
            $message = $this->v1->parse((string) $event->text)->message?->inVersion(Version::V2);
            if ($message === null) {
                continue;
            }
            $texts = $event->item_id === null ? [] : $this->store->threadEvents($bus, (string) $event->item_id)
                ->where(fn ($query) => $query->where('remote_state', '!=', BusStore::PENDING)->orWhere('id', '<', $event->id))
                ->pluck('text')->map(fn ($text): string => (string) $text)->all();
            $problems = $this->checks->check($message, $this->buses->kind($bus), Thread::fromTexts(array_values($texts), Version::V2)->thread);

            if ($problems === []) {
                $this->db()->table('events')->where('id', $event->id)->update(['text' => $this->store->render($message)]);
            } else {
                $this->store->markRefused((int) $event->id, $problems);
                $event->remote_error = json_encode($problems);
                $refused[] = $event;
            }
        }

        return $refused;
    }

    private function db(): Connection
    {
        return DB::connection('aibus');
    }
}
