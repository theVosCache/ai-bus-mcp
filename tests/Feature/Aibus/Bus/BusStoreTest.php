<?php

declare(strict_types=1);

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use App\Aibus\Bus\Draft;
use App\Aibus\Bus\Posted;
use App\Aibus\Bus\Storage\Database;
use TheVosCache\McpSuite\Abms\AgentId;

// The store on a bus on version 1 of the message standard (what a home of 0.5.0 has); version 2 is in Version2Test.
beforeEach(function () {
    useBusDatabase();
    $this->store = app(BusStore::class);
    $this->claude = AgentId::parse('claude@matthijs');
    $this->codex = AgentId::parse('codex@matthijs');
});

function postTask(BusStore $store, AgentId $writer, array $extra = []): Posted
{
    return $store->post('local', Draft::fromArray(['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Add GET /health.', ...$extra]), $writer);
}

it('creates the database with mode 0600 and the local bus as default', function () {
    expect(substr(sprintf('%o', fileperms(Database::path())), -4))->toBe('0600')
        ->and(app(BusRegistry::class)->all())->toBe([['name' => 'local', 'default' => true, 'remote' => null, 'kind' => 'local', 'where' => null, 'standard' => 1]]);

    Database::open();
    expect(app(BusRegistry::class)->all())->toHaveCount(1);
});

it('posts a task with a new id and the signature of the writer', function () {
    $posted = postTask($this->store, $this->claude);

    expect($posted->id)->toMatch('/^TK-[A-Z0-9]{6}$/')
        ->and($posted->text)->toEndWith("SIGNED BY: Matthijs's Claude (claude@matthijs) - {$posted->id}")
        ->and($this->store->get('local', $posted->id))->toMatchArray(['type' => 'TASK', 'state' => 'open', 'poster' => 'claude@matthijs']);
});

it('hands a task over: claim, done', function () {
    $task = postTask($this->store, $this->claude, ['to' => 'codex@matthijs']);
    $this->store->post('local', Draft::fromArray(['type' => 'CLAIM', 'id' => $task->id, 'project' => 'webshop-api', 'tldr' => 'Picking this up']), $this->codex);

    expect($this->store->get('local', $task->id))->toMatchArray(['state' => 'claimed', 'holder' => 'codex@matthijs']);

    $this->store->post('local', Draft::fromArray(['type' => 'DONE', 'id' => $task->id, 'project' => 'webshop-api', 'tldr' => 'Added /health', 'body' => 'Deployed on staging.']), $this->codex);

    $item = $this->store->get('local', $task->id);
    expect($item['state'])->toBe('done')
        ->and($item['thread'])->toHaveCount(3)
        ->and(array_column($item['thread'], 'type'))->toBe(['TASK', 'CLAIM', 'DONE']);
});

it('refuses a double claim', function () {
    $task = postTask($this->store, $this->claude);
    $claim = fn (AgentId $who) => $this->store->post('local', Draft::fromArray(['type' => 'CLAIM', 'id' => $task->id, 'project' => 'webshop-api', 'tldr' => 'Mine']), $who);
    $claim($this->codex);

    expect(fn () => $claim(AgentId::parse('hermes@matthijs')))->toThrow(BusException::class, 'already claimed by codex@matthijs');
});

it('refuses a secret and stores nothing', function () {
    expect(fn () => postTask($this->store, $this->claude, ['body' => 'Use token: xoxb-1234567890-abcdefgh']))->toThrow(BusException::class, 'secret')
        ->and($this->store->history())->toBe([]);
});

it('refuses a reply to an id that is not on the bus', function () {
    expect(fn () => $this->store->post('local', Draft::fromArray(['type' => 'CLAIM', 'id' => 'TK-AAAAAA', 'project' => 'x', 'tldr' => 'Mine']), $this->codex))
        ->toThrow(BusException::class, 'no message TK-AAAAAA');
});

it('refuses the 31st post in an hour', function () {
    config(['aibus.rate_per_hour' => 3]);
    foreach (range(1, 3) as $i) {
        postTask($this->store, $this->claude);
    }

    expect(fn () => postTask($this->store, $this->claude))->toThrow(BusException::class, 'that is the limit');
});

it('refuses a task chain deeper than 3', function () {
    $parent = postTask($this->store, $this->claude);
    foreach (range(1, 3) as $i) {
        $parent = postTask($this->store, $this->claude, ['refs' => [$parent->id]]);
    }

    expect(fn () => postTask($this->store, $this->claude, ['refs' => [$parent->id]]))->toThrow(BusException::class, 'more than 3 deep');
});

it('shows an agent its inbox with what is new, and moves the seen mark', function () {
    $task = postTask($this->store, $this->claude, ['to' => 'codex@matthijs']);
    postTask($this->store, $this->claude, ['to' => 'hermes@matthijs']);

    $inbox = $this->store->inbox('local', $this->codex);
    expect(array_column($inbox, 'id'))->toBe([$task->id])
        ->and($inbox[0]['new'])->toBeTrue()
        ->and($this->store->inbox('local', $this->claude))->toBe([]);

    $this->store->markSeen('local', $this->codex, $task->event);
    expect($this->store->inbox('local', $this->codex)[0]['new'])->toBeFalse();

    $this->store->post('local', Draft::fromArray(['type' => 'CLAIM', 'id' => $task->id, 'project' => 'webshop-api', 'tldr' => 'Picking this up']), $this->codex);
    expect($this->store->inbox('local', $this->claude))->toHaveCount(1)
        ->and($this->store->inbox('local', $this->claude)[0]['new'])->toBeTrue();
});

it('posts JOINED once and LEFT with the claims', function () {
    $task = postTask($this->store, $this->claude);
    $this->store->post('local', Draft::fromArray(['type' => 'CLAIM', 'id' => $task->id, 'project' => 'webshop-api', 'tldr' => 'Mine']), $this->codex);

    expect($this->store->watch('local', $this->codex)['joined'])->toBeTrue()
        ->and($this->store->watch('local', $this->codex)['joined'])->toBeFalse();

    $left = $this->store->unwatch('local', $this->codex);

    expect($left->text)->toBe("🤖 LEFT - codex@matthijs\nCLAIMS:\n- {$task->id}")
        ->and($this->store->isWatching('local', $this->codex))->toBeFalse()
        ->and($this->store->unwatch('local', $this->codex))->toBeNull();
});

it('lists my own open ASKs and FYIs older than 7 days when I join', function () {
    $this->travelTo(now()->subDays(8));
    $this->store->post('local', Draft::fromArray(['type' => 'ASK', 'project' => 'webshop-api', 'tldr' => 'Which PHP version?', 'body' => 'Production?']), $this->claude);
    $this->travelBack();
    $this->store->post('local', Draft::fromArray(['type' => 'FYI', 'tldr' => 'A fresh note for everyone']), $this->claude);

    $old = $this->store->watch('local', $this->claude)['old'];

    expect(array_column($old, 'type'))->toBe(['ASK']);
});

it('manages buses', function () {
    $registry = app(BusRegistry::class);
    $registry->add('second');
    $registry->setDefault('second');

    expect($registry->resolve(null))->toBe('second')
        ->and(fn () => $registry->remove('second'))->toThrow(BusException::class, 'default bus')
        ->and(fn () => $registry->add('Second Bus'))->toThrow(BusException::class, 'not a bus name');

    $registry->setDefault('local');
    $registry->remove('second');
    expect(array_column($registry->all(), 'name'))->toBe(['local']);
});

it('prunes items finished longer ago than the retention', function () {
    $task = postTask($this->store, $this->claude);
    $this->store->post('local', Draft::fromArray(['type' => 'CLOSED', 'id' => $task->id, 'project' => 'webshop-api', 'tldr' => 'Not needed']), $this->claude);

    expect($this->store->prune(30))->toBe(0);
    $this->travelTo(now()->addDays(31));
    expect($this->store->prune(30))->toBe(1)
        ->and(fn () => $this->store->get('local', $task->id))->toThrow(BusException::class);
});
