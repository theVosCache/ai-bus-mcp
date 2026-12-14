<?php

use App\Updater\GithubReleaseStrategy;

return [

    /*
     * Where `aibus self-update` (only in the PHAR) gets a new version: the latest GitHub release of this repository,
     * its asset with this name. Releases are made by .github/workflows/release.yml from a version tag.
     */
    'strategy' => GithubReleaseStrategy::class,

    'repository' => 'theVosCache/ai-bus-mcp',

    'asset' => 'aibus',

];
