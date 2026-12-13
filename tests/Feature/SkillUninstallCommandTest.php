<?php

beforeEach(function () {
    $home = useTemporaryHome();
    config(['aibus.user_home' => $home.'/user']);
});

it('removes only what skill:install wrote', function () {
    $this->artisan('skill:install --ai=claude')->assertExitCode(0);
    $codex = config('aibus.user_home').'/.codex/skills/aibus/SKILL.md';
    mkdir(dirname($codex), 0755, true);
    file_put_contents($codex, 'my own skill');

    $this->artisan('skill:uninstall --ai=claude')->expectsOutputToContain('claude: removed')->assertExitCode(0);
    $this->artisan('skill:uninstall --ai=codex')->expectsOutputToContain('was not written by aibus')->assertExitCode(1);

    expect(config('aibus.user_home').'/.claude/skills/aibus')->not->toBeDirectory()
        ->and(file_get_contents($codex))->toBe('my own skill');
});
