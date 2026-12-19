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

#[Name('bus_add')]
#[Description('Add a bus: local, or on a remote (remote, settings or a connect line without a token). A token never goes through you: a remote bus then waits for its credentials, and the answer has the command your user runs to give them. Ask your user before adding a bus.')]
#[IsReadOnly(false)]
class BusAdd extends BusTool
{
    use RemoteSettingsInput;

    public function handle(Request $request): Response
    {
        try {
            $remote = $this->remoteInput($request);
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }

        return $this->call('bus.add', array_filter(['name' => (string) $request->get('name'), ...$remote], fn ($value) => $value !== null && $value !== []));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The bus name: lowercase letters, digits and -.')->required(),
            ...$this->remoteSchema($schema),
        ];
    }
}
