<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

final class StatusMessage
{
    private const int DURATION_SECONDS = 3;

    private ?string $text = null;

    private bool $isError = false;

    private float $expiresAt = 0.0;

    public function set(string $text, bool $isError = false, ?float $now = null): void
    {
        $this->text = $text;
        $this->isError = $isError;
        $this->expiresAt = ($now ?? microtime(true)) + self::DURATION_SECONDS;
    }

    public function text(): ?string
    {
        return $this->text;
    }

    public function isError(): bool
    {
        return $this->isError;
    }

    /**
     * @return bool true when a message was just removed, so the screen must be redrawn
     */
    public function clearExpired(?float $now = null): bool
    {
        if ($this->text === null || ($now ?? microtime(true)) < $this->expiresAt) {
            return false;
        }

        $this->text = null;

        return true;
    }
}
