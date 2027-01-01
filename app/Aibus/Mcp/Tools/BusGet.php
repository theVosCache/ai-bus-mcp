<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_get')]
#[Description('One item with its whole thread: every message as text, oldest first, and its state. A PR says how many `reviewers` it asks for and who holds the `places`, and while it is open how far the `review` is (`status`, how many `approved`, and a `label` for people); its state stays open until it is merged or closed. A message with `problems` breaks the standard and does not count.')]
#[IsReadOnly]
class BusGet extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('message.get', $request->only(['bus', 'id']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bus' => $schema->string()->description('The bus; the default bus when left out.'),
            'id' => $schema->string()->description('The id of the opening message, such as TK-A1B2C3.')->required(),
        ];
    }
}
