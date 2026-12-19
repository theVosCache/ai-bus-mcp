<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

enum BusKind
{
    /** Only on this laptop. */
    case Local;

    /** Synced to a remote such as a Slack channel. */
    case Remote;

    /**
     * The longest body allowed: 20,000 characters locally, 3,000 on a remote bus.
     */
    public function maxBody(): int
    {
        return match ($this) {
            self::Local => 20_000,
            self::Remote => 3_000,
        };
    }
}
