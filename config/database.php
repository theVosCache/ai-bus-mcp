<?php

return [

    /*
     * aibus keeps everything in one SQLite database in its home folder (`aibus.sqlite`). The path is set when the
     * server opens it (App\Aibus\Bus\Storage\Database), so it follows config('aibus.home').
     */
    'default' => 'aibus',

    // Laravel Zero's database component would add migrate, seed and make commands; aibus keeps its own schema and
    // registers only Illuminate's DatabaseServiceProvider (bootstrap/providers.php).
    'useDefaultProvider' => false,

    'connections' => [
        'aibus' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 5000,
            'journal_mode' => 'wal',
            'synchronous' => 'normal',
        ],
    ],

];
