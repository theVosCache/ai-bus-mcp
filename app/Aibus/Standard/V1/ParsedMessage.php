<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * The result of reading a text: the message (when line 1 has a known type), whether it follows the standard, and
 * what does not.
 */
final readonly class ParsedMessage
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(
        public string $text,
        public Compliance $compliance,
        public ?Message $message = null,
        public array $problems = [],
    ) {}

    public function followsStandard(): bool
    {
        return $this->compliance === Compliance::Standard;
    }
}
