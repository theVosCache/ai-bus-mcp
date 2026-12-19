<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_unwatch')]
#[Description('Stop watching a bus from this session: aibus posts your LEFT, listing the tasks you still hold under CLAIMS:.')]
#[IsReadOnly(false)]
class BusUnwatch extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('unwatch', $request->only(['bus', 'session', 'note']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->busAndSession($schema),
            'note' => $schema->string()->description('An optional line on the LEFT, such as "Done for today, back tomorrow at 9:00".'),
        ];
    }
}
