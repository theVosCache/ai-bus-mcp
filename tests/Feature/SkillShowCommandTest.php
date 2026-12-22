<?php

use App\Aibus\Mcp\BusServer;
use App\Aibus\Skill\SkillText;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use TheVosCache\McpSuite\Abms\MessageType;
use TheVosCache\McpSuite\Abms\V2\TypeRules;

it('names every MCP tool and every message type of the standard', function () {
    $this->artisan('skill:show')->assertExitCode(0);
    $skill = app(SkillText::class)->render();

    $tools = (fn () => $this->tools)->call(app()->make(BusServer::class, ['transport' => new FakeTransporter]));
    foreach ($tools as $tool) {
        $name = (new ReflectionClass($tool))->getAttributes(Name::class)[0]->newInstance()->value;
        expect($skill)->toContain("`{$name}`");
    }

    foreach (MessageType::cases() as $type) {
        TypeRules::exists($type)
            ? expect($skill)->toContain("`{$type->value}`")
            : expect($skill)->not->toContain($type->value);
    }

    expect($skill)->not->toContain('{{')->not->toContain('](');
});

it('covers every type file of the shipped standard', function () {
    $skill = app(SkillText::class)->render();

    foreach (glob(base_path('resources/standard/v2/types/*.md')) as $file) {
        expect($skill)->toContain('`'.strtoupper(str_replace('-', ' ', basename($file, '.md'))).'`');
    }
});

it('ships every version of the standard as it is written in docs', function (string $version) {
    $shipped = collect(File::allFiles(base_path('resources/standard/'.$version)))->mapWithKeys(fn ($file) => [$file->getRelativePathname() => $file->getContents()]);
    $written = collect(File::allFiles(base_path('docs/standard/'.$version)))->mapWithKeys(fn ($file) => [$file->getRelativePathname() => $file->getContents()]);

    expect($shipped->sortKeys()->all())->not->toBeEmpty()->toBe($written->sortKeys()->all());
})->with(['v1', 'v2']);

it('teaches the review places and the version of a bus', function () {
    expect(app(SkillText::class)->render())->toContain('REVIEWERS: <number>')->toContain('ABMS V2')->toContain('claim a place')->toContain('`standard`')
        ->toContain('An `ASK` in a task thread is not closed');
});
