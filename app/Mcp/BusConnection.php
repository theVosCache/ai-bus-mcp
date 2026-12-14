<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Bus\BusException;
use App\Client\ServerClient;

/**
 * The MCP process's one connection to the aibus server, opened on the first bus tool call. Which AI it is comes from the
 * MCP client's name (config aibus.clients); an unknown client is refused.
 */
class BusConnection
{
    private ?string $clientName = null;

    private ?ServerClient $client = null;

    public function setClientName(?string $name): void
    {
        $this->clientName = $name;
    }

    public function ai(): string
    {
        $clients = (array) config('aibus.clients');
        $name = $this->clientName ?? '';

        return $clients[$name] ?? throw new BusException('refused', "aibus does not know the MCP client '{$name}', so it cannot tell which AI this is. Add it to config aibus.clients (for example '{$name}' => 'claude').");
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = [], float $timeout = 15.0): array
    {
        $this->client ??= new ServerClient(['client' => 'mcp', 'name' => $this->clientName ?? 'mcp', 'ai' => $this->ai()]);

        return $this->client->call($method, array_filter($params, fn ($value) => $value !== null && $value !== ''), $timeout);
    }

    /**
     * @return array<string, mixed>
     */
    public function hello(): array
    {
        $this->client ??= new ServerClient(['client' => 'mcp', 'name' => $this->clientName ?? 'mcp', 'ai' => $this->ai()]);

        return $this->client->hello();
    }
}
