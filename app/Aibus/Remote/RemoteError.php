<?php

declare(strict_types=1);

namespace App\Aibus\Remote;

use RuntimeException;

/**
 * A remote call that failed. `final` means the remote refused this message for good (it breaks the standard, a
 * thread rule, or its id is taken); anything else (unreachable, rate limited, a credentials or access problem) keeps
 * the message queued to try again. `wrong_version` with a `standard` means the bus is on that version of the message
 * standard there: aibus moves along and sends the message again. `unreachable` means no answer came: the message may have arrived anyway.
 */
final class RemoteError extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(
        string $message,
        public readonly string $errorCode = 'unreachable',
        public readonly array $problems = [],
        public readonly bool $final = false,
        public readonly ?int $standard = null,
    ) {
        parent::__construct($message);
    }

    public static function unreachable(string $why): self
    {
        return new self("The remote cannot be reached: {$why}");
    }
}
