<?php

use App\Providers\AppServiceProvider;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationServiceProvider;

return [
    AppServiceProvider::class,
    // laravel/mcp validates tool input with Laravel's validator, which Laravel Zero does not register by itself.
    TranslationServiceProvider::class,
    ValidationServiceProvider::class,
];
