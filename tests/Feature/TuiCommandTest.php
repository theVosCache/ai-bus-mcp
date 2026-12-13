<?php

it('needs a terminal', function () {
    $this->artisan('tui')->expectsOutputToContain('needs a terminal')->assertExitCode(1);
});
