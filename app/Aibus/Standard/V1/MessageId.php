<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

use Closure;
use InvalidArgumentException;
use Stringable;

/**
 * The id of an opening message: a two-letter prefix per type, `-`, and 6 uppercase letters or digits (`TK-A1B2C3`).
 * Replies carry the id of the opening message they belong to.
 */
final readonly class MessageId implements Stringable
{
    private const string PATTERN = '/^(TK|AS|FY|PR|CK)-[A-Z0-9]{6}$/';

    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    public function __construct(public string $value)
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidArgumentException("'{$value}' is not a message id, such as TK-A1B2C3.");
        }
    }

    public static function tryParse(string $text): ?self
    {
        return preg_match(self::PATTERN, $text) === 1 ? new self($text) : null;
    }

    /**
     * A new id for an opening message. Whether it is unique on the bus is the store's business.
     *
     * @param  (Closure(int, int): int)|null  $randomInt  for tests; random_int by default
     */
    public static function generate(MessageType $type, ?Closure $randomInt = null): self
    {
        $prefix = $type->idPrefix()
            ?? throw new InvalidArgumentException("A {$type->value} does not open a thread and has no id of its own.");

        $randomInt ??= random_int(...);
        $last = strlen(self::ALPHABET) - 1;
        $suffix = '';

        for ($i = 0; $i < 6; $i++) {
            $suffix .= self::ALPHABET[$randomInt(0, $last)];
        }

        return new self("{$prefix}-{$suffix}");
    }

    /**
     * The type of the opening message this id belongs to.
     */
    public function type(): MessageType
    {
        return MessageType::fromIdPrefix(substr($this->value, 0, 2))
            ?? throw new InvalidArgumentException("Unknown id prefix in {$this->value}.");
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $other->value === $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
