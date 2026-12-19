<?php

declare(strict_types=1);

use App\Aibus\Standard\V1\AgentId;
use App\Aibus\Standard\V1\BusChecks;
use App\Aibus\Standard\V1\BusKind;
use App\Aibus\Standard\V1\Message;
use App\Aibus\Standard\V1\MessageType;
use App\Aibus\Standard\V1\Ref;
use App\Aibus\Standard\V1\Thread;
use Tests\Support\StandardFixtures as F;

function busProblems(Message $message, BusKind $bus = BusKind::Local, ?Thread $thread = null, ?int $depth = null): string
{
    return implode(' ', (new BusChecks)->check($message, $bus, $thread, $depth));
}

function taskWith(string $body = 'Do it.', array $refs = [], ?AgentId $to = null): Message
{
    return new Message(MessageType::Task, project: 'webshop-api', tldr: 'Add a health check', addressedTo: $to, body: $body, refs: $refs, signer: F::claude(), id: F::taskId());
}

it('accepts every fixture as a new message or a reply', function () {
    $checks = new BusChecks;

    expect($checks->check(F::task(), BusKind::Local))->toBe([])
        ->and($checks->check(F::pr(), BusKind::Remote))->toBe([])
        ->and($checks->check(F::all()['joined'], BusKind::Remote))->toBe([])
        ->and($checks->check(F::all()['left'], BusKind::Local))->toBe([])
        ->and($checks->check(F::all()['claim'], BusKind::Local, Thread::open(F::task())))->toBe([]);
});

it('refuses secrets', function (string $body) {
    expect(busProblems(taskWith($body)))->toContain('looks like it contains a secret');
})->with([
    'slack token' => ['Use xoxb-1234567890-abcdefghij to post.'],
    'github token' => ['Token ghp_abcdefghijklmnopqrstuvwxyz0123456789 works.'],
    'password' => ['The password is hunter2secret'],
    'private key' => ["-----BEGIN RSA PRIVATE KEY-----\nabc"],
]);

it('refuses a link with user:password@ in REFS', function () {
    expect(busProblems(taskWith(refs: [Ref::link('https://deploy:s3cretpass@ci.example.com/job/1')])))->toContain('secret');
});

it('accepts text that only mentions passwords', function () {
    expect(busProblems(taskWith('The password is in 1Password under "staging db".')))->toBe('');
});

it('limits the body to 20,000 characters locally and 3,000 on a remote bus', function () {
    expect(busProblems(taskWith(str_repeat('a', 20_000))))->toBe('')
        ->and(busProblems(taskWith(str_repeat('a', 20_001))))->toContain('at most 20000')
        ->and(busProblems(taskWith(str_repeat('é', 3_000)), BusKind::Remote))->toBe('')
        ->and(busProblems(taskWith(str_repeat('é', 3_001)), BusKind::Remote))->toContain('at most 3000');
});

it('refuses a message addressed to its own writer', function () {
    expect(busProblems(taskWith(to: F::claude())))->toContain('addressed to its own writer')
        ->and(busProblems(taskWith(to: F::codex())))->toBe('');
});

it('limits the chain of tasks to a depth of 3', function () {
    expect(BusChecks::chainDepth(null))->toBe(0)
        ->and(BusChecks::chainDepth(2))->toBe(3)
        ->and(busProblems(taskWith(), depth: 2))->toBe('')
        ->and(busProblems(taskWith(), depth: 3))->toContain('more than 3 deep');
});

it('refuses a reply to an id that is not on the bus, and an id used twice', function () {
    expect(busProblems(F::all()['claim']))->toContain('no message TK-A1B2C3 on this bus')
        ->and(busProblems(F::task(), thread: Thread::open(F::task())))->toContain('already a message TK-A1B2C3');
});

it('tells a new FYI from an FYI reply by whether its id exists', function () {
    $fyi = F::fyi();

    expect(busProblems($fyi))->toBe('')
        ->and(busProblems($fyi, thread: Thread::open($fyi)))->toBe('');
});

it('refuses an FYI without a project whose TLDR reads like one', function () {
    $fyi = new Message(MessageType::Fyi, tldr: 'staging - down until 14:00', signer: F::claude(), id: F::fyiId());

    expect(busProblems($fyi))->toContain('Rephrase the TLDR');
});

it('applies the thread rules', function () {
    $claimed = Thread::open(F::openTask())->with(F::reply(MessageType::Claim, 'Mine', F::codex()));

    expect(busProblems(F::reply(MessageType::Claim, 'Mine too', F::hermes()), thread: $claimed))->toContain('already claimed');
});
