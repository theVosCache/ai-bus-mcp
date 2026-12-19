<?php

use App\Providers\AppServiceProvider;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationServiceProvider;

return [
    AppServiceProvider::class,
    // The database (one SQLite file, App\Aibus\Bus\Storage\Database) without Laravel Zero's migrate and make commands.
    DatabaseServiceProvider::class,
    // laravel/mcp validates tool input with Laravel's validator, which Laravel Zero does not register by itself.
    TranslationServiceProvider::class,
    ValidationServiceProvider::class,
];
