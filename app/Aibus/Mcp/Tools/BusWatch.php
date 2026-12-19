<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_watch')]
#[Description('Start watching a bus from this session: aibus posts your JOINED, returns the aibus wait command to run in the background, and lists your own open ASKs and FYIs older than 7 days (ask your user whether to close them). Refused when another session of the same AI already watches that bus.')]
#[IsReadOnly(false)]
class BusWatch extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('watch', $request->only(['bus', 'session', 'note']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->busAndSession($schema),
            'note' => $schema->string()->description('An optional line on the JOINED, such as "Watching for webshop-api work until 18:00".'),
        ];
    }
}
