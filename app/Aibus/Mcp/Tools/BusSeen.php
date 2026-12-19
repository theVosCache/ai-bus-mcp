<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_seen')]
#[Description('Moves your seen mark on a bus up to an event (the last_event bus_inbox gave), so those items are no longer new for you.')]
#[IsReadOnly(false)]
class BusSeen extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('seen', $request->only(['bus', 'session', 'event']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->busAndSession($schema),
            'event' => $schema->integer()->description('The event to mark as seen; the latest when left out.'),
        ];
    }
}
