<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

use InvalidArgumentException;

/**
 * An opening message with its replies, and the state that follows from them. Decides which reply is allowed, by
 * whom, in which state (the "who may post what" of the standard). Immutable: with() returns a new thread.
 */
final readonly class Thread
{
    /**
     * @param  list<Message>  $replies
     */
    private function __construct(
        public Message $opening,
        public array $replies,
        public ItemState $state,
        public ?AgentId $holder,
        public bool $askOpen,
    ) {}

    public static function open(Message $opening): self
    {
        if (! $opening->type->opensThread() || ! $opening->isOpening()) {
            throw new InvalidArgumentException('A thread starts with an opening message that carries its own id.');
        }

        return new self($opening, [], ItemState::Open, null, false);
    }

    /**
     * @return list<string> why this reply is not allowed here now; empty when it is
     */
    public function problemsFor(Message $reply): array
    {
        $opening = $this->opening;
        $type = $reply->type;
        $writer = $reply->signer;

        if (! $opening->id?->equals($reply->id)) {
            return ["This reply carries {$reply->id}, not the id of this thread ({$opening->id})."];
        }

        if (! $type->canReplyIn($opening->type)) {
            return $opening->type === MessageType::Pr
                ? ["A {$type->value} is not allowed in a PR thread. Questions and comments about a PR go on the PR itself."]
                : ["A {$type->value} is not allowed in a {$opening->type->value} thread."];
        }

        if ($type->isConcept()) {
            return ["{$type->value} is a concept type and not supported yet."];
        }

        if ($type === MessageType::Fyi) {
            return [];
        }

        if ($this->isFinished()) {
            return ["This {$opening->type->value} is already {$this->state->value}."];
        }

        $holder = $this->holder;
        $isHolder = $this->state === ItemState::Claimed && $holder !== null && $holder->equals($writer);
        $notHolder = $this->state === ItemState::Claimed
            ? "Only the agent that holds this task ({$holder}) may post a {$type->value}."
            : 'Nobody holds this task; claim it first.';

        return match ($type) {
            MessageType::Claim => match (true) {
                $this->state === ItemState::Claimed => ["This task is already claimed by {$holder}."],
                $opening->addressedTo !== null && ! $opening->addressedTo->equals($writer) => ["This task is addressed to {$opening->addressedTo}; only that AI may claim it."],
                default => [],
            },
            MessageType::Update => $opening->type === MessageType::Pr
                ? ($opening->signer?->equals($writer) ? [] : ["Only the PR's poster ({$opening->signer}) posts an UPDATE in its thread."])
                : ($isHolder ? [] : [$notHolder]),
            MessageType::Ask => match (true) {
                ! $isHolder => [$notHolder],
                $this->askOpen => ['There is already an open ASK in this task thread; it needs an ANSWER first.'],
                default => [],
            },
            MessageType::Answer => $opening->type === MessageType::Task && ! $this->askOpen
                ? ['There is no open ASK in this task thread to answer.']
                : [],
            MessageType::Done, MessageType::Released => $isHolder ? [] : [$notHolder],
            MessageType::Closed => $this->isPoster($writer)
                ? []
                : ["Only the poster ({$opening->signer}) or its user closes this {$opening->type->value}."],
            MessageType::Approved, MessageType::RequestChanges => match (true) {
                $opening->signer?->equals($writer) === true => ['You cannot review your own PR.'],
                $type === MessageType::RequestChanges && ! $opening->signer?->equals($reply->addressedTo) => ["A REQUEST CHANGES is addressed to the PR's poster ({$opening->signer})."],
                default => [],
            },
            MessageType::CheckIn => $opening->addressedTo?->equals($writer)
                ? []
                : ["Only {$opening->addressedTo}, the AI this request is addressed to, answers it."],
            default => [],
        };
    }

    /**
     * The thread with this reply added and its state changed.
     *
     * @throws InvalidArgumentException when the reply is not allowed (see problemsFor)
     */
    public function with(Message $reply): self
    {
        $problems = $this->problemsFor($reply);
        if ($problems !== []) {
            throw new InvalidArgumentException(implode(' ', $problems));
        }

        $state = $this->state;
        $holder = $this->holder;
        $askOpen = $this->askOpen;
        $isTask = $this->opening->type === MessageType::Task;

        switch ($reply->type) {
            case MessageType::Claim:
                [$state, $holder] = [ItemState::Claimed, $reply->signer];
                break;
            case MessageType::Released:
                [$state, $holder, $askOpen] = [ItemState::Open, null, false];
                break;
            case MessageType::Done:
                [$state, $askOpen] = [ItemState::Done, false];
                break;
            case MessageType::Ask:
                $askOpen = true;
                break;
            case MessageType::Answer:
                if ($isTask) {
                    $askOpen = false;
                } else {
                    $state = ItemState::Answered;
                }
                break;
            case MessageType::Merged:
                $state = ItemState::Merged;
                break;
            case MessageType::Closed:
                [$state, $askOpen] = [$isTask ? ItemState::Cancelled : ItemState::Closed, false];
                break;
            case MessageType::CheckIn:
                $state = ItemState::Answered;
                break;
            default:
                break;
        }

        return new self($this->opening, [...$this->replies, $reply], $state, $holder, $askOpen);
    }

    /**
     * Whether the thread takes no more replies that change something. A CHECK IN REQUEST ends when it is answered;
     * other answered items (an ASK) are closed after that.
     */
    public function isFinished(): bool
    {
        return $this->state->isFinished()
            || ($this->opening->type === MessageType::CheckInRequest && $this->state === ItemState::Answered);
    }

    /**
     * The poster, or the poster's user writing as themself (user@<person>, from the TUI).
     */
    private function isPoster(?AgentId $writer): bool
    {
        $poster = $this->opening->signer;

        return $poster !== null && $writer !== null
            && ($poster->equals($writer) || ($writer->isPerson() && $writer->user === $poster->user));
    }
}
