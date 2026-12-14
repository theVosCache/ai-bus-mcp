<?php

it('prints the standard with every type', function () {
    $this->artisan('skill:standard')
        ->expectsOutputToContain('The aibus message standard, version 1')
        ->expectsOutputToContain('# REQUEST CHANGES')
        ->assertExitCode(0);
});

it('refuses a version it does not have', function () {
    $this->artisan('skill:standard --standard-version=9')->expectsOutputToContain('no standard version 9')->assertExitCode(1);
});
