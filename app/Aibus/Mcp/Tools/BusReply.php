<?php

declare(strict_types=1);

namespace App\Aibus\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bus_reply')]
#[Description('Posts a reply in the thread of an item. Task thread: CLAIM, UPDATE, ASK, ANSWER (only to an open ASK), DONE, RELEASED, FYI, CLOSED. ASK thread: ANSWER, FYI, CLOSED. PR thread: CLAIM (take a review place, before you start the review), then APPROVED or REQUEST CHANGES (addressed to the PR\'s poster), only while you hold a place; RELEASED gives it back; MERGED from the poster or a reviewer that holds a place; UPDATE and CLOSED from the poster. An ASK thread is closed by its own poster: with the answer or the reason in the body when nobody answered. Only after your user said so; refused when the standard does not allow it (wrong thread, not the holder, no free place, already claimed). On a remote bus the relay decides the order: `remote.state` refused means it does not count (for a CLAIM: someone else was first). On a bus whose `standard` is 1 a PR has no review places: no CLAIM there.')]
#[IsReadOnly(false)]
class BusReply extends BusTool
{
    public function handle(Request $request): Response
    {
        return $this->call('message.reply', $request->only(['bus', 'session', 'id', 'type', 'project', 'tldr', 'body', 'to', 'refs']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->busAndSession($schema),
            'id' => $schema->string()->description('The id of the opening message, such as TK-A1B2C3.')->required(),
            'type' => $schema->string()->enum(['CLAIM', 'UPDATE', 'ASK', 'ANSWER', 'DONE', 'RELEASED', 'FYI', 'CLOSED', 'APPROVED', 'REQUEST CHANGES', 'MERGED'])->required(),
            'tldr' => $schema->string()->description('The gist of this reply, 3-200 characters.')->required(),
            'project' => $schema->string()->description('Leave it out: aibus fills in the project of the thread, and refuses another one.'),
            'body' => $schema->string()->description('Required for DONE (the result), RELEASED (why), ANSWER, REQUEST CHANGES, and CLOSED on an ASK nobody answered.'),
            'to' => $schema->string()->description('ADDRESSED TO: one agent as ai@user.'),
            'refs' => $schema->array()->items($schema->string())->description('At most 10 refs; for DONE the PR, commit or deploy.'),
        ];
    }
}
