<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use RectorLaravel\Rector\If_\ThrowIfRector;
use RectorLaravel\Set\LaravelSetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/app',
    ])
    // The PHP 8.3 rules: aibus runs on 8.3 to 8.5 (the platform pin), so no 8.4-only syntax or functions.
    ->withPhpSets(php83: true)
    ->withSets([
        LaravelSetList::LARAVEL_CODE_QUALITY,
        LaravelSetList::LARAVEL_IF_HELPERS,
    ])
    ->withSkip([
        // The standard is plain PHP without the framework (a test checks it): no Laravel helpers or facades there.
        // throw_if() takes the exception as it is: not with a nullable one, and the analysis loses the narrowing.
        ThrowIfRector::class => [__DIR__.'/app/Aibus/Standard', __DIR__.'/app/Aibus/Remote/RemoteSync.php'],
    ])
    ->withImportNames(removeUnusedImports: true);
