<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * The message types of standard v1 (docs/standard/v1/types). Which messages open a thread, which replies a thread
 * allows, and what line 1 and the body look like per type.
 */
enum MessageType: string
{
    case Task = 'TASK';
    case Ask = 'ASK';
    case Fyi = 'FYI';
    case Pr = 'PR';
    case Joined = 'JOINED';
    case Left = 'LEFT';
    case CheckInRequest = 'CHECK IN REQUEST';
    case CheckIn = 'CHECK IN';
    case Claim = 'CLAIM';
    case Update = 'UPDATE';
    case Done = 'DONE';
    case Failed = 'FAILED';
    case Released = 'RELEASED';
    case Answer = 'ANSWER';
    case Approved = 'APPROVED';
    case RequestChanges = 'REQUEST CHANGES';
    case Merged = 'MERGED';
    case Closed = 'CLOSED';

    /**
     * The id prefix of a type that opens a thread; null for a type that never does.
     */
    public function idPrefix(): ?string
    {
        return match ($this) {
            self::Task => 'TK',
            self::Ask => 'AS',
            self::Fyi => 'FY',
            self::Pr => 'PR',
            self::CheckInRequest => 'CK',
            default => null,
        };
    }

    public static function fromIdPrefix(string $prefix): ?self
    {
        foreach (self::cases() as $type) {
            if ($type->idPrefix() === $prefix) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Whether this type can start a thread. JOINED and LEFT are new messages too, but have no thread.
     */
    public function opensThread(): bool
    {
        return $this->idPrefix() !== null;
    }

    /**
     * JOINED and LEFT have no thread: no id, no signature, no replies.
     */
    public function hasThread(): bool
    {
        return $this !== self::Joined && $this !== self::Left;
    }

    /**
     * Whether this type may be posted as a reply in the thread of an opening message of the given type.
     */
    public function canReplyIn(self $opening): bool
    {
        return in_array($this, match ($opening) {
            self::Task => [
                self::Claim, self::Update, self::Ask, self::Answer, self::Done, self::Failed, self::Released,
                self::Fyi, self::Closed,
            ],
            self::Ask => [self::Answer, self::Fyi, self::Closed],
            self::Fyi => [self::Fyi, self::Closed],
            self::Pr => [self::Approved, self::RequestChanges, self::Update, self::Merged, self::Closed],
            self::CheckInRequest => [self::CheckIn],
            default => [],
        }, true);
    }

    public function headerShape(): HeaderShape
    {
        return match ($this) {
            self::Fyi => HeaderShape::OptionalProject,
            self::Joined, self::Left => HeaderShape::Agent,
            self::CheckInRequest, self::CheckIn => HeaderShape::NoProject,
            default => HeaderShape::Project,
        };
    }

    public function body(): Presence
    {
        return match ($this) {
            self::Task, self::Ask, self::Pr, self::Done, self::Failed, self::Released, self::Answer,
            self::RequestChanges => Presence::Required,
            self::Joined, self::Left, self::CheckInRequest, self::CheckIn => Presence::None,
            default => Presence::Optional,
        };
    }

    /**
     * Types that are always addressed to one AI; without ADDRESSED TO they do not follow the standard.
     */
    public function requiresAddressee(): bool
    {
        return $this === self::RequestChanges || $this === self::CheckInRequest;
    }

    /**
     * A concept type is written down but not settled and not built (FAILED).
     */
    public function isConcept(): bool
    {
        return $this === self::Failed;
    }
}
