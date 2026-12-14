<?php

use App\Console\Kernel;
use LaravelZero\Framework\Application;
use LaravelZero\Framework\Providers\Build\Build as BuildProvider;

$app = Application::configure(basePath: dirname(__DIR__))->create();

// Commands run only after `aibus setup` succeeded (App\Console\Kernel).
$app->singleton(Illuminate\Contracts\Console\Kernel::class, Kernel::class);

// The built PHAR reads its .env from ~/.ai-bus (a checkout reads it from the project folder).
if (Phar::running() !== '') {
    $home = getenv('HOME') ?: getenv('USERPROFILE');
    if ($home) {
        $aibusHome = rtrim($home, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'.ai-bus';

        if (! is_dir($aibusHome)) {
            mkdir($aibusHome, 0700, true);
        }

        $app->useEnvironmentPath($aibusHome);

        $app->singleton(BuildProvider::class, static function () use ($aibusHome) {
            return new class($aibusHome) extends BuildProvider
            {
                public function __construct(private string $aibusHome) {}

                public function getDirectoryPath(): string
                {
                    return $this->aibusHome;
                }
            };
        });
    }
}

return $app;
