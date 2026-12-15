<?php

declare(strict_types=1);

use App\Console\Kernel;
use LaravelZero\Framework\Components\Updater\SelfUpdateCommand as LaravelZeroSelfUpdate;

// Updating itself only happens in the built PHAR, so a test cannot run it; it was checked by hand with built PHARs
// (also from a folder the user cannot write, where sudo puts it in place)
// against the real 0.1.0 release. The strategy has its own tests in tests/Feature/Updater.

it('updates only the built aibus, not a checkout', function () {
    $this->artisan('self-update')->expectsOutputToContain('Only the built aibus updates itself')->assertExitCode(1);
});

it('replaces Laravel Zero\'s self-update, which breaks once the PHAR is swapped', function () {
    expect(config('commands.remove'))->toContain(LaravelZeroSelfUpdate::class);
});

it('runs before setup, since it changes no data', function () {
    $allowed = (new ReflectionClassConstant(Kernel::class, 'ALLOWED'))->getValue();

    expect($allowed)->toContain('self-update');
});
