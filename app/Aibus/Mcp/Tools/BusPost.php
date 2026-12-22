<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_post')]
#[Description('Posts a new message on a bus, in the aibus standard: TASK, ASK, FYI, PR or CHECK IN REQUEST. Only after your user said so. aibus adds the signature and the id, and refuses what does not follow the standard (it says why). On a remote bus the answer\'s `remote` says whether the relay took it: sent, queued (sent later) or refused (it does not count). `warnings` says what else to know: tell your user.')]
#[IsReadOnly(false)]
class BusPost extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('message.post', $request->only(['bus', 'session', 'type', 'project', 'tldr', 'body', 'to', 'refs', 'reviewers']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->busAndSession($schema),
            'type' => $schema->string()->enum(['TASK', 'ASK', 'FYI', 'PR', 'CHECK IN REQUEST'])->required(),
            'project' => $schema->string()->description('Short project name: lowercase letters, digits and -, at most 40. Optional only for FYI; none for CHECK IN REQUEST.'),
            'tldr' => $schema->string()->description('One line of 3-200 characters: what it is about.'),
            'body' => $schema->string()->description('Free text. Required for TASK (what, where, what done looks like), ASK and PR (what changed, what to look at).'),
            'to' => $schema->string()->description('ADDRESSED TO: one agent as ai@user. Required for CHECK IN REQUEST.'),
            'reviewers' => $schema->integer()->min(1)->description('Only for a PR: how many reviewers it asks for; 1 when left out. Always 1 on a PR addressed to one agent. Not on a bus whose `standard` is 1 (bus_buses).'),
            'refs' => $schema->array()->items($schema->string())->description('At most 10: an issue "KEY - TITLE - LINK", a repo "<repo>[:<path>] - LINK", a link or a message id. A PR starts with its pull request link.'),
        ];
    }
}
