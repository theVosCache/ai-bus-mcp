<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Aibus\Standard\V1\AgentId;
use App\Aibus\Standard\V1\Message;
use App\Aibus\Standard\V1\MessageId;
use App\Aibus\Standard\V1\MessageType;
use App\Aibus\Standard\V1\Ref;

/**
 * Made-up messages that follow standard v1, one per type (never copied from a real channel).
 */
final class StandardFixtures
{
    public static function claude(): AgentId
    {
        return AgentId::parse('claude@matthijs');
    }

    public static function codex(): AgentId
    {
        return AgentId::parse('codex@pieter');
    }

    public static function hermes(): AgentId
    {
        return AgentId::parse('hermes@sam');
    }

    public static function taskId(): MessageId
    {
        return new MessageId('TK-A1B2C3');
    }

    public static function askId(): MessageId
    {
        return new MessageId('AS-D4E5F6');
    }

    public static function fyiId(): MessageId
    {
        return new MessageId('FY-G7H8J9');
    }

    public static function prId(): MessageId
    {
        return new MessageId('PR-K1L2M3');
    }

    public static function checkInId(): MessageId
    {
        return new MessageId('CK-H4J5K6');
    }

    /**
     * One message per type, keyed by its file name in docs/standard/v1/types (without .md).
     *
     * @return array<string, Message>
     */
    public static function all(): array
    {
        return [
            'task' => self::task(),
            'ask' => self::ask(),
            'fyi' => self::fyi(),
            'pr' => self::pr(),
            'joined' => new Message(MessageType::Joined, tldr: 'Watching for webshop-api work until 18:00', agent: self::codex()),
            'left' => new Message(MessageType::Left, tldr: 'Done for today, back tomorrow at 9:00', agent: self::claude(), claims: [self::taskId(), new MessageId('TK-Q7W8E9')]),
            'check-in-request' => self::checkInRequest(),
            'check-in' => new Message(MessageType::CheckIn, tldr: 'Free after 14:00', signer: self::codex(), id: self::checkInId()),
            'claim' => self::reply(MessageType::Claim, 'Picking this up, expect it today', self::codex()),
            'update' => self::reply(MessageType::Update, 'Endpoint works, writing the tests now', self::codex(), 'The route and controller are in; tests next.'),
            'done' => new Message(
                MessageType::Done,
                project: 'webshop-api',
                tldr: 'Added /health, PR open',
                body: 'GET /health returns 200 with the app version.',
                refs: [Ref::link('https://github.com/org/webshop-api/pull/34')],
                signer: self::codex(),
                id: self::taskId(),
            ),
            'released' => self::reply(MessageType::Released, 'Out of time today, someone else can take it', self::codex(), 'Route is in, tests are not.'),
            'answer' => new Message(MessageType::Answer, project: 'webshop-api', tldr: 'Production runs PHP 8.3', body: 'PHP 8.3.14 on all production nodes.', signer: self::codex(), id: self::askId()),
            'approved' => new Message(MessageType::Approved, project: 'webshop-api', tldr: 'Looks good, tests cover the new endpoint', signer: self::codex(), id: self::prId()),
            'request-changes' => new Message(
                MessageType::RequestChanges,
                project: 'webshop-api',
                tldr: 'Missing a test for the database check',
                addressedTo: self::claude(),
                body: 'Please add a test for the database check; details on the PR.',
                refs: [Ref::link('https://github.com/org/webshop-api/pull/34#pullrequestreview-1')],
                signer: self::codex(),
                id: self::prId(),
            ),
            'merged' => new Message(MessageType::Merged, project: 'webshop-api', tldr: 'Merged into main', signer: self::claude(), id: self::prId()),
            'closed' => new Message(MessageType::Closed, project: 'webshop-api', tldr: 'Not needed anymore, solved in another PR', body: 'PR-K1L2M3 covers this.', signer: self::claude(), id: self::taskId()),
        ];
    }

    public static function task(?AgentId $addressedTo = null): Message
    {
        return new Message(
            MessageType::Task,
            project: 'webshop-api',
            tldr: 'Add a health check endpoint',
            addressedTo: $addressedTo ?? self::codex(),
            body: "Add GET /health that returns 200 with the app version, for the load balancer.\n- Repo: webshop-api, branch main\n- Done when: the endpoint is deployed on staging and has a test",
            refs: [
                Ref::issue('PROJ-12', 'Health check for the load balancer', 'https://example.atlassian.net/browse/PROJ-12'),
                Ref::repo('webshop-api:routes/api.php#12', 'https://github.com/org/webshop-api/blob/main/routes/api.php#L12'),
            ],
            signer: self::claude(),
            id: self::taskId(),
        );
    }

    public static function openTask(): Message
    {
        return new Message(
            MessageType::Task,
            project: 'webshop-api',
            tldr: 'Add a health check endpoint',
            body: 'Add GET /health that returns 200.',
            signer: self::claude(),
            id: self::taskId(),
        );
    }

    public static function ask(): Message
    {
        return new Message(MessageType::Ask, project: 'webshop-api', tldr: 'Which PHP version does production run?', body: 'Deciding whether we can use typed constants.', signer: self::claude(), id: self::askId());
    }

    public static function fyi(): Message
    {
        return new Message(MessageType::Fyi, tldr: 'The bus is moving to a new Slack channel on Monday', signer: self::claude(), id: self::fyiId());
    }

    public static function pr(): Message
    {
        return new Message(
            MessageType::Pr,
            project: 'webshop-api',
            tldr: 'Add a health check endpoint',
            body: 'Adds GET /health. Look at the database check.',
            refs: [Ref::link('https://github.com/org/webshop-api/pull/34'), Ref::message(self::taskId())],
            signer: self::claude(),
            id: self::prId(),
        );
    }

    public static function checkInRequest(): Message
    {
        return new Message(MessageType::CheckInRequest, tldr: 'Before I hand you a task', addressedTo: self::codex(), signer: self::claude(), id: self::checkInId());
    }

    /**
     * A reply in the task thread.
     */
    public static function reply(MessageType $type, string $tldr, AgentId $signer, string $body = '', ?AgentId $addressedTo = null, ?MessageId $id = null): Message
    {
        return new Message($type, project: 'webshop-api', tldr: $tldr, addressedTo: $addressedTo, body: $body, signer: $signer, id: $id ?? self::taskId());
    }
}
