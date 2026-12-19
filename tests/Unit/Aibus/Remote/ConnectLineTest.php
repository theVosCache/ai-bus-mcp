<?php

use App\Aibus\Remote\ConnectLine;

it('reads a connect line back, also when a terminal wrapped it', function () {
    $line = ConnectLine::make('relay', ['url' => 'https://relay.example.com', 'token' => 'abc/+?', 'bus' => 'team']);
    expect($line)->toStartWith('aibus-remote:relay:')->not->toContain('=')->not->toContain('+')->not->toContain('/');

    $parsed = ConnectLine::parse('  '.chunk_split($line, 20, "\n"));

    expect($parsed->driver)->toBe('relay')
        ->and($parsed->settings)->toBe(['url' => 'https://relay.example.com', 'token' => 'abc/+?', 'bus' => 'team']);
});

it('refuses what is not a connect line', function (string $line, string $problem) {
    expect(fn () => ConnectLine::parse($line))->toThrow(InvalidArgumentException::class, $problem);
})->with([
    'no prefix' => ['relay:abc', 'That is not a connect line'],
    'no payload' => ['aibus-remote:relay', 'not complete'],
    'not base64url' => ['aibus-remote:relay:ab=c', 'not complete'],
    'not json' => ['aibus-remote:relay:'.rtrim(strtr(base64_encode('nope'), '+/', '-_'), '='), 'not complete'],
    'a list' => ['aibus-remote:relay:'.rtrim(base64_encode('["a"]'), '='), 'not complete'],
    'not a string' => ['aibus-remote:relay:'.rtrim(base64_encode('{"url":1}'), '='), 'not complete'],
    'empty' => ['aibus-remote:relay:'.rtrim(base64_encode('{}'), '='), 'no settings'],
]);

it('checks the line against the driver', function () {
    $line = ConnectLine::parse(ConnectLine::make('relay', ['url' => 'https://relay.example.com']));
    $fields = [['key' => 'url'], ['key' => 'token']];

    expect($line->settingsFor('relay', $fields))->toBe(['url' => 'https://relay.example.com'])
        ->and(fn () => $line->settingsFor('slack', $fields))->toThrow(InvalidArgumentException::class, 'for a relay remote, not slack')
        ->and(fn () => $line->settingsFor('relay', [['key' => 'token']]))->toThrow(InvalidArgumentException::class, 'does not know: url');
});
