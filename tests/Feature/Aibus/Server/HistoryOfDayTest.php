<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use Illuminate\Support\Facades\DB;
use Tests\Support\InProcessApi;
use TheVosCache\McpSuite\Common\Time\LocalTime;

/**
 * `history` with a `day`: the whole day in the zone of the service (docs/api/v2.md), in-process and through a real socket.
 */

/**
 * Puts events in the database as they are stored: the time in UTC, the text as given.
 *
 * @param  list<array{0: string, 1: string, 2?: string}>  $events  time (UTC), text, bus
 */
function storeEvents(array $events): void
{
    foreach (array_chunk($events, 100) as $chunk) {
        DB::connection('aibus')->table('events')->insert(array_map(fn (array $event) => [
            'bus' => $event[2] ?? 'local', 'type' => 'FYI', 'writer' => 'claude@matthijs', 'text' => $event[1], 'created_at' => $event[0],
        ], $chunk));
    }
}

beforeEach(function () {
    useBusDatabase();
    $this->texts = function (array $params): array {
        $api = $this->api ??= new InProcessApi;

        return array_column($api->handle($this->user ??= $api->connect('gui'), 'history', $params)['events'], 'text');
    };
});

it('gives the day in the zone of the service, from midnight to midnight, newest first', function () {
    LocalTime::use('Europe/Amsterdam');
    storeEvents([
        ['2026-12-24 22:59:59', 'last second of the 24th'],
        ['2026-12-24 23:00:00', 'midnight'],
        ['2026-12-25 12:00:00', 'noon'],
        ['2026-12-25 22:59:59', 'last second'],
        ['2026-12-25 23:00:00', 'midnight of the 26th'],
    ]);

    expect(($this->texts)(['day' => '2026-12-25']))->toBe(['last second', 'noon', 'midnight'])
        ->and(($this->texts)(['day' => '2026-12-24']))->toBe(['last second of the 24th'])
        ->and(($this->texts)(['day' => '2026-12-23']))->toBe([]);

    LocalTime::use('America/New_York');
    expect(($this->texts)(['day' => '2026-12-25']))->toBe(['midnight of the 26th', 'last second', 'noon'])
        ->and(($this->texts)(['day' => '2026-12-24']))->toBe(['midnight', 'last second of the 24th']);
});

it('gives the 23 and the 25 hours of the days the clock changes', function () {
    LocalTime::use('Europe/Amsterdam');
    storeEvents([
        ['2026-03-28 23:00:00', 'spring first'], ['2026-03-29 21:59:59', 'spring last'], ['2026-03-29 22:00:00', 'spring next'],
        ['2026-10-24 22:00:00', 'autumn first'], ['2026-10-25 22:59:59', 'autumn last'], ['2026-10-25 23:00:00', 'autumn next'],
    ]);

    expect(($this->texts)(['day' => '2026-03-29']))->toBe(['spring last', 'spring first'])
        ->and(($this->texts)(['day' => '2026-10-25']))->toBe(['autumn last', 'autumn first']);
});

it('sorts a day by time, also when a remote brought an event in later, and keeps to the bus', function () {
    LocalTime::use('UTC');
    storeEvents([
        ['2026-12-25 12:00:00', 'second'],
        ['2026-12-25 11:00:00', 'first, came in later'],
        ['2026-12-25 12:00:00', 'third, same second'],
        ['2026-12-25 13:00:00', 'elsewhere', 'side'],
    ]);
    DB::connection('aibus')->table('buses')->insert(['name' => 'side', 'created_at' => now()]);

    expect(($this->texts)(['day' => '2026-12-25', 'bus' => 'local']))->toBe(['third, same second', 'second', 'first, came in later'])
        ->and(($this->texts)(['day' => '2026-12-25']))->toBe(['elsewhere', 'third, same second', 'second', 'first, came in later'])
        ->and(($this->texts)(['day' => '2026-12-25', 'bus' => 'side']))->toBe(['elsewhere']);
});

it('refuses a day that is not YYYY-MM-DD', function (mixed $day) {
    try {
        ($this->texts)(['day' => $day]);
    } catch (BusException $exception) {
        expect($exception->errorCode)->toBe('invalid')->and($exception->getMessage())->toContain('YYYY-MM-DD');

        return;
    }
    $this->fail('It was not refused.');
})->with(['', 'today', '2026-1-5', '25-12-2026', '2026-02-30', '2026-13-01', '2026-00-10', "2026-12-25\n", '2026-12-25T00:00:00', 20261225, true, [['2026-12-25']]]);

it('gives a whole day of more than 1000 events through the socket, and limits only when asked', function () {
    $events = [];
    foreach (range(1, 1500) as $number) {
        $events[] = [date('Y-m-d H:i:s', strtotime('2026-12-24 23:00:00 UTC') + $number * 50), "busy {$number}"];
    }
    // Newer events: the newest 1000 no longer reach that day.
    foreach (range(1, 1200) as $number) {
        $events[] = [date('Y-m-d H:i:s', strtotime('2026-12-25 23:00:00 UTC') + $number), "newer {$number}"];
    }
    storeEvents($events);

    startServer(['TZ' => 'Europe/Amsterdam']);
    $user = serverClient(['client' => 'gui', 'name' => 'test']);
    $day = array_column($user->call('history', ['bus' => 'local', 'day' => '2026-12-25'])['events'], 'text');

    expect($day)->toHaveCount(1500)
        ->and($day[0])->toBe('busy 1500')
        ->and($day[1499])->toBe('busy 1')
        ->and($user->call('history', ['day' => '2026-12-26'])['events'])->toHaveCount(1200)
        ->and(array_column($user->call('history', ['day' => '2026-12-25', 'limit' => 2])['events'], 'text'))->toBe(['busy 1500', 'busy 1499'])
        // Without a day nothing changed: the newest, 100 when no limit is given.
        ->and($user->call('history')['events'])->toHaveCount(100)
        ->and(array_column($user->call('history', ['limit' => 2])['events'], 'text'))->toBe(['newer 1200', 'newer 1199'])
        ->and(fn () => $user->call('history', ['day' => 'yesterday']))->toThrow(BusException::class, 'YYYY-MM-DD');
});
