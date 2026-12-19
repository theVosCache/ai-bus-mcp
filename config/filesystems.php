<?php

return [

    'default' => 'home',

    /*
     * internal: what aibus ships, under resources/ (inside the PHAR in a build). Only read from.
     * home: the home folder (config aibus.home). App\Aibus\Support\Disks builds both on demand, so a changed home folder
     * (tests) is followed.
     */
    'disks' => [
        'internal' => [
            'driver' => 'local',
            'root' => base_path('resources'),
        ],
        'home' => [
            'driver' => 'local',
            'root' => config('aibus.home'),
        ],
    ],

];
