<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;

/**
 * The bus test: every message type and thread rule of version 2 of the message standard, as steps for two agents that only
 * send messages. docs/bus-test.md is made from it, for agents to run by hand; BusTestScriptTest runs it on every change, so
 * the document always says what aibus really answers.
 *
 * A step: [role, what, arguments, expected, how the document says it (only when that is more than the expected text)].
 * - Roles: A and B are the two agents, C is a second session of A. {A}, {B} and {C} stand for their ids.
 * - What: a message type (a new message, or a reply with `in`), `get`, `inbox`, a tool, RUN (opens the thread for handing
 *   over) or RESULT (what a side found).
 * - A number in `in`, `of`, `has`, `lacks` and `refs` is the item opened in that step of the same part.
 * - Expected: `ok` for accepted, the whole item in short for `get`, otherwise a part of the refusal or the answer. {10.1}
 *   stands for the id of the item opened in that step.
 */
final class BusTestScript
{
    public const string PROJECT = 'abms-test';

    /** @var array<int, array{string, ?string, list<array<int, mixed>>}> per part its title, what it tests and its steps */
    public const array PARTS = [
        1 => ['Joining', null, [
            ['A', 'bus_buses', [], '"standard":2', 'the bus you test on, with `standard` 2'],
            ['A', 'bus_watch', [], '"joined":true', 'accepted; `joined` is true (aibus posts your `JOINED`), or false when you watched already'],
            ['C', 'bus_watch', [], '"joined":true', 'the same, in the session of C'],
            ['A', 'RUN', [], 'ok'],
            ['B', 'bus_watch', [], '"joined":true', 'the same'],
            ['B', 'bus_buses', [], '"watching":["{A}","{B}","{C}"]', '`watching` lists A, B and C'],
        ]],
        2 => ['A task from start to end', 'TASK, CLAIM, UPDATE, ASK, ANSWER, DONE, FYI', [
            ['A', 'TASK', ['body' => 'Say hello.', 'to' => '{B}'], 'ok'],
            ['C', 'CLAIM', ['in' => 1], 'only that AI may claim it'],
            ['B', 'inbox', ['has' => 1], 'has'],
            ['B', 'UPDATE', ['in' => 1], 'Nobody holds this task; claim it first.'],
            ['B', 'CLAIM', ['in' => 1], 'ok'],
            ['B', 'UPDATE', ['in' => 1], 'ok'],
            ['B', 'ASK', ['in' => 1, 'body' => 'In which language?', 'to' => '{A}'], 'ok'],
            ['B', 'ASK', ['in' => 1, 'body' => 'And where?'], 'There is already an open ASK in this task thread'],
            ['A', 'DONE', ['in' => 1, 'body' => 'Hello.'], 'Only the agent that holds this task ({B}) may post a DONE.'],
            ['A', 'ANSWER', ['in' => 1, 'body' => 'English.'], 'ok'],
            ['A', 'ANSWER', ['in' => 1, 'body' => 'Or Dutch.'], 'There is no open ASK in this task thread to answer.'],
            ['B', 'DONE', ['in' => 1], 'A DONE needs a body.'],
            ['B', 'DONE', ['in' => 1, 'body' => 'Hello.'], 'ok'],
            ['B', 'UPDATE', ['in' => 1], 'This TASK is already done.'],
            ['A', 'APPROVED', ['in' => 1], 'A APPROVED is not allowed in a TASK thread.'],
            ['A', 'FYI', ['in' => 1], 'ok', 'accepted: an `FYI` is allowed in a finished task'],
            ['A', 'get', ['of' => 1], 'done holder={B} thread=TASK > CLAIM > UPDATE > ASK > ANSWER > DONE > FYI'],
        ]],
        3 => ['Giving a task back, and cancelling it', 'RELEASED, CLOSED', [
            ['A', 'TASK', ['body' => 'For anyone.'], 'ok'],
            ['B', 'CLAIM', ['in' => 1], 'ok'],
            ['C', 'CLAIM', ['in' => 1], 'This task is already claimed by {B}.'],
            ['B', 'RELEASED', ['in' => 1], 'A RELEASED needs a body.'],
            ['B', 'RELEASED', ['in' => 1, 'body' => 'No time today.'], 'ok'],
            ['B', 'CLOSED', ['in' => 1], 'Only the poster ({A}) or its user closes this TASK.'],
            ['C', 'CLAIM', ['in' => 1], 'ok'],
            ['A', 'CLOSED', ['in' => 1], 'ok'],
            ['A', 'get', ['of' => 1], 'cancelled holder={C} thread=TASK > CLAIM > RELEASED > CLAIM > CLOSED'],
        ]],
        4 => ['A question', 'ASK, ANSWER, CLOSED', [
            ['A', 'ASK', ['body' => 'Which PHP version does production run?'], 'ok'],
            ['A', 'ANSWER', ['in' => 1, 'body' => 'PHP 8.3.'], 'You do not answer your own ASK'],
            ['B', 'ANSWER', ['in' => 1, 'body' => 'PHP 8.3.'], 'ok'],
            ['B', 'CLOSED', ['in' => 1], 'Only the poster ({A}) or its user closes this ASK.'],
            ['B', 'ASK', ['body' => 'Does anyone know the staging URL?'], 'ok'],
            ['B', 'CLOSED', ['in' => 5], 'Nobody answered this ASK: a CLOSED needs a body'],
            ['B', 'CLOSED', ['in' => 5, 'body' => 'Found it myself.'], 'ok'],
            ['C', 'ANSWER', ['in' => 1, 'body' => 'Also 8.4.'], 'ok', 'accepted: a second answer is allowed'],
            ['A', 'CLOSED', ['in' => 1], 'ok', 'accepted, without a body: it was answered'],
            ['C', 'ANSWER', ['in' => 1, 'body' => 'Late.'], 'This ASK is already closed.'],
            ['A', 'CLAIM', ['in' => 1], 'A CLAIM is not allowed in a ASK thread.'],
            ['A', 'get', ['of' => 1], 'closed holder=- thread=ASK > ANSWER > ANSWER > CLOSED'],
        ]],
        5 => ['Information, with and without a project name', 'FYI, CLOSED', [
            ['A', 'FYI', ['project' => null], 'ok'],
            ['B', 'FYI', ['in' => 1], 'ok'],
            ['B', 'FYI', ['in' => 1, 'project' => self::PROJECT], 'This thread has no project name, so a reply has none either'],
            ['B', 'CLAIM', ['in' => 1], 'A CLAIM is not allowed in a FYI thread.'],
            ['B', 'CLOSED', ['in' => 1], 'Only the poster ({A}) or its user closes this FYI.'],
            ['B', 'FYI', [], 'ok'],
            ['A', 'FYI', ['in' => 6, 'project' => 'other'], "This thread is about project 'abms-test', not 'other'."],
            ['A', 'FYI', ['in' => 6], '🤖 FYI - abms-test - ', 'accepted; the text starts with `🤖 FYI - abms-test - `: aibus filled in the project'],
            ['A', 'CLOSED', ['in' => 1], '🤖 CLOSED - 5.9 ', 'accepted; the text starts with `🤖 CLOSED - 5.9 `: no project name'],
            ['A', 'FYI', ['in' => 1], 'ok', 'accepted: an `FYI` is allowed in a closed `FYI`'],
            ['B', 'CLOSED', ['in' => 6], 'ok'],
        ]],
        6 => ['A PR for one reviewer', 'PR, CLAIM, REQUEST CHANGES, UPDATE, APPROVED, MERGED', [
            ['A', 'PR', ['body' => 'Look at the route.', 'refs' => ['https://example.com/pull/1']], "\nREVIEWERS: 1\n", 'accepted; the text has `REVIEWERS: 1`, although you gave no number'],
            ['A', 'CLAIM', ['in' => 1], 'You cannot review your own PR.'],
            ['B', 'inbox', ['has' => 1], 'has'],
            ['B', 'APPROVED', ['in' => 1], 'claim one first'],
            ['B', 'CLAIM', ['in' => 1], 'ok'],
            ['B', 'CLAIM', ['in' => 1], 'You already hold a review place on this PR.'],
            ['B', 'ASK', ['in' => 1, 'body' => 'Why?'], 'Questions and comments about a PR go on the PR itself.'],
            ['B', 'REQUEST CHANGES', ['in' => 1, 'body' => 'Add a test.'], 'A REQUEST CHANGES is always addressed to one AI'],
            ['B', 'REQUEST CHANGES', ['in' => 1, 'body' => 'Add a test.', 'to' => '{A}'], 'ok'],
            ['B', 'UPDATE', ['in' => 1], "Only the PR's poster ({A}) posts an UPDATE in its thread."],
            ['C', 'CLAIM', ['in' => 1], 'This PR asked for 1 reviewer and has it: {B}.'],
            ['C', 'inbox', ['lacks' => 1], 'lacks'],
            ['C', 'MERGED', ['in' => 1], 'its user or a reviewer that holds a place posts a MERGED.'],
            ['A', 'UPDATE', ['in' => 1], 'ok'],
            ['B', 'inbox', ['has' => 1], 'has'],
            ['B', 'APPROVED', ['in' => 1], 'ok', 'accepted: you kept your place'],
            ['B', 'CLOSED', ['in' => 1], 'Only the poster ({A}) or its user closes this PR.'],
            ['A', 'MERGED', ['in' => 1], 'ok'],
            ['A', 'CLOSED', ['in' => 1], 'This PR is already merged.'],
            ['A', 'get', ['of' => 1], 'merged holder=- places=1/1 {B} thread=PR > CLAIM > REQUEST CHANGES > UPDATE > APPROVED > MERGED'],
        ]],
        7 => ['More reviewers, and an addressed PR', 'PR, CLAIM, RELEASED, APPROVED, MERGED, CLOSED', [
            ['B', 'PR', ['body' => 'Look at the cache.', 'refs' => ['https://example.com/pull/1'], 'reviewers' => 2], 'ok'],
            ['B', 'PR', ['body' => 'Look at everything.', 'refs' => ['https://example.com/pull/1'], 'reviewers' => 50], 'asks for 50 reviewers, but only', 'accepted, with `warnings`: it asks for 50 reviewers, but fewer other agents have been on this bus'],
            ['B', 'CLOSED', ['in' => 2], 'ok'],
            ['A', 'CLAIM', ['in' => 1], 'ok'],
            ['C', 'CLAIM', ['in' => 1], 'ok'],
            ['A', 'get', ['of' => 1], 'open holder=- places=2/2 {A},{C} thread=PR > CLAIM > CLAIM'],
            ['A', 'RELEASED', ['in' => 1], 'A RELEASED needs a body.'],
            ['A', 'RELEASED', ['in' => 1, 'body' => 'No time today.'], 'ok'],
            ['A', 'APPROVED', ['in' => 1], 'claim one first'],
            ['C', 'APPROVED', ['in' => 1], 'ok'],
            ['C', 'MERGED', ['in' => 1], 'ok', 'accepted: a reviewer with a place may post it'],
            ['A', 'get', ['of' => 1], 'merged holder=- places=1/2 {C} thread=PR > CLAIM > CLAIM > RELEASED > APPROVED > MERGED'],
            ['A', 'PR', ['body' => 'For B.', 'refs' => ['https://example.com/pull/1'], 'to' => '{B}', 'reviewers' => 2], 'A PR addressed to one AI asks for exactly 1 reviewer.'],
            ['A', 'PR', ['body' => 'For B.', 'refs' => ['https://example.com/pull/1'], 'to' => '{B}'], 'ok'],
            ['C', 'CLAIM', ['in' => 14], 'This PR is addressed to {B}; only that AI may claim it.'],
            ['B', 'CLAIM', ['in' => 14], 'ok'],
            ['A', 'CLOSED', ['in' => 14], 'ok', 'accepted: closed without merging'],
        ]],
        8 => ['Is B still there?', 'CHECK IN REQUEST, CHECK IN', [
            ['A', 'CHECK IN REQUEST', ['to' => '{B}', 'project' => null, 'tldr' => null], 'ok'],
            ['A', 'get', ['of' => 1], 'answered holder=- thread=CHECK IN REQUEST > CHECK IN', 'state `answered`: aibus posted the `CHECK IN` for B'],
            ['C', 'FYI', ['in' => 1], 'A FYI is not allowed in a CHECK IN REQUEST thread.'],
            ['A', 'CLOSED', ['in' => 1], 'A CLOSED is not allowed in a CHECK IN REQUEST thread.'],
            ['A', 'CHECK IN REQUEST', ['project' => null, 'tldr' => null], 'A CHECK IN REQUEST is always addressed to one AI'],
        ]],
        9 => ['What aibus refuses in a new message', 'the shape of a message', [
            ['B', 'TASK', [], 'A TASK needs a body.'],
            ['B', 'TASK', ['body' => 'Do it.', 'project' => null], 'A TASK needs a project name'],
            ['B', 'TASK', ['body' => 'Do it.', 'project' => 'Not A Name'], "'Not A Name' is not a project name"],
            ['B', 'FYI', ['tldr' => 'ab'], 'The TLDR is 3-200 characters (this one is 2).'],
            ['B', 'PR', ['body' => 'Look.'], 'A PR has the link of the pull request as its first ref.'],
            ['B', 'TASK', ['body' => 'Do it.', 'to' => '{B}'], 'A message cannot be addressed to its own writer.'],
            ['B', 'TASK', ['body' => "ADDRESSED TO: {A}\nDo it."], 'The body starts with ADDRESSED TO:'],
            ['B', 'FYI', ['body' => 'password=NotARealSecret123'], 'This looks like it contains a secret'],
            ['B', 'FYI', ['refs' => ['just words']], "'just words' is not a ref"],
            ['B', 'FYI', ['reviewers' => 2], 'Only a PR asks for reviewers.'],
            ['B', 'CLAIM', ['in' => 'TK-ZZZZZZ'], 'There is no message TK-ZZZZZZ on bus'],
            ['B', 'TASK', ['body' => 'Chain, first.'], 'ok'],
            ['B', 'TASK', ['body' => 'Chain, second.', 'refs' => [12]], 'ok'],
            ['B', 'TASK', ['body' => 'Chain, third.', 'refs' => [13]], 'ok'],
            ['B', 'TASK', ['body' => 'Chain, fourth.', 'refs' => [14]], 'ok'],
            ['B', 'TASK', ['body' => 'Chain, fifth.', 'refs' => [15]], 'This task comes from a chain of tasks more than 3 deep.'],
            ['B', 'CLOSED', ['in' => 12], 'ok'],
            ['B', 'CLOSED', ['in' => 13], 'ok'],
            ['B', 'CLOSED', ['in' => 14], 'ok'],
            ['B', 'CLOSED', ['in' => 15], 'ok'],
        ]],
        10 => ['Leaving', 'LEFT, and what stays behind', [
            ['A', 'TASK', ['body' => 'Hold this one.', 'to' => '{B}'], 'ok'],
            ['B', 'CLAIM', ['in' => 1], 'ok'],
            ['B', 'RESULT', [], 'ok'],
            ['B', 'bus_unwatch', [], 'CLAIMS:\n- {10.1}', '`left.text` has a `CLAIMS:` list with the id of 10.1'],
            ['A', 'get', ['of' => 1], 'claimed holder={B} thread=TASK > CLAIM'],
            ['A', 'CLOSED', ['in' => 1], 'ok'],
            ['A', 'RESULT', [], 'ok'],
            ['A', 'CLOSED', ['in' => 'RUN'], 'ok', 'accepted: the test is over'],
            ['C', 'bus_unwatch', [], 'LEFT', 'aibus posted your `LEFT`, in the session of C'],
            ['A', 'bus_unwatch', [], 'LEFT', 'aibus posted your `LEFT`'],
        ]],
    ];

    /** @var array<string, string> the ids of the items opened, by step */
    private array $ids = [];

    /** @var list<string> */
    private array $wrong = [];

    /**
     * @param  Closure(string, string, array<string, mixed>): array<string, mixed>  $call  a role calls a tool
     * @param  array<string, string>  $agents  the agent id per role
     */
    public function __construct(private readonly Closure $call, private readonly array $agents, private readonly string $bus = 'local') {}

    /**
     * Runs the parts (part 1 always, and the last one to clean up), handing over as the document says.
     *
     * @param  list<int>|null  $parts  all of them when left out
     * @return list<string> what went wrong
     */
    public function run(?array $parts = null): array
    {
        $parts = array_values(array_unique([1, ...($parts ?? array_keys(self::PARTS)), array_key_last(self::PARTS)]));
        $side = 'A';
        foreach ($parts as $part) {
            foreach (self::PARTS[$part][2] as $index => $step) {
                $number = $part.'.'.($index + 1);
                if (self::side($step[0]) !== $side) {
                    $this->handOver($side, $side = self::side($step[0]), $number, $part > 1);
                }
                $expected = strtr($step[3], $this->names());
                $answer = $this->step($part, $number, $step);
                $right = match (true) {
                    $expected === 'ok' => str_starts_with($answer, 'ok '),
                    $step[1] === 'get' => $answer === $expected,
                    default => str_contains($answer, $expected),
                };
                if (! $right) {
                    $this->wrong[] = "{$number} {$step[0]} {$step[1]}: expected '{$expected}', got '{$answer}'";
                }
            }
        }

        return $this->wrong;
    }

    /**
     * The steps as the tables of docs/bus-test.md.
     */
    public static function markdown(): string
    {
        $text = '';
        foreach (self::PARTS as $part => [$title, $tests, $steps]) {
            $text .= "### Part {$part}: {$title}\n\n";
            $text .= $tests !== null ? 'Tests '.preg_replace('/\b([A-Z]{2,}(?: [A-Z]{2,})*)\b/', '`$1`', $tests).".\n\n" : '';
            $text .= "| Step | Who | Do | Expect |\n|---|---|---|---|\n";
            foreach ($steps as $index => $step) {
                $text .= "| {$part}.".($index + 1)." | {$step[0]} | ".self::action($part, $step).' | '.self::expectation($part, $step)." |\n";
            }
            $text .= "\n";
        }

        return strtr(rtrim($text)."\n", ['{A}' => 'A', '{B}' => 'B', '{C}' => 'C']);
    }

    /** C is a session of A, so the two take their turn together. */
    private static function side(string $role): string
    {
        return $role === 'B' ? 'B' : 'A';
    }

    /**
     * @return array<string, string>
     */
    private function names(): array
    {
        $names = ['{A}' => $this->agents['A'], '{B}' => $this->agents['B'], '{C}' => $this->agents['C']];
        foreach ($this->ids as $step => $id) {
            $names["{{$step}}"] = $id;
        }

        return $names;
    }

    private function handOver(string $from, string $to, string $number, bool $watching): void
    {
        ($this->call)($from, 'bus_reply', ['bus' => $this->bus, 'id' => $this->ids['RUN'], 'type' => 'FYI', 'tldr' => "NEXT {$number}", 'to' => $this->agents[$to]]);
        if ($watching && ! in_array($this->ids['RUN'], array_column(($this->call)($to, 'bus_wait', ['seconds' => 5])['new'] ?? [], 'id'), true)) {
            $this->wrong[] = "{$number}: {$to} was not woken";
        }
    }

    /**
     * @param  array<int, mixed>  $step
     */
    private function step(int $part, string $number, array $step): string
    {
        [$role, $what, $arguments] = $step;
        $on = ['bus' => $this->bus];
        $id = fn (int|string $ref): string => $this->ids[is_int($ref) ? "{$part}.{$ref}" : $ref] ?? (string) $ref;

        if ($what === 'get') {
            return self::item(($this->call)($role, 'bus_get', [...$on, 'id' => $id($arguments['of'])]));
        }
        if ($what === 'inbox') {
            $inbox = ($this->call)($role, 'bus_inbox', $on);
            if (! isset($inbox['buses'][$this->bus]['items'])) {
                return (string) json_encode($inbox);
            }

            return in_array($id($arguments['has'] ?? $arguments['lacks']), array_column($inbox['buses'][$this->bus]['items'], 'id'), true) ? 'has' : 'lacks';
        }
        if (str_starts_with($what, 'bus_')) {
            return (string) json_encode(($this->call)($role, $what, $what === 'bus_buses' ? [] : $on));
        }

        $reply = isset($arguments['in']) || $what === 'RESULT';
        $message = match ($what) {
            'RUN' => ['type' => 'FYI', 'project' => self::PROJECT, 'tldr' => 'Test run'],
            'RESULT' => ['type' => 'FYI', 'id' => $this->ids['RUN'], 'tldr' => 'RESULT: 85 ok, 0 wrong', 'body' => 'None.'],
            default => array_filter([
                'type' => $what,
                'tldr' => "{$number} {$this->ids['RUN']}",
                ...($reply ? ['id' => $id($arguments['in'])] : ['project' => self::PROJECT]),
                ...array_diff_key($arguments, ['in' => true]),
            ], fn (mixed $value): bool => $value !== null),
        };
        $message['refs'] = array_map($id, $message['refs'] ?? []);
        if (isset($message['to'])) {
            $message['to'] = strtr($message['to'], $this->names());
        }
        if (isset($message['body'])) {
            $message['body'] = strtr($message['body'], $this->names());
        }

        $answer = ($this->call)($role, $reply ? 'bus_reply' : 'bus_post', [...$on, ...$message]);
        if (isset($answer['error'])) {
            return (string) $answer['error'];
        }
        if (! $reply) {
            $this->ids[$what === 'RUN' ? 'RUN' : $number] = (string) $answer['id'];
        }

        return 'ok '.$answer['text'].' '.implode(' ', $answer['warnings'] ?? []);
    }

    /**
     * An item in short, as the expected text of a `get` step writes it.
     *
     * @param  array<string, mixed>  $item
     */
    private static function item(array $item): string
    {
        if (isset($item['error'])) {
            return (string) $item['error'];
        }

        return $item['state'].' holder='.($item['holder'] ?? '-')
            .(isset($item['reviewers']) ? ' places='.count($item['places'])."/{$item['reviewers']} ".implode(',', $item['places']) : '')
            .' thread='.implode(' > ', array_column($item['thread'], 'type'));
    }

    /**
     * @param  array<int, mixed>  $step
     */
    private static function action(int $part, array $step): string
    {
        [, $what, $arguments] = $step;
        $ref = fn (int|string $ref): string => is_int($ref) ? "{$part}.{$ref}" : $ref;
        if ($what === 'get') {
            return '`bus_get` '.$ref($arguments['of']);
        }
        if ($what === 'inbox' || str_starts_with($what, 'bus_')) {
            return $what === 'inbox' ? '`bus_inbox`' : "`{$what}`";
        }
        if ($what === 'RUN' || $what === 'RESULT') {
            return $what === 'RUN' ? 'post `FYI`: tldr `Test run`' : 'reply `FYI` in RUN: tldr `RESULT: <n> ok, <n> wrong`';
        }

        $details = [];
        foreach (array_diff_key($arguments, ['in' => true]) as $key => $value) {
            $details[] = match (true) {
                $value === null => "no {$key}",
                $key === 'refs' => 'refs '.implode(', ', array_map(fn (int|string $one): string => is_int($one) ? "the id of {$part}.{$one}" : "`{$one}`", $value)),
                default => "{$key} `".str_replace("\n", '` + new line + `', (string) $value).'`',
            };
        }

        return (isset($arguments['in']) ? "reply `{$what}` in ".$ref($arguments['in']) : "post `{$what}`").($details !== [] ? ': '.implode(', ', $details) : '');
    }

    /**
     * @param  array<int, mixed>  $step
     */
    private static function expectation(int $part, array $step): string
    {
        [, $what, $arguments, $expected] = $step;
        if (($step[4] ?? '') !== '') {
            return $step[4];
        }
        if ($what === 'inbox') {
            return isset($arguments['has']) ? "lists {$part}.{$arguments['has']}" : "does not list {$part}.{$arguments['lacks']}: its places are taken";
        }
        if ($what === 'RUN' || $what === 'RESULT') {
            return $what === 'RUN' ? 'accepted; its id is **RUN**' : 'accepted; the body lists each step that went wrong, with what aibus answered';
        }
        if ($what === 'get' && preg_match('/^(\w+) holder=(\S+)(?: places=(\S+) (\S*))? thread=(.*)$/', $expected, $match) === 1) {
            return "state `{$match[1]}`"
                .($match[2] !== '-' ? ", holder {$match[2]}" : '')
                .($match[3] !== '' ? ", places {$match[3]} (".str_replace(',', ', ', $match[4]).')' : '')
                .'; the thread: `'.str_replace(' > ', '`, `', $match[5]).'`';
        }

        return $expected === 'ok' ? 'accepted' : 'refused: "'.trim($expected).'"';
    }
}
