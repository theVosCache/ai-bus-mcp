<?php

declare(strict_types=1);

use TheVosCache\McpSuite\Abms\Testing\V1Messages;

// The text of the standard lives here, its rules in the ABMS package: they have to name the same types.
it('has a type file of standard v1 for every message of the package, and the other way round', function () {
    $files = array_map(fn (string $path) => basename($path, '.md'), glob(dirname(__DIR__, 3).'/docs/standard/v1/types/*.md'));
    // FAILED is written down but not built.
    $files = array_values(array_diff($files, ['failed']));

    expect($files)->not->toBeEmpty()
        ->and(array_keys(V1Messages::all()))->toEqualCanonicalizing($files);
});
