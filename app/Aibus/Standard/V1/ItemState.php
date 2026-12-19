<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * The state of an opening message (an item). Which states a type has:
 *
 * - TASK: open → claimed → done; claimed → open (RELEASED); open or claimed → cancelled (CLOSED).
 * - ASK: open → answered → closed; open → closed.
 * - FYI: open → closed.
 * - PR: open → merged or closed.
 * - CHECK IN REQUEST: open → answered, which finishes it (see Thread::isFinished).
 */
enum ItemState: string
{
    case Open = 'open';
    case Claimed = 'claimed';
    case Done = 'done';
    case Cancelled = 'cancelled';
    case Answered = 'answered';
    case Closed = 'closed';
    case Merged = 'merged';

    /**
     * A finished item takes no more replies that change something (an FYI reply is still allowed).
     */
    public function isFinished(): bool
    {
        return in_array($this, [self::Done, self::Cancelled, self::Closed, self::Merged], true);
    }
}
