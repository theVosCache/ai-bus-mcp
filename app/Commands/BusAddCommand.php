<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Remote\ConnectLine;
use App\Commands\Concerns\AsksRemoteSettings;
use App\Commands\Concerns\TalksToServer;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;

class BusAddCommand extends Command
{
    use AsksRemoteSettings;
    use TalksToServer;

    protected $signature = 'bus:add
        {name : The bus name}
        {--remote= : Put the bus on a remote with this driver (aibus bus:drivers)}
        {--connect= : A connect line from the remote (the relay shows one), or - to read it from standard input}
        {--set=* : A remote setting as key=value; the others are asked}
        {--secret-stdin : Read secret settings (a token) from standard input, one per line}';

    protected $description = 'Add a bus, local or on a remote';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $driver = $this->option('remote');
        $line = (string) $this->option('connect');
        if (($driver === null || $driver === '') && $line !== '') {
            if ($line === '-') {
                $this->error('Say which remote with --remote when the connect line comes from standard input.');

                return self::FAILURE;
            }
            try {
                $driver = ConnectLine::parse($line)->driver;
            } catch (InvalidArgumentException $exception) {
                $this->error('Nothing was changed. '.$exception->getMessage());

                return self::FAILURE;
            }
        }
        if ($driver === null || $driver === '') {
            if ($this->request('bus.add', ['name' => $name]) === null) {
                return self::FAILURE;
            }
            $this->info("Added bus {$name}.");

            return self::SUCCESS;
        }

        $drivers = $this->request('remote.drivers');
        $wanted = collect((array) ($drivers['drivers'] ?? []))->firstWhere('name', $driver);
        if ($wanted === null) {
            $this->error("'{$driver}' is not a remote driver. Drivers: ".implode(', ', array_column($drivers['drivers'] ?? [], 'name')).'.');

            return self::FAILURE;
        }

        $fromLine = $this->connectSettings($driver, $wanted['settings']);
        if ($fromLine === null) {
            return self::FAILURE;
        }
        $settings = $this->askSettings($wanted['settings'], [...$fromLine, ...$this->givenSettings()], $this->input->isInteractive() && $fromLine === []);
        if ($settings === null) {
            return self::FAILURE;
        }

        $result = $this->request('bus.add', ['name' => $name, 'remote' => $driver, 'settings' => $settings]);
        if ($result === null) {
            return self::FAILURE;
        }

        $this->info("Added bus {$name} on {$driver}.");
        $this->printRemote($result['remote'] + $result);
        $sync = $this->request('bus.sync', ['bus' => $name]);
        foreach ($sync['remotes'] ?? [] as $state) {
            if ($state['bus'] === $name) {
                $line = BusSyncCommand::describe($state);
                $state['error'] !== null ? $this->warn($line) : $this->line($line);
            }
        }

        return self::SUCCESS;
    }
}
