<?php

it('prints the standard with every type', function () {
    $this->artisan('skill:standard')
        ->expectsOutputToContain('The AI Bus Messaging Standard (ABMS), version 2')
        ->expectsOutputToContain('# REQUEST CHANGES')
        ->assertExitCode(0);
});

it('prints an earlier version', function () {
    $this->artisan('skill:standard --standard-version=1')->expectsOutputToContain('The aibus message standard, version 1')->assertExitCode(0);
});

it('refuses a version it does not have', function () {
    $this->artisan('skill:standard --standard-version=9')->expectsOutputToContain("no version '9' of the message standard. Versions: 1, 2.")->assertExitCode(1);
    $this->artisan('skill:standard --standard-version=abc')->expectsOutputToContain("no version 'abc'")->assertExitCode(1);
});
