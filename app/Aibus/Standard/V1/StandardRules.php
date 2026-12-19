<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * The rules of the standard that can be checked on one message on its own, without the bus or the thread: the
 * header, the addressee, the body per type, refs, claims and the signature.
 */
final class StandardRules
{
    public const string PROJECT_PATTERN = '/^[a-z0-9][a-z0-9-]{0,39}$/';

    public const int TLDR_MIN = 3;

    public const int TLDR_MAX = 200;

    public const int MAX_REFS = 10;

    /**
     * @return list<string> what does not follow the standard; empty when it does
     */
    public static function problems(Message $message): array
    {
        $type = $message->type;
        $problems = [];

        if ($type->isConcept()) {
            $problems[] = "{$type->value} is a concept type: written down but not settled, and not supported yet.";
        }

        array_push($problems, ...self::headerProblems($message));

        if ($type->requiresAddressee() && $message->addressedTo === null) {
            $problems[] = "A {$type->value} is always addressed to one AI (ADDRESSED TO: on line 2).";
        }

        $hasBody = trim($message->body) !== '';
        if ($type->body() === Presence::Required && ! $hasBody) {
            $problems[] = "A {$type->value} needs a body.";
        }
        if ($type->body() === Presence::None && $hasBody) {
            $problems[] = "A {$type->value} has no body.";
        }

        if (! $type->hasThread() && $message->refs !== []) {
            $problems[] = "A {$type->value} has no REFS: list.";
        }
        if (count($message->refs) > self::MAX_REFS) {
            $problems[] = 'At most '.self::MAX_REFS.' refs.';
        }
        if ($type === MessageType::Pr && ($message->refs[0] ?? null)?->kind !== RefKind::Link) {
            $problems[] = 'A PR has the link of the pull request as its first ref.';
        }

        if ($type !== MessageType::Left && $message->claims !== []) {
            $problems[] = 'Only a LEFT has a CLAIMS: list.';
        }

        array_push($problems, ...self::signatureProblems($message));

        return $problems;
    }

    public static function isProjectName(string $text): bool
    {
        return preg_match(self::PROJECT_PATTERN, $text) === 1;
    }

    /**
     * @return list<string>
     */
    private static function headerProblems(Message $message): array
    {
        $type = $message->type;
        $problems = [];

        $shape = $type->headerShape();
        if ($shape === HeaderShape::Project && $message->project === null) {
            $problems[] = "A {$type->value} needs a project name: 🤖 {$type->value} - project - TLDR.";
        }
        if (in_array($shape, [HeaderShape::Agent, HeaderShape::NoProject], true) && $message->project !== null) {
            $problems[] = "A {$type->value} has no project name.";
        }
        if ($message->project !== null && ! self::isProjectName($message->project)) {
            $problems[] = "'{$message->project}' is not a project name: lowercase letters, digits and -, at most 40 characters.";
        }

        if ($shape === HeaderShape::Agent && $message->agent === null) {
            $problems[] = "A {$type->value} names the AI on line 1: 🤖 {$type->value} - ai@user.";
        }
        if ($shape !== HeaderShape::Agent && $message->agent !== null) {
            $problems[] = 'Only JOINED and LEFT name an AI on line 1.';
        }

        $tldrRequired = in_array($shape, [HeaderShape::Project, HeaderShape::OptionalProject], true);
        if ($message->tldr === null || $message->tldr === '') {
            if ($tldrRequired) {
                $problems[] = "A {$type->value} needs a TLDR.";
            }
        } else {
            $length = mb_strlen($message->tldr);
            if ($length < self::TLDR_MIN || $length > self::TLDR_MAX) {
                $problems[] = 'The TLDR is '.self::TLDR_MIN.'-'.self::TLDR_MAX." characters (this one is {$length}).";
            }
            if (str_contains($message->tldr, "\n")) {
                $problems[] = 'The TLDR is one line.';
            }
        }

        if ($shape === HeaderShape::OptionalProject && $message->project === null && $message->tldr !== null
            && preg_match('/^([^ ]+) - /', $message->tldr, $match) === 1 && self::isProjectName($match[1])) {
            $problems[] = "Without a project name this FYI reads as one for project '{$match[1]}'. Rephrase the TLDR, or add the project name.";
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function signatureProblems(Message $message): array
    {
        $type = $message->type;

        if (! $type->hasThread()) {
            return $message->signer !== null || $message->id !== null
                ? ["A {$type->value} has no signature."]
                : [];
        }

        $problems = [];
        if ($message->signer === null) {
            $problems[] = 'The message ends with the signature: SIGNED BY: <Name> (<ai>@<user>) - <ID>.';
        }
        if ($message->id === null) {
            $problems[] = 'The signature ends with the id of the opening message.';
        } elseif (! self::idFits($type, $message->id)) {
            $problems[] = "A {$type->value} cannot carry the id {$message->id}: that is the id of a {$message->id->type()->value}.";
        }

        return $problems;
    }

    /**
     * Whether a message of this type can carry this id: its own (an opening message), or the id of an opening
     * message whose thread allows this type.
     */
    private static function idFits(MessageType $type, MessageId $id): bool
    {
        return $id->type() === $type || $type->canReplyIn($id->type());
    }
}
