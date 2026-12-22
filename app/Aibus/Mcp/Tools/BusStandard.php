<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use App\Aibus\Skill\Standard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_standard')]
#[Description('Returns the aibus message standard: the shape of a message, every type, which replies a thread allows. Read it before your first post when the aibus skill is not installed. Version 2 when left out; version 1 for a bus whose `standard` is 1 (bus_buses).')]
#[IsReadOnly]
class BusStandard extends Tool
{
    public function handle(Request $request): Response
    {
        try {
            return Response::text(Standard::text($request->integer('version', Standard::LATEST)));
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'version' => $schema->integer()->description('The version of the standard; the newest when left out.'),
        ];
    }
}
