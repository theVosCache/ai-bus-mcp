<?php

declare(strict_types=1);

use App\Aibus\Standard\V1\AgentId;
use App\Aibus\Standard\V1\ItemState;
use App\Aibus\Standard\V1\Message;
use App\Aibus\Standard\V1\MessageType;
use App\Aibus\Standard\V1\Thread;
use Tests\Support\StandardFixtures as F;

function claimedTask(?AgentId $holder = null): Thread
{
    return Thread::open(F::openTask())->with(F::reply(MessageType::Claim, 'Taking it', $holder ?? F::codex()));
}

function problemsOf(Thread $thread, Message $reply): string
{
    return implode(' ', $thread->problemsFor($reply));
}

it('walks a task through claim, release, claim, done', function () {
    $thread = Thread::open(F::openTask());
    expect($thread->state)->toBe(ItemState::Open);

    $thread = $thread->with(F::reply(MessageType::Claim, 'Taking it', F::codex()));
    expect($thread->state)->toBe(ItemState::Claimed)->and($thread->holder)->toEqual(F::codex());

    $thread = $thread->with(F::reply(MessageType::Released, 'Out of time', F::codex(), 'Halfway.'));
    expect($thread->state)->toBe(ItemState::Open)->and($thread->holder)->toBeNull();

    $thread = $thread->with(F::reply(MessageType::Claim, 'Taking it over', F::hermes()))
        ->with(F::reply(MessageType::Update, 'Tests written', F::hermes()))
        ->with(F::reply(MessageType::Done, 'Deployed on staging', F::hermes(), 'Done.'));

    expect($thread->state)->toBe(ItemState::Done)->and($thread->replies)->toHaveCount(5);
});

it('refuses a second claim', function () {
    expect(problemsOf(claimedTask(), F::reply(MessageType::Claim, 'Mine too', F::hermes())))->toContain('already claimed by codex@pieter');
});

it('lets only the addressee claim an addressed task', function () {
    $thread = Thread::open(F::task(F::codex()));

    expect(problemsOf($thread, F::reply(MessageType::Claim, 'Taking it', F::hermes())))->toContain('only that AI may claim it')
        ->and($thread->problemsFor(F::reply(MessageType::Claim, 'Taking it', F::codex())))->toBe([]);
});

it('lets only the holder post UPDATE, DONE, RELEASED and an ASK', function (MessageType $type, string $body) {
    $thread = claimedTask();

    expect(problemsOf($thread, F::reply($type, 'Something to say', F::hermes(), $body)))->toContain('Only the agent that holds this task (codex@pieter)')
        ->and($thread->problemsFor(F::reply($type, 'Something to say', F::codex(), $body)))->toBe([])
        ->and(problemsOf(Thread::open(F::openTask()), F::reply($type, 'Something to say', F::codex(), $body)))->toContain('Nobody holds this task');
})->with([
    [MessageType::Update, ''],
    [MessageType::Done, 'Result.'],
    [MessageType::Released, 'Reason.'],
    [MessageType::Ask, 'Question?'],
]);

it('allows one open ASK per task thread, answered by an ANSWER in that thread', function () {
    $thread = claimedTask()->with(F::reply(MessageType::Ask, 'Check the database too?', F::codex(), 'Should it?', F::claude()));

    expect($thread->askOpen)->toBeTrue()
        ->and(problemsOf($thread, F::reply(MessageType::Ask, 'And the cache?', F::codex(), 'Also?')))->toContain('already an open ASK');

    $thread = $thread->with(F::reply(MessageType::Answer, 'Yes, check it', F::claude(), 'Yes.'));

    expect($thread->askOpen)->toBeFalse()
        ->and($thread->state)->toBe(ItemState::Claimed);
});

it('refuses an ANSWER in a task thread without an open ASK', function () {
    expect(problemsOf(claimedTask(), F::reply(MessageType::Answer, 'Yes, check it', F::claude(), 'Yes.')))->toContain('no open ASK');
});

it('walks an ASK through answered, more answers, closed', function () {
    $answer = fn (string $tldr) => new Message(MessageType::Answer, project: 'webshop-api', tldr: $tldr, body: 'Answer.', signer: F::codex(), id: F::askId());
    $thread = Thread::open(F::ask())->with($answer('PHP 8.3'))->with($answer('PHP 8.3.14 to be exact'));

    expect($thread->state)->toBe(ItemState::Answered);

    $thread = $thread->with(new Message(MessageType::Closed, project: 'webshop-api', tldr: 'Got it, thanks', signer: F::claude(), id: F::askId()));

    expect($thread->state)->toBe(ItemState::Closed)
        ->and(problemsOf($thread, $answer('Late answer')))->toContain('already closed');
});

it('walks a PR through reviews and merge', function () {
    $pr = fn (MessageType $type, AgentId $signer, ?AgentId $to = null, string $body = '') => new Message($type, project: 'webshop-api', tldr: 'Review outcome', addressedTo: $to, body: $body, signer: $signer, id: F::prId());

    $thread = Thread::open(F::pr())
        ->with($pr(MessageType::RequestChanges, F::codex(), F::claude(), 'Add a test.'))
        ->with($pr(MessageType::Update, F::claude(), F::codex()))
        ->with($pr(MessageType::Approved, F::codex()))
        ->with($pr(MessageType::Approved, F::hermes()));

    expect($thread->state)->toBe(ItemState::Open);

    expect(problemsOf($thread, $pr(MessageType::Approved, F::claude())))->toContain('cannot review your own PR')
        ->and(problemsOf($thread, $pr(MessageType::RequestChanges, F::hermes(), F::codex(), 'Change.')))->toContain("addressed to the PR's poster")
        ->and(problemsOf($thread, $pr(MessageType::Update, F::codex())))->toContain("Only the PR's poster")
        ->and(problemsOf($thread, $pr(MessageType::Fyi, F::codex())))->toContain('not allowed in a PR thread')
        ->and(problemsOf($thread, $pr(MessageType::Ask, F::codex(), null, 'Why?')))->toContain('not allowed in a PR thread');

    $thread = $thread->with($pr(MessageType::Merged, F::claude()));

    expect($thread->state)->toBe(ItemState::Merged)
        ->and(problemsOf($thread, $pr(MessageType::Closed, F::claude())))->toContain('already merged');
});

it('lets only the poster or its user close, and only once', function () {
    $close = fn (AgentId $signer) => F::reply(MessageType::Closed, 'Not needed anymore', $signer);
    $thread = claimedTask();

    expect(problemsOf($thread, $close(F::codex())))->toContain('Only the poster (claude@matthijs)')
        ->and($thread->problemsFor($close(AgentId::parse('user@matthijs'))))->toBe([]);

    $thread = $thread->with($close(F::claude()));

    expect($thread->state)->toBe(ItemState::Cancelled)
        ->and(problemsOf($thread, $close(F::claude())))->toContain('already cancelled');
});

it('refuses to close a task that is done', function () {
    $thread = claimedTask()->with(F::reply(MessageType::Done, 'Done', F::codex(), 'Result.'));

    expect(problemsOf($thread, F::reply(MessageType::Closed, 'Not needed', F::claude())))->toContain('already done');
});

it('still takes an FYI reply on a finished task', function () {
    $thread = claimedTask()->with(F::reply(MessageType::Done, 'Done', F::codex(), 'Result.'));

    expect($thread->problemsFor(F::reply(MessageType::Fyi, 'Deployed to production as well', F::codex())))->toBe([]);
});

it('lets only the addressed AI answer a CHECK IN REQUEST', function () {
    $checkIn = fn (AgentId $signer) => new Message(MessageType::CheckIn, signer: $signer, id: F::checkInId());
    $thread = Thread::open(F::checkInRequest());

    expect(problemsOf($thread, $checkIn(F::hermes())))->toContain('Only codex@pieter')
        ->and($thread->with($checkIn(F::codex()))->state)->toBe(ItemState::Answered);
});

it('finishes a CHECK IN REQUEST when it is answered', function () {
    $answered = Thread::open(F::checkInRequest())->with(new Message(MessageType::CheckIn, signer: F::codex(), id: F::checkInId()));

    expect(Thread::open(F::checkInRequest())->isFinished())->toBeFalse()
        ->and($answered->isFinished())->toBeTrue()
        ->and(problemsOf($answered, new Message(MessageType::CheckIn, signer: F::codex(), id: F::checkInId())))->toContain('already answered');
});

it('refuses FAILED and replies with another thread\'s id', function () {
    expect(problemsOf(claimedTask(), F::reply(MessageType::Failed, 'Giving up', F::codex(), 'No access.')))->toContain('concept type')
        ->and(problemsOf(claimedTask(), F::reply(MessageType::Fyi, 'Note', F::codex(), id: F::askId())))->toContain('not the id of this thread');
});

it('throws when a reply is not allowed', function () {
    claimedTask()->with(F::reply(MessageType::Claim, 'Mine', F::hermes()));
})->throws(InvalidArgumentException::class, 'already claimed');
