<?php

declare(strict_types=1);

use TheVosCache\McpSuite\Abms\Testing\V1Messages;
use TheVosCache\McpSuite\Abms\Testing\V2Messages;

// The text of the standard lives here, its rules in the ABMS package: they have to name the same types.
it('has a type file for every message of the package, and the other way round', function (string $version, array $messages) {
    $files = array_map(fn (string $path) => basename($path, '.md'), glob(dirname(__DIR__, 3).'/docs/standard/'.$version.'/types/*.md'));
    // FAILED is written down in version 1 but not built.
    $files = array_values(array_diff($files, ['failed']));

    expect($files)->not->toBeEmpty()
        ->and(array_keys($messages))->toEqualCanonicalizing($files);
})->with([
    'version 1' => ['v1', V1Messages::all()],
    'version 2' => ['v2', V2Messages::all()],
]);
