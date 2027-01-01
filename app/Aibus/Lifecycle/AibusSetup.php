<?php

declare(strict_types=1);

namespace App\Aibus\Lifecycle;

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\Storage\Database;
use App\Aibus\Client\BusClient;
use App\Aibus\Server\AibusService;
use App\Aibus\Tui\TuiSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use RuntimeException;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Common\Setup\Setting;
use TheVosCache\McpSuite\Common\Setup\SetupDefinition;

/**
 * What `aibus setup` asks (the person, how long closed items stay and how often remotes sync) and does afterwards: the server reads the settings when it
 * starts and brings the database up to date then (it is the only process that opens it), so a running server is
 * restarted and a stopped one started.
 */
final class AibusSetup implements SetupDefinition
{
    public function settings(): array
    {
        return [
            new Setting(
                'AIBUS_PERSON',
                'person',
                'Your name in agent ids, the <user> in claude@<user> (on a relay: your handle there)',
                default: (string) config('aibus.person'),
                check: fn (string $value): ?string => AgentId::tryParse("claude@{$value}") === null || $value === AgentId::PERSON
                    ? "'{$value}' cannot be the <user> in an agent id: lowercase letters, digits and -, such as matthijs."
                    : null,
                lowercase: true,
            ),
            $this->number('AIBUS_RETENTION_DAYS', 'retention-days', 'Remove closed items after this many days', 'aibus.retention_days'),
            $this->number('AIBUS_REMOTE_INTERVAL', 'remote-interval', 'Sync buses on a remote every this many seconds', 'aibus.remote_interval'),
        ];
    }

    public function afterSetup(Command $command): bool
    {
        $exported = getenv('AIBUS_PERSON');
        $saved = strtolower((string) ($command->option('person') ?? config('aibus.person')));
        if (is_string($exported) && $exported !== '' && strtolower($exported) !== $saved) {
            $command->warn("AIBUS_PERSON is also set in your shell ({$exported}); that one wins until you remove it.");
        }

        // Before the server makes the database: that is how it knows who starts with aibus now.
        TuiSettings::startWithCards();

        if (! $this->prepareServer($command)) {
            return false;
        }

        $command->newLine();
        $command->line('Next:');
        $command->line('  aibus skill:install                     teach your AIs how to use the bus');
        $command->line('  claude mcp add --scope user aibus -- aibus mcp:start bus');
        $command->line('  codex mcp add aibus -- aibus mcp:start bus');
        $command->line('  aibus bus:add <name> --remote=relay     a bus shared through the relay (or Enter on a bus in aibus tui)');

        return true;
    }

    /**
     * The MCP process (its tools say aibus is not set up; nothing may be printed on its stdout), reading the skill and
     * the standard, and removing a launchd agent change no data.
     */
    public function allowedBeforeSetup(): array
    {
        return ['mcp:start', 'mcp:inspector', 'skill:show', 'skill:standard', 'service:uninstall'];
    }

    private function number(string $key, string $option, string $question, string $config): Setting
    {
        return new Setting(
            $key,
            $option,
            $question,
            default: (string) config($config),
            check: fn (string $value): ?string => ctype_digit($value) && (int) $value > 0 ? null : "{$key} must be a whole number above 0, not '{$value}'.",
        );
    }

    private function prepareServer(Command $command): bool
    {
        $running = $this->client(autostart: false);
        try {
            $running->call('status');
            $isRunning = true;
        } catch (BusException|RuntimeException) {
            $isRunning = false;
        }

        if ($isRunning) {
            if (! $command->confirm('The aibus server runs with the old settings. Restart it now? Agents reconnect by themselves.', true)) {
                $command->line('The server keeps the old settings until it restarts (aibus serve:stop, or S in aibus tui).');

                return true;
            }
            try {
                $running->call('server.stop');
            } catch (BusException|RuntimeException) {
                // It stopped already.
            }
            $this->waitFor(fn (): bool => ! file_exists(AibusService::socketFile()), 5);
        }

        if (! is_file(AibusService::launchAgentPlist())) {
            // The flag is saved only when setup succeeded; the server this run starts may already run.
            BusClient::startServer(['AIBUS_SETUP_EXECUTED' => 'true']);
        }
        if (! $this->waitFor(fn (): bool => file_exists(AibusService::socketFile()), 10)) {
            $command->error('The aibus server did not start. Try `aibus serve:start` to see why.');

            return false;
        }

        try {
            $status = $this->client(autostart: false)->call('status');
        } catch (BusException|RuntimeException $exception) {
            $command->error('The aibus server does not answer: '.$exception->getMessage());

            return false;
        }
        $command->info("The aibus server runs (pid {$status['pid']}) and the database is ready (schema step {$status['schema']} of ".Database::latestStep().').');

        return true;
    }

    private function client(bool $autostart): BusClient
    {
        return new BusClient(['client' => 'cli', 'name' => 'aibus setup'], autostart: $autostart);
    }

    /**
     * @param  callable(): bool  $done
     */
    private function waitFor(callable $done, float $seconds): bool
    {
        $until = microtime(true) + $seconds;
        while (! $done()) {
            if (microtime(true) > $until) {
                return false;
            }
            Sleep::usleep(100_000);
        }

        return true;
    }
}
