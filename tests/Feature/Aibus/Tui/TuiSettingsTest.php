<?php

declare(strict_types=1);

use App\Aibus\Tui\TuiSettings;
use TheVosCache\McpSuite\Common\Setup\EnvFile;

beforeEach(function () {
    $this->home = useTemporaryHome();
    $this->env = "{$this->home}/.env";
    app()->instance('mcp-suite-common.env_file', $this->env);
});

it('starts with cards for who is new, once', function () {
    TuiSettings::startWithCards();
    expect(EnvFile::read($this->env))->toBe(['AIBUS_TUI_ITEMS' => 'cards']);

    // A choice, or a first setup that failed after it: nothing to decide anymore.
    EnvFile::write($this->env, ['AIBUS_TUI_ITEMS' => 'table']);
    TuiSettings::startWithCards();
    expect(EnvFile::read($this->env))->toBe(['AIBUS_TUI_ITEMS' => 'table']);
});

it('leaves who already uses aibus without a choice, which is the table', function () {
    touch("{$this->home}/aibus.sqlite");
    EnvFile::write($this->env, ['AIBUS_PERSON' => 'anna']);
    TuiSettings::startWithCards();

    expect(EnvFile::read($this->env))->toBe(['AIBUS_PERSON' => 'anna'])->and(config('aibus.tui_items'))->toBe('table');
});

it('keeps the other settings when it saves the choice', function () {
    file_put_contents($this->env, "# mine\nAIBUS_PERSON=anna\nAIBUS_SETUP_EXECUTED=true\n");
    TuiSettings::showItemsAs('cards');

    expect(file_get_contents($this->env))->toBe("# mine\nAIBUS_PERSON=anna\nAIBUS_SETUP_EXECUTED=true\nAIBUS_TUI_ITEMS=cards\n")
        ->and(TuiSettings::showsCards())->toBeTrue();
});

it('takes everything along when this home still uses the .env of the old place', function () {
    $old = "{$this->home}/old";
    mkdir($old);
    file_put_contents("{$old}/.env", "AIBUS_PERSON=anna\nAIBUS_SETUP_EXECUTED=true\nAIBUS_TIMEZONE=\"Europe/Amsterdam\"\n");
    $before = app()->environmentPath();
    app()->useEnvironmentPath($old);
    try {
        TuiSettings::showItemsAs('cards');
    } finally {
        app()->useEnvironmentPath($before);
    }

    // Without them this home would not be set up anymore (Console\Kernel).
    expect(EnvFile::read($this->env))->toBe(['AIBUS_PERSON' => 'anna', 'AIBUS_SETUP_EXECUTED' => 'true', 'AIBUS_TIMEZONE' => 'Europe/Amsterdam', 'AIBUS_TUI_ITEMS' => 'cards'])
        ->and(file_get_contents("{$old}/.env"))->not->toContain('TUI_ITEMS');
});
