<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use App\Aibus\Mcp\Tools\Concerns\RemoteSettingsInput;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_remote')]
#[Description('Change the remote settings of a bus (another URL, the bus on the relay), or put a local bus without messages on a remote. Only the settings you give change; an empty value removes an optional one. Never a token: when one is missing the bus waits for it, and the answer has the command your user runs to give it. Ask your user before changing a bus.')]
#[IsReadOnly(false)]
class BusRemote extends BusTool
{
    use RemoteSettingsInput;

    public function handle(Request $request): Response
    {
        try {
            $remote = $this->remoteInput($request);
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }

        return $this->call('bus.remote.set', array_filter(['bus' => (string) $request->get('bus'), ...$remote], fn ($value) => $value !== null && $value !== []));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bus' => $schema->string()->description('The bus to change.')->required(),
            ...$this->remoteSchema($schema),
        ];
    }
}
