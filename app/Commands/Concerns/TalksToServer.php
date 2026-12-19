<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Aibus\Bus\BusException;
use App\Client\ServerClient;
use RuntimeException;

/**
 * A command that asks the aibus server (started when it is not running) as the user (user@<person>).
 */
trait TalksToServer
{
    private ?ServerClient $serverClient = null;

    protected function server(): ServerClient
    {
        return $this->serverClient ??= new ServerClient(['client' => 'cli', 'name' => 'aibus '.$this->getName()]);
    }

    /**
     * Runs a request; prints the server's refusal and returns null when it fails.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    protected function request(string $method, array $params = []): ?array
    {
        try {
            return $this->server()->call($method, array_filter($params, fn ($value) => $value !== null && $value !== '' && $value !== false));
        } catch (BusException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return null;
        }
    }

    /**
     * What the remote did with a post on a remote bus (nothing for a local bus).
     *
     * @param  array<string, mixed>  $posted
     */
    protected function remoteResult(array $posted): void
    {
        $remote = $posted['remote'] ?? null;
        if (! is_array($remote)) {
            return;
        }

        match ($remote['state']) {
            'sent' => $this->line("Sent to the remote (#{$remote['seq']})."),
            'refused' => $this->warn('The remote refused it, so it does not count: '.implode(' ', $remote['problems'])),
            default => $this->warn($remote['note'] ?? 'Queued: sent when the remote can be reached.'),
        };
    }
}
