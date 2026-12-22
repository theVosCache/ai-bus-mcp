<?php

declare(strict_types=1);

namespace App\Aibus\Remote;

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use App\Aibus\Bus\MoveToVersion2;
use App\Aibus\RemoteDrivers\RemoteDrivers;
use Closure;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use stdClass;
use TheVosCache\McpSuite\Abms\Version;
use Throwable;

use function React\Promise\all;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Keeps the remote buses in step with their remote, through the bus's driver (only the Remote interface: nothing here
 * knows what kind of remote it is). One sync of a bus: send what waits (the outbox), one message at a
 * time and in order, then read what is new after the cursor. Only one sync per bus runs at a time; asking while one
 * runs queues one more after it. The remote's order decides: a message it refuses is marked refused and its item
 * rebuilt. When the bus moved to version 2 of the message standard there, it moves here too. A remote that cannot be reached leaves the messages waiting for the next sync.
 */
final class RemoteSync
{
    /** @var array<string, true> the buses with a sync running */
    private array $running = [];

    /** @var array<string, Deferred<array<string, mixed>>> the sync queued after the running one */
    private array $queued = [];

    /** How often (seconds) a sync also asks the remote which threads it still has. */
    public const int CHECK_THREADS_EVERY = 300;

    /** @var array<string, float> when each bus last asked which threads the remote has */
    private array $threadsCheckedAt = [];

    /** @var array<string, true> buses whose next sync asks which threads the remote has, whenever it was last done */
    private array $checkThreads = [];

    /** @var array<string, array{error: ?string, failed_at: ?string}> */
    private array $errors = [];

    /** @var list<Closure(string, array<string, mixed>): void> */
    private array $listeners = [];

    public function __construct(
        private readonly BusRegistry $buses,
        private readonly BusStore $store,
        private readonly RemoteDrivers $drivers,
        private readonly MoveToVersion2 $mover,
    ) {}

    /**
     * Hears `remote.synced`, `remote.failed`, `remote.version`, `remote.removed` and `remote.refused` (never with message text).
     *
     * @param  Closure(string, array<string, mixed>): void  $listener
     */
    public function onEvent(Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * Syncs every remote bus.
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function syncAll(bool $checkThreads = false): PromiseInterface
    {
        /** @var PromiseInterface<list<array<string, mixed>>> */
        return all(array_map(fn (string $bus) => $this->sync($bus, $checkThreads), $this->buses->remoteBuses()));
    }

    /**
     * Syncs one bus; resolves with its state when done (also when the remote could not be reached).
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function sync(string $bus, bool $checkThreads = false): PromiseInterface
    {
        if ($checkThreads) {
            $this->checkThreads[$bus] = true;
        }

        $remote = $this->buses->remoteOf($bus);
        if ($remote === null || $remote->waiting()) {
            return resolve($this->state($bus));
        }

        if (isset($this->running[$bus])) {
            $this->queued[$bus] ??= new Deferred;

            return $this->queued[$bus]->promise();
        }

        $this->running[$bus] = true;

        return $this->run($bus)->then(function () use ($bus) {
            unset($this->running[$bus]);
            $state = $this->state($bus);
            if (isset($this->queued[$bus])) {
                $next = $this->queued[$bus];
                unset($this->queued[$bus]);
                $this->sync($bus)->then(fn (array $state) => $next->resolve($state));
            }

            return $state;
        });
    }

    /**
     * The sync state of a remote bus: when it last read the remote, what waits to be sent and the last error.
     *
     * @return array<string, mixed>
     */
    public function state(string $bus): array
    {
        $remote = $this->buses->remoteOf($bus);
        if ($remote === null) {
            return ['bus' => $bus];
        }

        return [
            'bus' => $bus,
            'remote' => $remote->driver,
            'where' => $this->whereOf($remote),
            'synced_at' => $this->store->syncedAt($bus),
            'pending' => $this->store->pendingCount($bus),
            'error' => $remote->waiting()
                ? 'Waits for its credentials: run '.$this->drivers->credentialsCommand($remote).'.'
                : $this->errors[$bus]['error'] ?? null,
            'failed_at' => $this->errors[$bus]['failed_at'] ?? null,
            'running' => isset($this->running[$bus]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function states(): array
    {
        return array_map($this->state(...), $this->buses->remoteBuses());
    }

    /**
     * Who the credentials of a bus's remote (stored, or about to be) belong to.
     *
     * @param  array<string, string>  $settings
     * @return PromiseInterface<RemoteIdentity>
     */
    public function identify(string $driver, array $settings, string $bus): PromiseInterface
    {
        try {
            return $this->drivers->get($driver)->connect($settings, $bus)->identify();
        } catch (Throwable $error) {
            return reject($error);
        }
    }

    private function whereOf(BusRemote $remote): string
    {
        try {
            return $this->drivers->get($remote->driver)->where($remote->settings, $remote->bus);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * @return PromiseInterface<null>
     */
    private function run(string $bus): PromiseInterface
    {
        try {
            $config = $this->buses->remoteOf($bus) ?? throw new RemoteError("Bus '{$bus}' has no remote.");
            $remote = $this->drivers->get($config->driver)->connect($config->settings, $bus);
            $pushed = $this->pushAll($bus, $remote);
        } catch (Throwable $error) {
            return resolve($this->failed($bus, $error));
        }

        // A push the remote answered with an error (5xx, a membership problem) does not stop what comes in. After a
        // push that got no answer the pull waits: that message may be stored there already and would come back as
        // someone else's.
        $pushError = null;

        return $pushed
            ->then(null, function (Throwable $error) use (&$pushError) {
                if ($error instanceof RemoteError && $error->errorCode !== 'unreachable') {
                    $pushError = $error;

                    return null;
                }
                throw $error;
            })
            ->then(fn () => $this->pullAll($bus, $remote))
            ->then(fn () => $this->checkThreads($bus, $remote))
            ->then(function () use (&$pushError) {
                if ($pushError !== null) {
                    throw $pushError;
                }
            })
            ->then(function () use ($bus) {
                unset($this->errors[$bus]);
                $this->emit('remote.synced', $this->state($bus));

                return null;
            }, fn (Throwable $error) => $this->failed($bus, $error));
    }

    /**
     * @return PromiseInterface<null>
     */
    private function pushAll(string $bus, Remote $remote): PromiseInterface
    {
        $event = $this->store->nextPending($bus);
        if ($event === null) {
            return resolve(null);
        }

        $message = $this->store->read($bus, (string) $event->text)->message;
        $parentRef = $message !== null && ! $message->isOpening() ? $this->store->openingRef($bus, $event->item_id) : null;

        return $remote->push((string) $event->text, (string) $event->client_ref, $parentRef)->then(
            function (RemoteEvent $stored) use ($bus, $remote, $event) {
                $this->store->markSent((int) $event->id, $stored);

                return $this->pushAll($bus, $remote);
            },
            function (Throwable $error) use ($bus, $remote, $event) {
                if (! $error instanceof RemoteError || ! $error->final) {
                    throw $error;
                }
                if ($error->errorCode === 'wrong_version' && $this->follow($bus, $error->standard)) {
                    return $this->pushAll($bus, $remote);
                }
                $problems = $error->problems !== [] ? $error->problems : [$error->getMessage()];
                $this->store->markRefused((int) $event->id, $problems);
                $this->refused($bus, $event, $error->errorCode, $problems);

                return $this->pushAll($bus, $remote);
            },
        );
    }

    /**
     * Moves the bus to the version of the message standard its remote has it on.
     *
     * @param  ?int  $standard  what the remote says; null when it does not
     * @return bool whether the bus moved
     *
     * @throws RemoteError when aibus cannot follow
     */
    private function follow(string $bus, ?int $standard): bool
    {
        $current = $this->buses->standard($bus);
        if ($standard === null || $standard === $current->value) {
            return false;
        }
        if (Version::tryFrom($standard) === null) {
            throw new RemoteError("This bus is on version {$standard} of the message standard, which this aibus does not know. Update aibus; nothing is lost.", 'update_needed');
        }
        if ($standard < $current->value) {
            throw new RemoteError("The remote says this bus is on version {$standard} of the message standard, but it was on version {$current->value} already, and a bus does not go back. Is it still the same bus there?", 'wrong_version');
        }

        $refused = $this->mover->move($bus);
        $this->emit('remote.version', ['bus' => $bus, 'standard' => $standard]);
        foreach ($refused as $event) {
            $this->refused($bus, $event, 'not_standard', array_values((array) json_decode((string) $event->remote_error, true)));
        }

        return true;
    }

    /**
     * @param  list<string>  $problems
     */
    private function refused(string $bus, stdClass $event, string $code, array $problems): void
    {
        $this->emit('remote.refused', [
            'bus' => $bus,
            'event' => (int) $event->id,
            'id' => $event->item_id,
            'type' => $event->type,
            'writer' => $event->writer,
            'code' => $code,
            'problems' => $problems,
        ]);
    }

    /**
     * @return PromiseInterface<null>
     */
    private function pullAll(string $bus, Remote $remote): PromiseInterface
    {
        return $remote->pull($this->store->cursor($bus))->then(function (RemotePage $page) use ($bus, $remote) {
            $this->follow($bus, $page->standard);
            if ($page->events === [] && $page->cursor === ($this->store->cursor($bus) ?? '')) {
                $this->store->touchCursor($bus);

                return null;
            }
            $this->store->receive($bus, $page->events, $page->cursor);

            return $page->more ? $this->pullAll($bus, $remote) : null;
        });
    }

    /**
     * Now and then (and when asked, such as a manual sync): drop the local threads the remote no longer has.
     *
     * @return PromiseInterface<null>
     */
    private function checkThreads(string $bus, Remote $remote): PromiseInterface
    {
        $due = isset($this->checkThreads[$bus]) || microtime(true) - ($this->threadsCheckedAt[$bus] ?? 0) >= self::CHECK_THREADS_EVERY;
        if (! $due) {
            return resolve(null);
        }
        unset($this->checkThreads[$bus]);
        $this->threadsCheckedAt[$bus] = microtime(true);

        return $remote->threads()->then(function (?array $ids) use ($bus) {
            if ($ids === null) {
                return null;
            }
            $gone = $this->store->forgetMissing($bus, $ids);
            if ($gone !== []) {
                $this->emit('remote.removed', ['bus' => $bus, 'ids' => $gone]);
            }

            return null;
        });
    }

    private function failed(string $bus, Throwable $error): null
    {
        $message = $error instanceof RemoteError || $error instanceof BusException
            ? $error->getMessage()
            : 'The sync failed ('.$error::class.').';
        $this->errors[$bus] = ['error' => $message, 'failed_at' => now()->toIso8601String()];
        $this->emit('remote.failed', $this->state($bus));

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function emit(string $event, array $data): void
    {
        foreach ($this->listeners as $listener) {
            $listener($event, $data);
        }
    }
}
