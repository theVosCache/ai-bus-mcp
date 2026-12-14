<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Bus\BusException;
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
}
