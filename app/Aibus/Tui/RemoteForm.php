<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use TheVosCache\McpSuite\Tui\TextInput;

/**
 * The form of a bus's remote settings in the bus view: the driver, whether the bus is new on the remote, one field per
 * setting (the first one for a connect line), their inputs and values before editing, and the focused field.
 */
final class RemoteForm
{
    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, TextInput>  $inputs
     * @param  array<string, string>  $original
     */
    public function __construct(
        public readonly string $driver,
        public readonly bool $new,
        public readonly array $fields,
        public readonly array $inputs,
        public readonly array $original,
        public int $focus = 0,
    ) {}
}
