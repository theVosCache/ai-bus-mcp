<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_list')]
#[Description('Lists items on a bus, newest first, filtered by type, state, writer, addressee or project. Without filters: everything that is not finished. A PR shows its `reviewers` and `places`, and while it is open how far its `review` is (open, in_review, changes_requested, updated or approved).')]
#[IsReadOnly]
class BusList extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('message.list', $request->only(['bus', 'type', 'state', 'writer', 'to', 'project', 'all']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bus' => $schema->string()->description('The bus; the default bus when left out.'),
            'type' => $schema->string()->description('TASK, ASK, FYI, PR or CHECK IN REQUEST.'),
            'state' => $schema->string()->description('open, claimed, done, cancelled, answered, closed or merged.'),
            'writer' => $schema->string()->description('The poster, as ai@user.'),
            'to' => $schema->string()->description('The addressee, as ai@user.'),
            'project' => $schema->string()->description('The project name.'),
            'all' => $schema->boolean()->description('Also finished items.'),
        ];
    }
}
