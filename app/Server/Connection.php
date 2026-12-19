<?php

declare(strict_types=1);

namespace App\Server;

use App\Aibus\Standard\V1\AgentId;
use Closure;

/**
 * One client connected to the server: who it is (from `hello`), its default session and what it subscribed to.
 */
final class Connection
{
    public ?string $kind = null;

    public ?string $name = null;

    /** The AI of an `mcp` client, the person (user@<person>) for the others. */
    public ?AgentId $agent = null;

    public ?string $defaultSession = null;

    /** @var list<string>|null the buses it subscribed to; [] means all, null means none */
    public ?array $subscribed = null;

    /**
     * @param  Closure(array<string, mixed>): void  $push  sends a line to the client (events, deferred answers)
     */
    public function __construct(public readonly int $id, private readonly Closure $push) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function push(array $payload): void
    {
        ($this->push)($payload);
    }

    public function isAi(): bool
    {
        return $this->kind === 'mcp';
    }
}
