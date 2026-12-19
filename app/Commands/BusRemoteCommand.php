<?php

declare(strict_types=1);

namespace App\Commands;

use App\Commands\Concerns\AsksRemoteSettings;
use App\Commands\Concerns\TalksToServer;
use LaravelZero\Framework\Commands\Command;

class BusRemoteCommand extends Command
{
    use AsksRemoteSettings;
    use TalksToServer;

    protected $signature = 'bus:remote
        {name : The bus}
        {--connect= : Change the settings a connect line from the remote has, or - to read it from standard input}
        {--set=* : Change a setting, key=value (an empty value removes an optional one)}
        {--change=* : Ask a setting again, such as --change=token (asked without showing it when it is secret)}
        {--secret-stdin : Read secret settings from standard input, one per line}';

    protected $description = 'Show and check a bus\'s remote, or change its settings';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $changes = $this->givenSettings();

        if ((string) $this->option('connect') !== '') {
            $bus = collect((array) ($this->request('bus.list')['buses'] ?? []))->firstWhere('name', $name);
            $driver = collect((array) ($this->request('remote.drivers')['drivers'] ?? []))->firstWhere('name', $bus['remote'] ?? null);
            if ($driver === null) {
                $this->error("'{$name}' is not a bus on a remote.");

                return self::FAILURE;
            }
            $fromLine = $this->connectSettings($driver['name'], $driver['settings']);
            if ($fromLine === null) {
                return self::FAILURE;
            }
            $changes = [...$fromLine, ...$changes];
        }

        if ($this->option('change') !== []) {
            $drivers = $this->request('remote.drivers');
            $bus = collect((array) ($this->request('bus.list')['buses'] ?? []))->firstWhere('name', $name);
            $driver = collect((array) ($drivers['drivers'] ?? []))->firstWhere('name', $bus['remote'] ?? null);
            if ($driver === null) {
                $this->error("'{$name}' is not a bus on a remote.");

                return self::FAILURE;
            }
            /** @var list<array{key: string, label?: string, description: string, required: bool, secret: bool}> $wanted */
            $wanted = array_values(array_filter($driver['settings'], fn ($setting) => in_array($setting['key'], (array) $this->option('change'), true)));
            $changes = $this->askSettings(array_map(fn ($setting) => [...$setting, 'required' => true], $wanted), $changes, true);
            if ($changes === null) {
                return self::FAILURE;
            }
        }

        $result = $changes === []
            ? $this->request('bus.remote', ['name' => $name, 'bus' => $name])
            : $this->request('bus.remote.set', ['bus' => $name, 'settings' => $changes]);
        if ($result === null) {
            return self::FAILURE;
        }

        if ($changes !== []) {
            $this->info("Changed the remote of {$name}.");
        }
        $this->printRemote($result);
        $this->line(BusSyncCommand::describe($result['sync']));

        return $result['warnings'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
