<?php

use App\Aibus\Skill\SkillText;
use App\Aibus\Skill\StandardCopy;

beforeEach(function () {
    $home = useTemporaryHome();
    config(['aibus.user_home' => $home.'/user']);
});

it('writes the small skill that points to the MCP server for each AI and copies the standard to the home folder', function () {
    $this->artisan('skill:install')->assertExitCode(0);

    $claude = config('aibus.user_home').'/.claude/skills/aibus/SKILL.md';
    expect(file_get_contents($claude))->toStartWith("---\nname: aibus\ndescription: ")
        ->toContain(SkillText::MARKER, 'skill://aibus/SKILL.md', 'aibus skill:show')
        ->not->toContain('## Tools')
        ->and(config('aibus.user_home').'/.codex/skills/aibus/SKILL.md')->toBeFile()
        ->and(config('aibus.user_home').'/.hermes/skills/aibus/SKILL.md')->toBeFile()
        ->and(config('aibus.home').'/standard/v2/README.md')->toBeFile()
        ->and(glob(config('aibus.home').'/standard/v1/types/*.md'))->toHaveCount(18)
        ->and(glob(config('aibus.home').'/standard/v2/types/*.md'))->toHaveCount(17);
});

it('changes nothing when installed twice', function () {
    $this->artisan('skill:install --ai=claude')->assertExitCode(0);
    $this->artisan('skill:install --ai=claude')->expectsOutputToContain('claude: unchanged')->assertExitCode(0);
});

it('never overwrites a skill file aibus did not write', function () {
    $path = config('aibus.user_home').'/.claude/skills/aibus/SKILL.md';
    mkdir(dirname($path), 0755, true);
    file_put_contents($path, 'my own skill');

    $this->artisan('skill:install --ai=claude')->expectsOutputToContain('was not written by aibus')->assertExitCode(1);
    expect(file_get_contents($path))->toBe('my own skill');
});

it('replaces the standard copy when the shipped text changed', function () {
    $this->artisan('skill:install --ai=claude')->assertExitCode(0);
    $copy = config('aibus.home').'/standard/v1/types/task.md';
    file_put_contents($copy, 'old text');

    expect(StandardCopy::sync())->toBe(1)
        ->and(file_get_contents($copy))->toBe(file_get_contents(base_path('resources/standard/v1/types/task.md')));
});
