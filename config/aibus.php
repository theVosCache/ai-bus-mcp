<?php

$home = getenv('HOME') ?: getenv('USERPROFILE');
$userHome = $home ? rtrim($home, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'.ai-bus' : storage_path('ai-bus');

return [

    /*
     * Where the bus keeps its data. The built PHAR uses $HOME/.ai-bus; a plain `php aibus` checkout keeps its data
     * in storage/ai-bus. AIBUS_HOME overrides both.
     */
    'home' => env('AIBUS_HOME', Phar::running() !== '' ? $userHome : storage_path('ai-bus')),

];
