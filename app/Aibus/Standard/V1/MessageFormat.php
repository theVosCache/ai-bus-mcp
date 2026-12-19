<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * Writes a message as text and reads text back, as standard v1 describes:
 *
 *     🤖 TYPE - Project name - TLDR
 *     ADDRESSED TO: <ai>@<user>
 *     <body>
 *     REFS:
 *     - <ref>
 *
 *     SIGNED BY: <Name> (<ai>@<user>) - <ID>
 *
 * Reading anchors from the bottom: the signature is the last line, the refs the last `- ` block above it, and
 * `ADDRESSED TO:` only counts on line 2, so the body is free text.
 */
final class MessageFormat
{
    public const string MARK = '🤖';

    public const string SEPARATOR = ' - ';

    private const string ADDRESSED = 'ADDRESSED TO: ';

    private const string REFS = 'REFS:';

    private const string CLAIMS = 'CLAIMS:';

    private const string SIGNED = 'SIGNED BY: ';

    public function render(Message $message): string
    {
        $lines = [$this->renderHeader($message)];

        if ($message->addressedTo !== null) {
            $lines[] = self::ADDRESSED.$message->addressedTo;
        }

        if ($message->claims !== []) {
            $lines[] = self::CLAIMS;
            foreach ($message->claims as $claim) {
                $lines[] = "- {$claim}";
            }
        }

        if (trim($message->body) !== '') {
            $lines[] = trim($message->body, "\n");
        }

        if ($message->refs !== []) {
            $lines[] = self::REFS;
            foreach ($message->refs as $ref) {
                $lines[] = '- '.$ref->render();
            }
        }

        if ($message->signer !== null || $message->id !== null) {
            $lines[] = '';
            $lines[] = self::SIGNED.$message->signer?->displayName()." ({$message->signer}) - {$message->id}";
        }

        return implode("\n", $lines);
    }

    public function parse(string $text): ParsedMessage
    {
        $text = rtrim(str_replace(["\r\n", "\r"], "\n", $text));
        $lines = explode("\n", $text);

        if (! str_starts_with($lines[0], self::MARK.' ')) {
            return new ParsedMessage($text, Compliance::Person);
        }

        $header = mb_substr($lines[0], mb_strlen(self::MARK) + 1);
        [$typeText, $rest] = array_pad(explode(self::SEPARATOR, $header, 2), 2, null);
        $type = MessageType::tryFrom(trim((string) $typeText));

        if ($type === null) {
            return new ParsedMessage($text, Compliance::NotStandard, problems: ["'{$typeText}' is not a message type of the standard."]);
        }

        $problems = [];
        $parts = ['project' => null, 'tldr' => null, 'agent' => null];

        switch ($type->headerShape()) {
            case HeaderShape::Project:
                [$parts['project'], $parts['tldr']] = array_pad(explode(self::SEPARATOR, (string) $rest, 2), 2, null);
                break;
            case HeaderShape::OptionalProject:
                $split = explode(self::SEPARATOR, (string) $rest, 2);
                if (count($split) === 2 && StandardRules::isProjectName($split[0])) {
                    [$parts['project'], $parts['tldr']] = $split;
                } else {
                    $parts['tldr'] = $rest;
                }
                break;
            case HeaderShape::Agent:
                [$agentText, $parts['tldr']] = array_pad(explode(self::SEPARATOR, (string) $rest, 2), 2, null);
                $parts['agent'] = AgentId::tryParse((string) $agentText);
                if ($parts['agent'] === null && $agentText !== null) {
                    $problems[] = "'{$agentText}' is not an agent id (ai@user).";
                }
                break;
            case HeaderShape::NoProject:
                $parts['tldr'] = $rest;
                break;
        }

        // The signature: the last line, with one empty line above it.
        $end = count($lines);
        $signer = null;
        $id = null;
        if ($type->hasThread()) {
            $last = $lines[$end - 1];
            if ($end > 1 && str_starts_with($last, self::SIGNED)) {
                if (preg_match('/^SIGNED BY: .+ \(([^()\s]+)\) - (\S+)$/', $last, $match) === 1) {
                    $signer = AgentId::tryParse($match[1]);
                    $id = MessageId::tryParse($match[2]);
                    if ($signer === null) {
                        $problems[] = "'{$match[1]}' in the signature is not an agent id (ai@user).";
                    }
                    if ($id === null) {
                        $problems[] = "'{$match[2]}' in the signature is not a message id.";
                    }
                } else {
                    $problems[] = 'The signature reads: SIGNED BY: <Name> (<ai>@<user>) - <ID>.';
                }
                $end--;
                if ($end < 2 || $lines[$end - 1] !== '') {
                    $problems[] = 'The signature has one empty line above it.';
                } else {
                    $end--;
                }
            }
        }

        // Line 2: ADDRESSED TO.
        $start = 1;
        $addressedTo = null;
        if ($start < $end && str_starts_with($lines[$start], self::ADDRESSED)) {
            $addressee = substr($lines[$start], strlen(self::ADDRESSED));
            $addressedTo = AgentId::tryParse($addressee);
            if ($addressedTo === null) {
                $problems[] = "'{$addressee}' after ADDRESSED TO: is not one agent id (ai@user).";
            }
            $start++;
        }

        // CLAIMS: only on LEFT, right below line 1 (and ADDRESSED TO).
        $claims = [];
        if ($type === MessageType::Left && $start < $end && $lines[$start] === self::CLAIMS) {
            $start++;
            while ($start < $end && str_starts_with($lines[$start], '- ')) {
                $claim = substr($lines[$start], 2);
                $claimId = MessageId::tryParse($claim);
                if ($claimId === null) {
                    $problems[] = "'{$claim}' under CLAIMS: is not a task id.";
                } else {
                    $claims[] = $claimId;
                }
                $start++;
            }
        }

        // REFS: the last block of `- ` lines, right above the signature.
        $refs = [];
        $bodyEnd = $end;
        $first = $end;
        while ($first > $start && str_starts_with($lines[$first - 1], '- ')) {
            $first--;
        }
        if ($first < $end && $first > $start && $lines[$first - 1] === self::REFS) {
            foreach (array_slice($lines, $first, $end - $first) as $line) {
                $refText = substr($line, 2);
                $ref = Ref::tryParse($refText);
                if ($ref === null) {
                    $problems[] = "'{$refText}' is not a ref: an issue (KEY - TITLE - LINK), a repo (<repo>[:<path>] - LINK), a link or a message id.";
                } else {
                    $refs[] = $ref;
                }
            }
            $bodyEnd = $first - 1;
        }

        $body = trim(implode("\n", array_slice($lines, $start, max(0, $bodyEnd - $start))), "\n");

        $message = new Message(
            type: $type,
            project: $parts['project'],
            tldr: $parts['tldr'],
            agent: $parts['agent'],
            addressedTo: $addressedTo,
            body: $body,
            refs: $refs,
            claims: $claims,
            signer: $signer,
            id: $id,
        );

        $problems = array_values(array_unique([...$problems, ...StandardRules::problems($message)]));

        return new ParsedMessage(
            $text,
            $problems === [] ? Compliance::Standard : Compliance::NotStandard,
            $message,
            $problems,
        );
    }

    private function renderHeader(Message $message): string
    {
        $parts = [self::MARK.' '.$message->type->value];

        if ($message->agent !== null) {
            $parts[] = (string) $message->agent;
        }
        if ($message->project !== null) {
            $parts[] = $message->project;
        }
        if ($message->tldr !== null && $message->tldr !== '') {
            $parts[] = $message->tldr;
        }

        return implode(self::SEPARATOR, $parts);
    }
}
