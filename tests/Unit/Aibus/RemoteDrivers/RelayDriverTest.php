<?php

use App\Aibus\RemoteDrivers\Relay\RelayDriver;

it('finds a CA file given with ~ for the home folder', function () {
    $home = sys_get_temp_dir().'/aibus-ca-'.bin2hex(random_bytes(3));
    mkdir($home);
    touch($home.'/ca.pem');
    $old = getenv('HOME');
    putenv("HOME={$home}");

    try {
        $driver = new RelayDriver;
        expect($driver->problems(['url' => 'https://relay.example.com', 'ca_file' => '~/ca.pem'], 'team'))->toBe([])
            ->and($driver->problems(['url' => 'https://relay.example.com', 'ca_file' => '~/missing.pem'], 'team'))->toBe(['There is no CA file at ~/missing.pem.']);
    } finally {
        putenv("HOME={$old}");
        unlink($home.'/ca.pem');
        rmdir($home);
    }
});
