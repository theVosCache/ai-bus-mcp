<?php

use App\Commands\BusSyncCommand;
use Illuminate\Support\Facades\Date;
use TheVosCache\McpSuite\Common\Time\LocalTime;

beforeEach(function () {
    useTemporaryHome();
});

it('says when the server is not running, and shows it when it is', function () {
    $this->artisan('serve:status')->expectsOutputToContain('The aibus server is not running')->assertExitCode(1);

    startServer();

    $this->artisan('serve:status')->expectsOutputToContain('local')->assertExitCode(0);
    $this->artisan('serve:status --json')->expectsOutputToContain('"running":true')->assertExitCode(0);
});

it('shows times in the zone of this computer', function () {
    startServer(['TZ' => 'UTC']);
    LocalTime::use('Asia/Tokyo');
    $status = serverClient()->call('status');

    expect($status['timezone'])->toBe('UTC');
    $this->artisan('serve:status')->expectsOutputToContain('last run '.Date::parse($status['prune']['last_run'])->setTimezone('Asia/Tokyo')->format('Y-m-d H:i'))->assertExitCode(0);
    expect(BusSyncCommand::describe(['synced_at' => '2026-12-25T20:00:00+00:00', 'bus' => 'team', 'remote' => 'relay', 'where' => 'x', 'pending' => 0, 'error' => null]))
        ->toContain('synced 2026-12-26 05:00:00');
});
