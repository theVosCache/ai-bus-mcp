<?php

declare(strict_types=1);

use App\Bus\BusRegistry;
use App\Remote\RemoteSync;
use App\Server\Api;
use App\Tui\BusScreen;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use Tests\Support\ApiBackend;
use Tests\Support\FakeRelay;

beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs', 'aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    $this->relay = new FakeRelay('matthijs', ['team', 'ops']);
    app()->instance(FakeRelay::class, $this->relay);
    app()->forgetInstance(RemoteSync::class);
    $this->backend = new ApiBackend(app(Api::class), 990);
    $this->backend->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'first-token-1111']]);
    $this->backend->call('bus.add', ['name' => 'ops']);

    $this->screen = new BusScreen($this->backend);
    $this->press = function (string|KeyCode ...$keys) {
        foreach ($keys as $key) {
            $this->screen->handle($key instanceof KeyCode ? CodedKeyEvent::new($key) : CharKeyEvent::new($key));
        }
    };
    $this->type = fn (string $text) => ($this->press)(...mb_str_split($text));
    $this->text = fn () => renderWidget($this->screen->build(), 160, 40);
    // The Buses tab, sorted by name: local, ops, team.
    ($this->press)(KeyCode::Tab, KeyCode::Tab, KeyCode::Tab, KeyCode::Tab);
});

it('shows a remote bus on its own screen, with its settings and whose the credentials are', function () {
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Enter);

    expect(($this->text)())->toContain('Bus · team')
        ->toContain('relay: https://relay.example.com · team')
        ->toContain('…1111')
        ->not->toContain('first-token-1111')
        ->toContain('Known as')->toContain('Matthijs (matthijs)')
        ->toContain('0 waiting')
        ->toContain('e: edit remote settings');

    ($this->press)(KeyCode::Esc);
    expect(($this->text)())->not->toContain('Bus · team')->toContain('Enter: bus and its remote');
});

it('puts a local bus on a remote with a form built from the driver\'s settings, the token typed hidden', function () {
    ($this->press)(KeyCode::Down, KeyCode::Enter);
    expect(($this->text)())->toContain('A local bus')->toContain('r: put this bus on a remote');

    ($this->press)('r');
    expect(($this->text)())->toContain('Bus ops · put it on a remote')
        ->toContain("Putting bus 'ops' on a remote.")
        ->toContain('relay · A relay in memory, for tests.')
        ->toContain('Url')->toContain('(needed)')->toContain('secret, typed hidden');

    ($this->press)(KeyCode::Enter);
    ($this->type)('https://relay.example.com');
    ($this->press)(KeyCode::Enter, KeyCode::Down, KeyCode::Enter);
    ($this->type)('second-token-2222');
    expect(($this->text)())->not->toContain('second-token-2222')->toContain('•••••');
    ($this->press)(KeyCode::Enter, 's');

    expect(app(BusRegistry::class)->remoteOf('ops')->settings)->toBe(['url' => 'https://relay.example.com', 'token' => 'second-token-2222'])
        ->and(($this->text)())->toContain('Bus · ops')->toContain("'ops' is on relay now.")->toContain('…2222');
});

it('changes the token, and keeps the form with the error when the remote refuses it', function () {
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Enter, 'e', KeyCode::Down, KeyCode::Enter);
    ($this->type)('wrong');
    ($this->press)(KeyCode::Enter, 's');

    expect(($this->text)())->toContain('does not accept the token')->toContain('Bus team · change its remote')->toContain('https://relay.example.com · team')
        ->and(app(BusRegistry::class)->remoteOf('team')->settings['token'])->toBe('first-token-1111');

    ($this->press)(KeyCode::Enter);
    ($this->type)('third-token-3333');
    ($this->press)(KeyCode::Enter, 's');

    expect(($this->text)())->toContain('Saved the remote settings.')->toContain('…3333')
        ->and(app(BusRegistry::class)->remoteOf('team')->settings)->toBe(['url' => 'https://relay.example.com', 'token' => 'third-token-3333']);
});

it('makes a remote bus local again after y', function () {
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Enter, 'x');
    expect(($this->text)())->toContain("Make 'team' a local bus again?");

    ($this->press)('y');

    expect(app(BusRegistry::class)->remoteOf('team'))->toBeNull()
        ->and(($this->text)())->toContain('is a local bus again')->toContain('A local bus');
});
