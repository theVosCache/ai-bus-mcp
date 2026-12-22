<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Aibus\Remote\Remote;
use App\Aibus\Remote\RemoteError;
use App\Aibus\Remote\RemoteEvent;
use App\Aibus\Remote\RemoteIdentity;
use App\Aibus\Remote\RemotePage;
use App\Aibus\RemoteDrivers\DriverSetting;
use App\Aibus\RemoteDrivers\RemoteDriver;
use React\Promise\PromiseInterface;
use TheVosCache\McpSuite\Abms\BusChecks;
use TheVosCache\McpSuite\Abms\BusKind;
use TheVosCache\McpSuite\Abms\MessageFormat;
use TheVosCache\McpSuite\Abms\Thread;
use TheVosCache\McpSuite\Abms\V1\MessageFormat as MessageFormatV1;
use TheVosCache\McpSuite\Abms\Version;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * A relay in memory, usable as a remote driver in tests (config aibus.remote_drivers): it orders events per bus,
 * refuses what breaks a thread rule (so the first claim wins), keeps client refs per person, and can be taken offline.
 * Its promises are settled at once. The raw methods (me, pushTo, pullFrom) also serve the HTTP fake relay.
 */
final class FakeRelay implements RemoteDriver
{
    public bool $online = true;

    /** Set to make the relay refuse pushes the way it refuses a non-member (403, not for good). */
    public ?string $refuseAll = null;

    /** @var array<string, Version> the version of the message standard per relay bus; version 1 when it is not here */
    public array $standard = [];

    /** Turn off for a relay from before versions: it says nothing about them and only takes version 1. */
    public bool $tellsStandard = true;

    /** Set to make the relay refuse every call because this aibus is too old for the bus (426), with this message. */
    public ?string $updateNeeded = null;

    /** Set to store pushes and answer with this error all the same: `unreachable`, or `http_504` from a proxy. */
    public ?string $loseAnswers = null;

    /** Set to move the bus to version 2 right after the next push was stored. */
    public bool $moveAfterPush = false;

    /** @var array<string, list<array<string, mixed>>> events per relay bus */
    public array $events = [];

    public int $pushes = 0;

    public int $pulls = 0;

    /** @var list<array{push: string, parent: ?string}> */
    public array $parents = [];

    /**
     * @param  list<string>  $buses  the relay buses the token's person is a member of
     */
    public function __construct(public string $handle = 'matthijs', public array $buses = ['team']) {}

    public function description(): string
    {
        return 'A relay in memory, for tests.';
    }

    public function settings(): array
    {
        return [
            new DriverSetting('url', 'where the relay is'),
            new DriverSetting('token', 'the token', secret: true),
            new DriverSetting('bus', 'the bus on the relay', required: false),
        ];
    }

    public function problems(array $settings, string $bus): array
    {
        return str_starts_with($settings['url'] ?? '', 'https://') ? [] : ['The url must start with https://.'];
    }

    public function where(array $settings, string $bus): string
    {
        return ($settings['url'] ?? '').' · '.($settings['bus'] ?? $bus);
    }

    public function connect(array $settings, string $bus): Remote
    {
        $relay = $this;
        $channel = $settings['bus'] ?? $bus;

        return new class($relay, $channel, $settings['token'] ?? '') implements Remote
        {
            public function __construct(private FakeRelay $relay, private string $channel, private string $token) {}

            public function identify(): PromiseInterface
            {
                return $this->relay->call(fn () => $this->token === 'wrong'
                    ? throw new RemoteError('The relay does not accept the token (HTTP 401).', 'unauthorized')
                    : new RemoteIdentity('Matthijs', $this->relay->handle, in_array($this->channel, $this->relay->buses, true)));
            }

            public function push(string $text, string $clientRef, ?string $parentRef): PromiseInterface
            {
                $this->relay->parents[] = ['push' => $text, 'parent' => $parentRef];

                return $this->relay->call(function () use ($text, $clientRef) {
                    $event = $this->relay->pushTo($this->channel, $text, $clientRef);
                    if ($this->relay->moveAfterPush) {
                        $this->relay->moveAfterPush = false;
                        $this->relay->standard[$this->channel] = Version::V2;
                    }
                    if ($this->relay->loseAnswers !== null) {
                        throw new RemoteError('The answer got lost.', $this->relay->loseAnswers);
                    }

                    return new RemoteEvent($event['seq'], (string) $event['seq'], $event['text'], $event['created_at']);
                });
            }

            public function threads(): PromiseInterface
            {
                return $this->relay->call(fn () => array_values(array_unique(array_filter(array_column($this->relay->events[$this->channel] ?? [], 'id')))));
            }

            public function pull(?string $cursor): PromiseInterface
            {
                return $this->relay->call(function () use ($cursor) {
                    $page = $this->relay->pullFrom($this->channel, (int) $cursor, 500);

                    return new RemotePage(
                        array_map(fn (array $event) => new RemoteEvent($event['seq'], (string) $event['seq'], $event['text'], $event['created_at']), $page['events']),
                        (string) $page['next_after'],
                        standard: $page['standard'] ?? null,
                    );
                });
            }
        };
    }

    /**
     * Runs a call as the relay would answer it: rejected when offline or when it throws.
     *
     * @param  callable(): mixed  $call
     */
    public function call(callable $call): PromiseInterface
    {
        if (! $this->online) {
            return reject(RemoteError::unreachable('the relay is down'));
        }
        try {
            return resolve($call());
        } catch (RemoteError $error) {
            return reject($error);
        }
    }

    /**
     * @return array{name: string, handle: string, buses: list<string>}
     */
    public function me(): array
    {
        return ['name' => 'Matthijs', 'handle' => $this->handle, 'buses' => $this->buses];
    }

    /**
     * @return array<string, mixed> the stored event
     *
     * @throws RemoteError
     */
    public function pushTo(string $channel, string $text, string $clientRef): array
    {
        if ($this->refuseAll !== null) {
            throw new RemoteError($this->refuseAll, 'refused');
        }
        $this->checkVersion();
        $this->pushes++;

        foreach ($this->events[$channel] ?? [] as $event) {
            if ($event['client_ref'] === $clientRef && $event['person'] === $this->handle) {
                return $event;
            }
        }

        return $this->store($channel, $text, $clientRef, $this->handle);
    }

    /**
     * @return array{events: list<array<string, mixed>>, next_after: int, standard?: int}
     */
    public function pullFrom(string $channel, int $after, int $limit): array
    {
        $this->pulls++;
        $this->checkVersion();
        $events = array_slice(array_values(array_filter($this->events[$channel] ?? [], fn (array $event) => $event['seq'] > $after)), 0, $limit);

        return ['events' => array_map(fn (array $event) => array_diff_key($event, ['client_ref' => 1, 'person' => 1]), $events), 'next_after' => $events === [] ? $after : end($events)['seq'],
            ...($this->tellsStandard ? ['standard' => $this->standardOf($channel)->value] : [])];
    }

    /**
     * A text that is there without any check, as a remote without the relay's rules could hold it.
     */
    public function raw(string $channel, string $text): void
    {
        $seq = count($this->events[$channel] ?? []) + 1;
        $id = preg_match('/ - ([A-Z]{2}-[A-Z0-9]{6})(?: - ABMS V\d+)?$/', $text, $match) === 1 ? $match[1] : null;
        $this->events[$channel][] = ['seq' => $seq, 'bus' => $channel, 'id' => $id, 'type' => '', 'text' => $text, 'created_at' => date(DATE_ATOM), 'client_ref' => "raw-{$seq}", 'person' => ''];
    }

    private function standardOf(string $channel): Version
    {
        return $this->standard[$channel] ?? Version::V1;
    }

    private function checkVersion(): void
    {
        if ($this->updateNeeded !== null) {
            throw new RemoteError($this->updateNeeded, 'update_needed');
        }
    }

    /**
     * Removes a thread on the relay, as an admin would by hand.
     */
    public function deleteThread(string $channel, string $id): void
    {
        $this->events[$channel] = array_values(array_filter($this->events[$channel] ?? [], fn (array $event) => $event['id'] !== $id));
    }

    /**
     * A message pushed by someone else (another laptop or person), checked like any push.
     *
     * @return array<string, mixed>
     */
    public function pushFromElsewhere(string $channel, string $text, string $person = 'anna'): array
    {
        return $this->store($channel, $text, 'elsewhere-'.bin2hex(random_bytes(4)), $person);
    }

    /**
     * @return array<string, mixed>
     */
    private function store(string $channel, string $text, string $clientRef, string $person): array
    {
        $bus = $this->standardOf($channel);
        $format = $this->tellsStandard ? new MessageFormat : new MessageFormatV1;
        $message = $format->parse($text)->message ?? throw new RemoteError('Not a standard message.', 'not_standard', ['Not a standard message.'], true);

        if ($message->writer()?->user !== $person) {
            throw new RemoteError("This token belongs to {$person}.", 'refused');
        }

        if ($message->version !== $bus) {
            $problem = "This bus is on ABMS V{$bus->value}; this message is written in ABMS V{$message->version->value}.";
            throw new RemoteError("Nothing was stored: {$problem}", 'wrong_version', [$problem], true, $bus->value);
        }

        $thread = null;
        if ($message->id !== null) {
            $texts = array_column(array_filter($this->events[$channel] ?? [], fn (array $event) => $event['id'] === $message->id->value), 'text');
            if ($texts !== []) {
                if ($message->isOpening() && $message->type->value !== 'FYI') {
                    throw new RemoteError("There is already a message {$message->id} on this bus. Use a new id.", 'id_taken', [], true);
                }
                $thread = Thread::fromTexts(array_values($texts), $bus)->thread;
            }
        }

        $problems = (new BusChecks)->check($message, BusKind::Remote, $thread, null);
        if ($problems !== []) {
            throw new RemoteError('Nothing was posted: '.implode(' ', $problems), 'not_standard', $problems, true);
        }

        $event = [
            'seq' => count($this->events[$channel] ?? []) + 1,
            'bus' => $channel,
            'id' => $message->id?->value,
            'type' => $message->type->value,
            'writer' => (string) $message->writer(),
            'addressed_to' => $message->addressedTo !== null ? (string) $message->addressedTo : null,
            'text' => $format->render($message),
            'created_at' => date(DATE_ATOM),
            'client_ref' => $clientRef,
            'person' => $person,
        ];
        $this->events[$channel][] = $event;

        return $event;
    }
}
