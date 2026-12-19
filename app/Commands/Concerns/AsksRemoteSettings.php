<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Aibus\Remote\ConnectLine;
use InvalidArgumentException;

/**
 * Asks a remote driver's settings for a bus: `--set=key=value` first, then the rest asked (secrets without showing
 * them, or read from standard input with --secret-stdin).
 */
trait AsksRemoteSettings
{
    /**
     * @param  list<array{key: string, label?: string, description: string, required: bool, secret: bool}>  $wanted  the driver's settings to fill
     * @param  array<string, string>  $given
     * @return array<string, string>|null null when a required setting stays empty
     */
    protected function askSettings(array $wanted, array $given, bool $optionalToo): ?array
    {
        $settings = $given;
        foreach ($wanted as $setting) {
            if (array_key_exists($setting['key'], $settings) || (! $setting['required'] && ! $optionalToo)) {
                continue;
            }
            $question = ($setting['label'] ?? ucfirst($setting['key'])).': '.$setting['description'].($setting['required'] ? '' : ' (optional)');
            $value = match (true) {
                $setting['secret'] && $this->option('secret-stdin') => trim((string) fgets(STDIN)),
                $setting['secret'] => (string) $this->secret($question),
                $this->input->isInteractive() => (string) $this->ask($question),
                default => '',
            };
            if (trim($value) === '') {
                if ($setting['required']) {
                    $this->error("Nothing was changed: '{$setting['key']}' is needed.");

                    return null;
                }

                continue;
            }
            $settings[$setting['key']] = trim($value);
        }

        return $settings;
    }

    /**
     * @return array<string, string>
     */
    protected function givenSettings(): array
    {
        $settings = [];
        foreach ((array) $this->option('set') as $pair) {
            [$key, $value] = array_pad(explode('=', (string) $pair, 2), 2, '');
            $settings[trim($key)] = $value;
        }

        return $settings;
    }

    /**
     * The settings of `--connect`: a connect line, or `-` to read it from standard input (so the token stays out of
     * the shell history). `--set` goes over what the line has.
     *
     * @param  list<array{key: string}>  $fields  the driver's settings
     * @return array<string, string>|null null when the line is not right (the error is printed)
     */
    protected function connectSettings(string $driver, array $fields): ?array
    {
        $line = (string) $this->option('connect');
        if ($line === '') {
            return [];
        }
        if ($line === '-') {
            $line = (string) fgets(STDIN);
        }
        try {
            return ConnectLine::parse($line)->settingsFor($driver, $fields);
        } catch (InvalidArgumentException $exception) {
            $this->error('Nothing was changed. '.$exception->getMessage());

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function printRemote(array $result): void
    {
        $this->line("Remote: {$result['driver']} · {$result['where']}");
        foreach ($result['settings'] as $key => $value) {
            $this->line("  {$key}: {$value}");
        }
        if ($result['handle'] !== '') {
            $this->info("The remote knows these credentials as {$result['name']} ({$result['handle']}): writers on this bus are <ai>@{$result['handle']}.");
        }
        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }
    }
}
