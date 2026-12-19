<?php

declare(strict_types=1);

namespace App\Aibus\Bus;

use RuntimeException;

/**
 * A request the bus refuses or cannot do. The code is a word clients can act on (invalid, not_found, refused,
 * not_standard, unavailable); the message is a plain sentence for the AI or the user.
 */
final class BusException extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public readonly string $errorCode, string $message, public readonly array $problems = [])
    {
        parent::__construct($message);
    }

    public static function notFound(string $message): self
    {
        return new self('not_found', $message);
    }

    public static function invalid(string $message): self
    {
        return new self('invalid', $message);
    }

    public static function unavailable(string $message): self
    {
        return new self('unavailable', $message);
    }

    public static function refused(string $message): self
    {
        return new self('refused', $message);
    }

    /**
     * @param  list<string>  $problems
     */
    public static function notStandard(array $problems): self
    {
        return new self('not_standard', 'Nothing was posted: '.implode(' ', $problems), $problems);
    }
}
