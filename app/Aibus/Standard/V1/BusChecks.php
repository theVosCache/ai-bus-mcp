<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * Every check on a message before it is posted, in one place: the standard (StandardRules), the thread rules (who
 * may post what, in which state), secrets, the body size of the bus, nothing addressed to yourself and the chain
 * depth of tasks. Plain functions: what they need about the bus is passed in.
 */
final readonly class BusChecks
{
    /** A task made from a task made from a task ... at most this deep. */
    public const int MAX_CHAIN_DEPTH = 3;

    /**
     * The secret patterns from mdvrc's NoteChecks (copied, not shared).
     *
     * @var list<string>
     */
    private const array SECRET_PATTERNS = [
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
        '/\bAKIA[0-9A-Z]{16}\b/',
        '/\bgh[pousr]_[A-Za-z0-9]{30,}\b/',
        '/\bgithub_pat_[A-Za-z0-9_]{20,}\b/',
        '/\bsk-[A-Za-z0-9_-]{20,}\b/',
        '/\bxox[abprs]-[A-Za-z0-9-]{10,}\b/',
        '/\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\./',
        '/\b(?:password|passwd|pwd|secret|api[_ -]?key|access[_ -]?token|auth[_ -]?token|token)\b\s*(?:is|=|:)\s*["\']?[^\s"\']{6,}/i',
        '#://[^/\s:@]+:[^/\s@]{3,}@#',
    ];

    public function __construct(private MessageFormat $format = new MessageFormat) {}

    /**
     * @param  ?Thread  $thread  the thread of the id the message carries; null when no message has that id
     * @param  ?int  $referencedDepth  for a TASK: the deepest chain depth of the tasks it lists in REFS:, or null
     * @return list<string> why the message cannot be posted; empty when it can
     */
    public function check(Message $message, BusKind $bus, ?Thread $thread = null, ?int $referencedDepth = null): array
    {
        $problems = StandardRules::problems($message);

        if ($message->type->hasThread() && $message->id !== null) {
            if ($thread === null) {
                if (! $message->isOpening()) {
                    $problems[] = "There is no message {$message->id} on this bus to reply to.";
                }
            } elseif ($message->isOpening() && $message->type !== MessageType::Fyi) {
                $problems[] = "There is already a message {$message->id} on this bus.";
            } else {
                array_push($problems, ...$thread->problemsFor($message));
            }
        }

        if (self::looksLikeSecret($this->format->render($message))) {
            $problems[] = 'This looks like it contains a secret (a key, token or password). Nothing was posted. Leave the secret out, or say where it is kept instead (for example the 1Password item by name).';
        }

        $length = mb_strlen($message->body);
        if ($length > $bus->maxBody()) {
            $problems[] = "The body is {$length} characters; at most {$bus->maxBody()} on this bus. Put the rest somewhere else (an issue, a PR, a note) and link it in REFS:.";
        }

        $writer = $message->writer();
        if ($writer !== null && $writer->equals($message->addressedTo)) {
            $problems[] = 'A message cannot be addressed to its own writer.';
        }

        if ($message->type === MessageType::Task && self::chainDepth($referencedDepth) > self::MAX_CHAIN_DEPTH) {
            $problems[] = 'This task comes from a chain of tasks more than '.self::MAX_CHAIN_DEPTH.' deep. Ask your user before handing work on any further.';
        }

        return array_values(array_unique($problems));
    }

    /**
     * The chain depth of a new task: 0 when it lists no task in REFS:, otherwise one more than the deepest it lists.
     */
    public static function chainDepth(?int $referencedDepth): int
    {
        return $referencedDepth === null ? 0 : $referencedDepth + 1;
    }

    public static function looksLikeSecret(string $text): bool
    {
        foreach (self::SECRET_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
