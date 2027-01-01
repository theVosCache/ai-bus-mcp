<?php

declare(strict_types=1);

use App\Aibus\Bus\BusRegistry;
use App\Aibus\Bus\BusStore;
use App\Aibus\Tui\AibusScreen;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiBackend;
use Tests\Support\FakeRelay;
use Tests\Support\InProcessApi;
use TheVosCache\McpSuite\Abms\Version;
use TheVosCache\McpSuite\Service\Server\Connection;

// How far the review of a PR is (BUS-12), through the service and everywhere it is shown. The rules are the ABMS package's.
beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs']);
    $this->api = new InProcessApi;
    $this->user = $this->api->connect('cli');
    foreach (['claude', 'codex', 'hermes'] as $ai) {
        $this->{$ai} = $this->api->connect('mcp');
        $this->api->handle($this->{$ai}, 'session.open', ['agent' => "{$ai}@matthijs"]);
    }
    $this->pr = fn (array $more = []): string => $this->api->handle($this->claude, 'message.post', ['type' => 'PR', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Look at it.', 'refs' => ['https://example.com/1'], ...$more])['id'];
    $this->reply = fn (Connection $who, string $id, string $type): mixed => $this->api->handle($who, 'message.reply', ['id' => $id, 'type' => $type, 'tldr' => 'Here it is', 'body' => 'The reason.', ...($type === 'REQUEST CHANGES' ? ['to' => 'claude@matthijs'] : [])]);
    $this->get = fn (string $id): array => $this->api->handle($this->user, 'message.get', ['id' => $id]);
});

it('follows the review in every answer, while the state stays open', function () {
    $id = ($this->pr)();
    $steps = [
        [null, null, 'open', 0, 'open 0/1'],
        [$this->codex, 'CLAIM', 'in_review', 0, 'in review, 0/1 approved'],
        [$this->codex, 'REQUEST CHANGES', 'changes_requested', 0, 'changes requested'],
        [$this->claude, 'UPDATE', 'updated', 0, 'updated, review again'],
        [$this->codex, 'APPROVED', 'approved', 1, 'approved 1/1'],
    ];
    foreach ($steps as [$who, $type, $status, $approved, $label]) {
        if ($who !== null) {
            ($this->reply)($who, $id, $type);
        }
        $review = ['status' => $status, 'approved' => $approved, 'label' => $label];
        $listed = $this->api->handle($this->user, 'message.list', ['bus' => 'local', 'state' => 'open'])['items'];
        expect(($this->get)($id))->toMatchArray(['state' => 'open', 'review' => $review])->and($listed[0]['review'])->toBe($review);
    }
    $mine = $this->api->handle($this->claude, 'inbox', ['bus' => 'local', 'since' => 0])['buses']['local']['items'];
    expect($mine[0]['review']['label'])->toBe('approved 1/1');

    ($this->reply)($this->claude, $id, 'MERGED');
    expect(($this->get)($id))->toMatchArray(['state' => 'merged'])->not->toHaveKey('review');
});

it('has no review for other types', function () {
    $id = $this->api->handle($this->claude, 'message.post', ['type' => 'TASK', 'project' => 'x', 'tldr' => 'Work', 'body' => 'Do it.'])['id'];

    expect(($this->get)($id))->not->toHaveKey('review');
});

it('fills it for the open PRs of an aibus from before, without changing when they were updated', function () {
    $two = ($this->pr)(['reviewers' => 2]);
    ($this->reply)($this->codex, $two, 'CLAIM');
    ($this->reply)($this->hermes, $two, 'CLAIM');
    ($this->reply)($this->codex, $two, 'APPROVED');
    $open = ($this->pr)();
    $merged = ($this->pr)();
    ($this->reply)($this->claude, $merged, 'MERGED');
    $items = fn () => DB::connection('aibus')->table('items');
    $items()->update(['review' => null, 'approvals' => null, 'updated_at' => '2026-12-01 10:00:00']);

    app(BusStore::class)->fillReviews();

    expect(($this->get)($two)['review'])->toBe(['status' => 'in_review', 'approved' => 1, 'label' => 'in review, 1/2 approved'])
        ->and(($this->get)($open)['review']['label'])->toBe('open 0/1')
        ->and(($this->get)($merged))->not->toHaveKey('review')
        ->and($items()->distinct()->pluck('updated_at')->all())->toBe(['2026-12-01 10:00:00']);

    // An older aibus ran on the same data and changed these without knowing about it.
    $items()->where('id', $open)->update(['review' => 'approved', 'approvals' => 1]);
    $items()->where('id', $merged)->update(['review' => 'open', 'approvals' => 0]);
    app(BusStore::class)->fillReviews();
    expect(($this->get)($open)['review']['label'])->toBe('open 0/1')
        ->and(($this->get)($merged))->not->toHaveKey('review')
        ->and($items()->distinct()->pluck('updated_at')->all())->toBe(['2026-12-01 10:00:00']);
});

it('fills it when the service starts', function () {
    $id = ($this->pr)();
    DB::connection('aibus')->table('items')->update(['review' => null, 'approvals' => null]);
    startServer();

    expect(serverClient()->call('message.get', ['id' => $id])['review']['label'])->toBe('open 0/1');
});

it('shows it without numbers on a bus on version 1', function () {
    app(BusRegistry::class)->setStandard('local', Version::V1);
    $id = ($this->pr)();
    expect(($this->get)($id)['review'])->toBe(['status' => 'open', 'approved' => 0, 'label' => 'open']);

    ($this->reply)($this->codex, $id, 'APPROVED');
    expect(($this->get)($id)['review'])->toBe(['status' => 'approved', 'approved' => 1, 'label' => 'approved']);

    DB::connection('aibus')->table('items')->update(['review' => null, 'approvals' => null]);
    app(BusStore::class)->fillReviews();
    expect(($this->get)($id)['review']['label'])->toBe('approved');
});

it('shows it in the TUI, as a table, as cards and in the thread', function (string $style) {
    $id = ($this->pr)();
    ($this->reply)($this->codex, $id, 'CLAIM');
    ($this->reply)($this->codex, $id, 'REQUEST CHANGES');
    config(['aibus.tui_items' => $style]);
    $screen = new AibusScreen(new ApiBackend($this->api));
    expect(renderWidget($screen->build(), 140, 40))->toContain('changes requested');

    $screen->showItem('local', $id);
    expect(renderWidget($screen->build(), 140, 40))->toContain("local/{$id}  PR  changes requested  · reviewers 1/1: codex@matthijs");
})->with(['table', 'cards']);

it('leaves out the project in a small window, and keeps the addressee', function () {
    $id = ($this->pr)();
    ($this->reply)($this->codex, $id, 'CLAIM');
    $screen = new AibusScreen(new ApiBackend($this->api));

    expect(renderWidget($screen->build(), 80, 24))->toContain('in review, 0/1 approved claude@matthijs → anyone')->not->toContain('webshop-api')
        ->and(renderWidget($screen->build(), 90, 24))->toContain('in review, 0/1 approved claude@matthijs → anyone 0m')
        ->and(renderWidget($screen->build(), 130, 24))->toContain('webshop-api');
});

it('shows it on the command line', function () {
    $id = ($this->pr)();
    ($this->reply)($this->codex, $id, 'CLAIM');
    startServer();

    $this->artisan('item:show', ['item' => $id])->expectsOutputToContain("local/{$id}  PR  in review, 0/1 approved  reviewers 1/1: codex@matthijs")->assertExitCode(0);
    $this->artisan('item:list')->expectsOutputToContain('in review, 0/1 approved')->assertExitCode(0);
});

it('follows what comes in from a remote, and what the remote refuses', function () {
    $relay = new FakeRelay('matthijs', ['team']);
    $relay->standard['team'] = Version::V2;
    config(['aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    app()->instance(FakeRelay::class, $relay);
    $this->api->handle($this->user, 'bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'token-1234']]);
    $this->api->handle($this->user, 'bus.sync');
    $id = ($this->pr)(['bus' => 'team']);
    $label = fn (): string => $this->api->handle($this->user, 'message.get', ['bus' => 'team', 'id' => $id])['review']['label'];
    $anna = fn (string $type): mixed => $relay->pushFromElsewhere('team', "🤖 {$type} - webshop-api - Here it is\n\nSIGNED BY: Anna's Claude (claude@anna) - {$id} - ABMS V2", 'anna');
    expect($label())->toBe('open 0/1');

    // Anna takes the only place while the relay cannot be reached from here, and so does codex.
    $relay->online = false;
    $this->api->handle($this->codex, 'message.reply', ['bus' => 'team', 'id' => $id, 'type' => 'CLAIM', 'tldr' => 'Mine']);
    $this->api->handle($this->codex, 'message.reply', ['bus' => 'team', 'id' => $id, 'type' => 'APPROVED', 'tldr' => 'Fine']);
    expect($label())->toBe('approved 1/1');
    $anna('CLAIM');
    $relay->online = true;
    $this->api->handle($this->user, 'bus.sync');
    expect($label())->toBe('in review, 0/1 approved');

    $anna('APPROVED');
    $this->api->handle($this->user, 'bus.sync');
    expect($label())->toBe('approved 1/1');
});
