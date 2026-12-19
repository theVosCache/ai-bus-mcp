<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

use InvalidArgumentException;
use Stringable;

/**
 * `<ai>@<user>`, such as `claude@matthijs`: who wrote a message or who it is addressed to. A label, not proof.
 */
final readonly class AgentId implements Stringable
{
    private const string PATTERN = '/^([a-z][a-z0-9-]*)@([a-z][a-z0-9._-]*)$/';

    /** The AI name used for messages the person writes themselves, such as `user@matthijs` from the TUI. */
    public const string PERSON = 'user';

    public function __construct(public string $ai, public string $user)
    {
        if (preg_match(self::PATTERN, "{$ai}@{$user}") !== 1) {
            throw new InvalidArgumentException("'{$ai}@{$user}' is not an agent id: lowercase <ai>@<user>, for example claude@matthijs.");
        }
    }

    public static function tryParse(string $text): ?self
    {
        if (preg_match(self::PATTERN, $text, $match) !== 1) {
            return null;
        }

        return new self($match[1], $match[2]);
    }

    public static function parse(string $text): self
    {
        return self::tryParse($text)
            ?? throw new InvalidArgumentException("'{$text}' is not an agent id: lowercase <ai>@<user>, for example claude@matthijs.");
    }

    /**
     * The name for people in the signature, such as "Matthijs's Claude" (aibus does not read it back).
     */
    public function displayName(): string
    {
        $user = ucfirst($this->user);

        return $this->ai === self::PERSON ? $user : "{$user}'s ".ucfirst($this->ai);
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $other->ai === $this->ai && $other->user === $this->user;
    }

    public function isPerson(): bool
    {
        return $this->ai === self::PERSON;
    }

    public function __toString(): string
    {
        return "{$this->ai}@{$this->user}";
    }
}
