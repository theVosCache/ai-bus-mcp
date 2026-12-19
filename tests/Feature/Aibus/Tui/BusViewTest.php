<?php

declare(strict_types=1);

use App\Aibus\Bus\BusRegistry;
use App\Aibus\Remote\ConnectLine;
use App\Aibus\Remote\RemoteSync;
use App\Aibus\Tui\AibusScreen;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use Tests\Support\ApiBackend;
use Tests\Support\FakeRelay;
use Tests\Support\InProcessApi;

beforeEach(function () {
    useBusDatabase();
    config(['aibus.person' => 'matthijs', 'aibus.remote_drivers' => ['relay' => FakeRelay::class]]);
    $this->relay = new FakeRelay('matthijs', ['team', 'ops']);
    app()->instance(FakeRelay::class, $this->relay);
    app()->forgetInstance(RemoteSync::class);
    $this->backend = new ApiBackend(new InProcessApi);
    $this->backend->call('bus.add', ['name' => 'team', 'remote' => 'relay', 'settings' => ['url' => 'https://relay.example.com', 'token' => 'first-token-1111']]);
    $this->backend->call('bus.add', ['name' => 'ops']);

    $this->screen = new AibusScreen($this->backend);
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

it('puts a local bus on a remote with an input field per setting of the driver, the token typed hidden', function () {
    ($this->press)(KeyCode::Down, KeyCode::Enter);
    expect(($this->text)())->toContain('A local bus')->toContain('r: put this bus on a remote');

    ($this->press)('r');
    expect(($this->text)())->toContain('Bus ops · put it on a remote')
        ->toContain("Putting bus 'ops' on a remote.")
        ->toContain('relay · A relay in memory, for tests.')
        ->toContain('Url · required')->toContain('Where the relay is')
        ->toContain('Token · required, secret: typed hidden')
        ->toContain('Bus · optional');

    // The form starts on the connect line; Enter moves to the next field, and typing goes into the focused one.
    ($this->press)(KeyCode::Enter);
    ($this->type)('https://relay.example.com');
    ($this->press)(KeyCode::Enter);
    ($this->type)('second-token-2222');
    expect(($this->text)())->toContain('https://relay.example.com')
        ->not->toContain('second-token-2222')->toContain('•••••');

    // Enter on the last field saves.
    ($this->press)(KeyCode::Enter, KeyCode::Enter);

    expect(app(BusRegistry::class)->remoteOf('ops')->settings)->toBe(['url' => 'https://relay.example.com', 'token' => 'second-token-2222'])
        ->and(($this->text)())->toContain('Bus · ops')->toContain("'ops' is on relay now.")->toContain('…2222');
});

it('refuses to save while a required setting is empty, and goes to it', function () {
    ($this->press)(KeyCode::Down, KeyCode::Enter, 'r', KeyCode::Tab, KeyCode::Tab);
    ($this->type)('a-token');
    ($this->screen)->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect(($this->text)())->toContain('Url is needed.')->toContain('Bus ops · put it on a remote')
        ->and(app(BusRegistry::class)->remoteOf('ops'))->toBeNull();
});

it('edits a field like a text box: cursor keys, backspace and Ctrl+U', function () {
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Enter, 'e', KeyCode::Up);
    // The bus field, empty. Type, fix a typo in the middle, then clear it again.
    ($this->type)('grxp');
    ($this->press)(KeyCode::Left, KeyCode::Backspace);
    ($this->type)('ou');
    expect(($this->text)())->toContain('group');

    ($this->screen)->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    expect(($this->text)())->not->toContain('group');

    ($this->press)(KeyCode::Esc);
    expect(($this->text)())->toContain('Bus · team')->not->toContain('change its remote');
});

it('changes the token, and keeps the form with the error when the remote refuses it', function () {
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Enter, 'e');
    expect(($this->text)())->toContain('https://relay.example.com')->toContain('unchanged: …1111');

    ($this->press)(KeyCode::Down, KeyCode::Down);
    ($this->type)('wrong');
    ($this->screen)->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect(($this->text)())->toContain('does not accept the token')->toContain('Bus team · change its remote')->toContain('https://relay.example.com · team')
        ->and(app(BusRegistry::class)->remoteOf('team')->settings['token'])->toBe('first-token-1111');

    ($this->screen)->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    ($this->type)('third-token-3333');
    ($this->screen)->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect(($this->text)())->toContain('Saved the remote settings.')->toContain('…3333')
        ->and(app(BusRegistry::class)->remoteOf('team')->settings)->toBe(['url' => 'https://relay.example.com', 'token' => 'third-token-3333']);
});

it('fills the settings in from a pasted connect line and saves them in one go', function () {
    ($this->press)(KeyCode::Down, KeyCode::Enter, 'r');
    expect(($this->text)())->toContain('Connect line · optional, secret')->toContain('paste aibus-remote:… here');

    ($this->type)(ConnectLine::make('relay', ['url' => 'https://relay.example.com', 'token' => 'pasted-token-4444', 'bus' => 'ops']));
    expect(($this->text)())->not->toContain('pasted-token-4444')->not->toContain('aibus-remote:relay');

    ($this->screen)->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect(app(BusRegistry::class)->remoteOf('ops')->settings)->toBe(['url' => 'https://relay.example.com', 'token' => 'pasted-token-4444', 'bus' => 'ops'])
        ->and(($this->text)())->toContain("'ops' is on relay now.");
});

it('fills in what a connect line has and keeps the rest, so a line without a token works too', function () {
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Enter, 'e');
    ($this->type)(ConnectLine::make('relay', ['url' => 'https://other.example.com', 'bus' => 'team']));
    ($this->press)(KeyCode::Tab);

    expect(($this->text)())->toContain('Filled in from the connect line: Url, Bus.')->toContain('https://other.example.com');

    ($this->screen)->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect(app(BusRegistry::class)->remoteOf('team')->settings)->toBe(['url' => 'https://other.example.com', 'token' => 'first-token-1111', 'bus' => 'team']);
});

it('says what is wrong with a connect line and stays on it', function () {
    ($this->press)(KeyCode::Down, KeyCode::Enter, 'r');
    ($this->type)('aibus-remote:slack:'.rtrim(base64_encode('{"channel":"x"}'), '='));
    ($this->press)(KeyCode::Enter);

    expect(($this->text)())->toContain('That connect line is for a slack remote, not relay.')
        ->and(app(BusRegistry::class)->remoteOf('ops'))->toBeNull();

    ($this->screen)->handle(CharKeyEvent::new('u', KeyModifiers::CONTROL));
    ($this->type)('not a line');
    ($this->press)(KeyCode::Tab);
    expect(($this->text)())->toContain('That is not a connect line');
});

it('sends nothing when nothing was changed', function () {
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Enter, 'e');
    ($this->screen)->handle(CharKeyEvent::new('s', KeyModifiers::CONTROL));

    expect(($this->text)())->toContain('Nothing was changed.')->toContain('Bus · team');
});

it('makes a remote bus local again after y', function () {
    ($this->press)(KeyCode::Down, KeyCode::Down, KeyCode::Enter, 'x');
    expect(($this->text)())->toContain("Make 'team' a local bus again?");

    ($this->press)('y');

    expect(app(BusRegistry::class)->remoteOf('team'))->toBeNull()
        ->and(($this->text)())->toContain('is a local bus again')->toContain('A local bus');
});
