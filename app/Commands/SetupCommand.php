<?php

declare(strict_types=1);

namespace App\Commands;

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\Storage\Database;
use App\Aibus\Standard\V1\AgentId;
use App\Client\ServerClient;
use App\Server\Server;
use App\Support\AtomicFile;
use App\Support\Launchd;
use Dotenv\Dotenv;
use Illuminate\Support\Sleep;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;

class SetupCommand extends Command
{
    protected $signature = 'setup
        {--person= : Your name in agent ids (claude@<person>); on a remote: your handle there}
        {--rate-per-hour= : At most this many posts an hour per agent per bus}
        {--retention-days= : Closed items older than this many days are removed}
        {--remote-interval= : How often (seconds) remote buses are synced}
        {--no-restart : Do not restart a running server}';

    protected $description = 'Set up aibus: the data folder, your settings (.env) and the database';

    /**
     * The settings asked, in order: the .env key, the option, the question and the current value's config key.
     */
    private const array SETTINGS = [
        ['AIBUS_PERSON', 'person', 'Your name in agent ids, the <user> in claude@<user> (on a relay: your handle there)', 'aibus.person'],
        ['AIBUS_RATE_PER_HOUR', 'rate-per-hour', 'At most this many posts an hour per agent per bus', 'aibus.rate_per_hour'],
        ['AIBUS_RETENTION_DAYS', 'retention-days', 'Remove closed items after this many days', 'aibus.retention_days'],
        ['AIBUS_REMOTE_INTERVAL', 'remote-interval', 'Sync buses on a remote every this many seconds', 'aibus.remote_interval'],
    ];

    public function handle(): int
    {
        $home = (string) config('aibus.home');
        if (! is_dir($home)) {
            mkdir($home, 0700, true);
            $this->info("Created the data folder {$home}.");
        } else {
            $this->line("Data folder: {$home}");
        }

        $envFile = (string) (config('aibus.env_file', app()->environmentFilePath()));
        $existing = is_file($envFile) ? (string) file_get_contents($envFile) : '';
        $current = Dotenv::parse($existing);

        $values = [];
        foreach (self::SETTINGS as [$key, $option, $question, $config]) {
            $default = (string) ($current[$key] ?? config($config));
            $value = $this->option($option) ?? ($this->input->isInteractive() ? $this->ask($question, $default) : $default);
            $value = strtolower(trim((string) $value));
            $problem = $this->problem($key, $value);
            if ($problem !== null) {
                $this->error($problem);

                return self::FAILURE;
            }
            $values[$key] = $value;
        }

        AtomicFile::write($envFile, $this->envWith($existing, $values), 0600);
        $this->info("Saved the settings in {$envFile}.");

        $exported = getenv('AIBUS_PERSON');
        if (is_string($exported) && $exported !== '' && strtolower($exported) !== $values['AIBUS_PERSON']) {
            $this->warn("AIBUS_PERSON is also set in your shell ({$exported}); that one wins until you remove it.");
        }

        return $this->prepareServer() ? self::SUCCESS : self::FAILURE;
    }

    private function problem(string $key, string $value): ?string
    {
        if ($key === 'AIBUS_PERSON') {
            return AgentId::tryParse("claude@{$value}") === null || $value === AgentId::PERSON
                ? "'{$value}' cannot be the <user> in an agent id: lowercase letters, digits and -, such as matthijs."
                : null;
        }

        return ctype_digit($value) && (int) $value > 0 ? null : "{$key} must be a whole number above 0, not '{$value}'.";
    }

    /**
     * The .env text with these keys set: an existing line is replaced (a commented-out one too), a missing key is
     * added. Everything else stays as it was.
     *
     * @param  array<string, string>  $values
     */
    private function envWith(string $existing, array $values): string
    {
        $lines = $existing === '' ? [] : (preg_split('/\R/', rtrim($existing, "\r\n")) ?: []);
        foreach ($values as $key => $value) {
            $line = "{$key}={$value}";
            $found = false;
            foreach ($lines as $index => $existingLine) {
                if (preg_match('/^\s*(#\s*)?'.preg_quote($key, '/').'\s*=/', $existingLine) === 1) {
                    $lines[$index] = $line;
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * The server reads the settings when it starts and brings the database up to date then (it is the only process
     * that opens it). So: restart a running server, or start one.
     */
    private function prepareServer(): bool
    {
        $running = $this->client(autostart: false);
        try {
            $running->call('status');
            $isRunning = true;
        } catch (BusException|RuntimeException) {
            $isRunning = false;
        }

        if ($isRunning) {
            if ($this->option('no-restart') || ! $this->confirm('The aibus server runs with the old settings. Restart it now? Agents reconnect by themselves.', true)) {
                $this->line('The server keeps the old settings until it restarts (aibus serve:stop, or S in aibus tui).');

                return true;
            }
            try {
                $running->call('server.stop');
            } catch (BusException|RuntimeException) {
                // It stopped already.
            }
            $this->waitFor(fn () => ! file_exists(Server::socketPath()), 5);
        }

        if (! is_file(Launchd::plistPath())) {
            // The flag is saved only when setup succeeded; the server this run starts may already run.
            ServerClient::startServer(['AIBUS_SETUP_EXECUTED' => 'true']);
        }
        if (! $this->waitFor(fn () => file_exists(Server::socketPath()), 10)) {
            $this->error('The aibus server did not start. Try `aibus serve:start` to see why.');

            return false;
        }

        try {
            $status = $this->client(autostart: false)->call('status');
        } catch (BusException|RuntimeException $exception) {
            $this->error('The aibus server does not answer: '.$exception->getMessage());

            return false;
        }

        $this->info("The aibus server runs (pid {$status['pid']}) and the database is ready (schema step {$status['schema']} of ".Database::latestStep().').');

        $envFile = (string) (config('aibus.env_file', app()->environmentFilePath()));
        AtomicFile::write($envFile, $this->envWith(is_file($envFile) ? (string) file_get_contents($envFile) : '', ['AIBUS_SETUP_EXECUTED' => 'true']), 0600);
        config(['aibus.setup_executed' => true]);
        $this->info('aibus is set up.');
        $this->newLine();
        $this->line('Next:');
        $this->line('  aibus skill:install                     teach your AIs how to use the bus');
        $this->line('  claude mcp add --scope user aibus -- aibus mcp:start bus');
        $this->line('  codex mcp add aibus -- aibus mcp:start bus');
        $this->line('  aibus bus:add <name> --remote=relay     a bus shared through the relay (or Enter on a bus in aibus tui)');

        return true;
    }

    private function client(bool $autostart): ServerClient
    {
        return new ServerClient(['client' => 'cli', 'name' => 'aibus setup'], autostart: $autostart);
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
