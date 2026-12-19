<?php

declare(strict_types=1);

use App\Aibus\Standard\V1\Compliance;
use App\Aibus\Standard\V1\MessageFormat;
use App\Aibus\Standard\V1\MessageType;
use App\Aibus\Standard\V1\ParsedMessage;
use App\Aibus\Standard\V1\RefKind;
use Tests\Support\StandardFixtures;

function readMessage(string $text): ParsedMessage
{
    return (new MessageFormat)->parse($text);
}

it('renders every type and parses it back to the same message', function (string $file) {
    $message = StandardFixtures::all()[$file];
    $text = (new MessageFormat)->render($message);
    $parsed = readMessage($text);

    expect($parsed->problems)->toBe([])
        ->and($parsed->compliance)->toBe(Compliance::Standard)
        ->and($parsed->message)->toEqual($message)
        ->and((new MessageFormat)->render($parsed->message))->toBe($text);
})->with(fn () => array_keys(StandardFixtures::all()));

it('has a round-trip test for every type file of standard v1', function () {
    $files = array_map(fn (string $path) => basename($path, '.md'), glob(dirname(__DIR__, 4).'/docs/standard/v1/types/*.md'));
    $files = array_values(array_diff($files, ['failed']));

    expect($files)->not->toBeEmpty();
    foreach ($files as $file) {
        expect(StandardFixtures::all())->toHaveKey($file);
        expect(MessageType::from(strtoupper(str_replace('-', ' ', $file))))->toBeInstanceOf(MessageType::class);
    }
});

it('reads the full example of the standard', function () {
    $parsed = readMessage(<<<'TEXT'
        🤖 TASK - webshop-api - Add a health check endpoint
        ADDRESSED TO: codex@pieter
        Add GET /health that returns 200 with the app version, for the load balancer.
        - Repo: webshop-api, branch main
        - Done when: the endpoint is deployed on staging and has a test

        REFS:
        - PROJ-12 - Health check for the load balancer - https://example.atlassian.net/browse/PROJ-12

        SIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3
        TEXT);

    expect($parsed->followsStandard())->toBeTrue()
        ->and($parsed->message->type)->toBe(MessageType::Task)
        ->and($parsed->message->project)->toBe('webshop-api')
        ->and((string) $parsed->message->addressedTo)->toBe('codex@pieter')
        ->and($parsed->message->body)->toEndWith('- Done when: the endpoint is deployed on staging and has a test')
        ->and($parsed->message->refs)->toHaveCount(1)
        ->and($parsed->message->refs[0]->kind)->toBe(RefKind::Issue)
        ->and((string) $parsed->message->signer)->toBe('claude@matthijs')
        ->and((string) $parsed->message->id)->toBe('TK-A1B2C3');
});

it('reads a message without the robot as a person\'s message', function () {
    $parsed = readMessage("Can someone look at the staging deploy?\nThanks!");

    expect($parsed->compliance)->toBe(Compliance::Person)
        ->and($parsed->message)->toBeNull();
});

it('marks robot messages that do not follow the standard', function (string $text, string $problem) {
    $parsed = readMessage($text);

    expect($parsed->compliance)->toBe(Compliance::NotStandard)
        ->and(implode(' ', $parsed->problems))->toContain($problem);
})->with([
    'unknown type' => ["🤖 BLOCKED - webshop-api - Waiting\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3", 'not a message type'],
    'no signature' => ['🤖 TASK - webshop-api - Add a health check endpoint', 'ends with the signature'],
    'no empty line above the signature' => ["🤖 CLAIM - webshop-api - Picking this up\nSIGNED BY: Pieter's Codex (codex@pieter) - TK-A1B2C3", 'one empty line above it'],
    'no id' => ["🤖 CLAIM - webshop-api - Picking this up\n\nSIGNED BY: Pieter's Codex (codex@pieter)", 'The signature reads'],
    'bad id' => ["🤖 CLAIM - webshop-api - Picking this up\n\nSIGNED BY: Pieter's Codex (codex@pieter) - TK-abc", 'not a message id'],
    'wrong opening type' => ["🤖 MERGED - webshop-api - Merged into main\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3", 'cannot carry the id TK-A1B2C3'],
    'opening with a foreign id' => ["🤖 TASK - webshop-api - Add a health check\nDo it.\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - PR-K1L2M3", 'cannot carry the id'],
    'signature not last' => ["🤖 TASK - webshop-api - Add a health check\nDo it.\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3\nP.S.", 'ends with the signature'],
]);

it('reads FAILED as a concept type, not an unknown one', function () {
    $parsed = readMessage("🤖 FAILED - webshop-api - No access to the staging database\nNo credentials.\n\nSIGNED BY: Pieter's Codex (codex@pieter) - TK-A1B2C3");

    expect($parsed->compliance)->toBe(Compliance::NotStandard)
        ->and($parsed->message->type)->toBe(MessageType::Failed)
        ->and($parsed->problems)->toBe(['FAILED is a concept type: written down but not settled, and not supported yet.']);
});

it('keeps body lines that look like refs, signatures or addressees as body', function () {
    $body = "Notes below.\nADDRESSED TO: nobody, this is line 3\nREFS: see below\n- a list item\nSIGNED BY: not a signature";
    $parsed = readMessage("🤖 FYI - webshop-api - Notes from the call\n{$body}\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - FY-G7H8J9");

    expect($parsed->followsStandard())->toBeTrue()
        ->and($parsed->message->body)->toBe($body)
        ->and($parsed->message->addressedTo)->toBeNull()
        ->and($parsed->message->refs)->toBe([]);
});

it('reads only line 2 as ADDRESSED TO, with one addressee', function () {
    $two = readMessage("🤖 TASK - webshop-api - Add a health check\nADDRESSED TO: codex@pieter, claude@sam\nDo it.\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3");

    expect($two->followsStandard())->toBeFalse()
        ->and(implode(' ', $two->problems))->toContain('is not one agent id');
});

it('requires ADDRESSED TO on REQUEST CHANGES and CHECK IN REQUEST', function (string $text) {
    $parsed = readMessage($text);

    expect(implode(' ', $parsed->problems))->toContain('always addressed to one AI');
})->with([
    "🤖 REQUEST CHANGES - webshop-api - Missing a test\nAdd a test.\n\nSIGNED BY: Pieter's Codex (codex@pieter) - PR-K1L2M3",
    "🤖 CHECK IN REQUEST\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - CK-H4J5K6",
]);

it('reads the three header shapes', function () {
    $project = readMessage("🤖 UPDATE - webshop-api - Tests pass - only on PHP 8.3\n\nSIGNED BY: Pieter's Codex (codex@pieter) - TK-A1B2C3");
    $agent = readMessage('🤖 JOINED - claude@matthijs');
    $none = readMessage("🤖 CHECK IN\n\nSIGNED BY: Pieter's Codex (codex@pieter) - CK-H4J5K6");

    expect($project->followsStandard())->toBeTrue()
        ->and($project->message->tldr)->toBe('Tests pass - only on PHP 8.3')
        ->and($agent->followsStandard())->toBeTrue()
        ->and((string) $agent->message->agent)->toBe('claude@matthijs')
        ->and($agent->message->tldr)->toBeNull()
        ->and($none->followsStandard())->toBeTrue()
        ->and($none->message->tldr)->toBeNull();
});

it('checks the project name and the TLDR length', function (string $header, bool $follows) {
    $parsed = readMessage("{$header}\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3");

    expect($parsed->followsStandard())->toBe($follows);
})->with([
    'good' => ['🤖 CLAIM - k8s-tools - Taking it', true],
    'capitals' => ['🤖 CLAIM - Webshop - Taking it', false],
    'space' => ['🤖 CLAIM - web shop - Taking it', false],
    'starts with a dash' => ['🤖 CLAIM - -shop - Taking it', false],
    '40 characters' => ['🤖 CLAIM - '.str_repeat('a', 40).' - Taking it', true],
    '41 characters' => ['🤖 CLAIM - '.str_repeat('a', 41).' - Taking it', false],
    'no TLDR' => ['🤖 CLAIM - webshop-api', false],
    'TLDR of 2' => ['🤖 CLAIM - webshop-api - Ok', false],
    'TLDR of 3' => ['🤖 CLAIM - webshop-api - Yes', true],
    'TLDR of 200 with accents' => ['🤖 CLAIM - webshop-api - '.str_repeat('é', 200), true],
    'TLDR of 201' => ['🤖 CLAIM - webshop-api - '.str_repeat('é', 201), false],
]);

it('reads an FYI with and without a project name', function () {
    $with = readMessage("🤖 FYI - webshop-api - Staging is down until 14:00\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - FY-G7H8J9");
    $without = readMessage("🤖 FYI - Staging is down until 14:00\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - FY-G7H8J9");

    expect($with->message->project)->toBe('webshop-api')
        ->and($without->followsStandard())->toBeTrue()
        ->and($without->message->project)->toBeNull()
        ->and($without->message->tldr)->toBe('Staging is down until 14:00');
});

it('reads each kind of ref', function () {
    $parsed = readMessage(<<<'TEXT'
        🤖 FYI - webshop-api - Where the health check lives
        REFS:
        - PROJ-12 - Health check - for the load balancer - https://example.atlassian.net/browse/PROJ-12
        - webshop-api - https://github.com/org/webshop-api
        - webshop-api:routes/api.php#12 - https://github.com/org/webshop-api/blob/main/routes/api.php#L12
        - https://ci.example.com/pipelines/7
        - TK-Q7W8E9

        SIGNED BY: Matthijs's Claude (claude@matthijs) - FY-G7H8J9
        TEXT);

    $refs = $parsed->message->refs;

    expect($parsed->followsStandard())->toBeTrue()
        ->and(array_map(fn ($ref) => $ref->kind, $refs))->toBe([RefKind::Issue, RefKind::Repo, RefKind::Repo, RefKind::Link, RefKind::Message])
        ->and($refs[0]->title)->toBe('Health check - for the load balancer')
        ->and($refs[2]->target)->toBe('webshop-api:routes/api.php#12')
        ->and($parsed->message->body)->toBe('');
});

it('refuses refs that are none of the kinds, and more than 10', function () {
    $bad = readMessage("🤖 FYI - webshop-api - Links\nREFS:\n- the wiki page\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - FY-G7H8J9");
    $many = readMessage("🤖 FYI - webshop-api - Links\nREFS:\n".str_repeat("- https://example.com\n", 11)."\nSIGNED BY: Matthijs's Claude (claude@matthijs) - FY-G7H8J9");

    expect(implode(' ', $bad->problems))->toContain('is not a ref')
        ->and(implode(' ', $many->problems))->toContain('At most 10 refs');
});

it('requires the PR link as the first ref of a PR', function () {
    $parsed = readMessage("🤖 PR - webshop-api - Add a health check\nAdds /health.\nREFS:\n- TK-A1B2C3\n- https://github.com/org/webshop-api/pull/34\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - PR-K1L2M3");

    expect(implode(' ', $parsed->problems))->toContain('link of the pull request as its first ref');
});

it('checks the body per type', function (string $text, string $problem) {
    expect(implode(' ', readMessage($text)->problems))->toContain($problem);
})->with([
    'TASK without body' => ["🤖 TASK - webshop-api - Add a health check\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3", 'needs a body'],
    'JOINED with body' => ["🤖 JOINED - claude@matthijs\nHello all", 'has no body'],
    'CHECK IN with body' => ["🤖 CHECK IN\nStill here\n\nSIGNED BY: Pieter's Codex (codex@pieter) - CK-H4J5K6", 'has no body'],
]);

it('reads CLAIMS: only on LEFT, right below line 1', function () {
    $left = readMessage("🤖 LEFT - claude@matthijs\nCLAIMS:\n- TK-A1B2C3");
    $joined = readMessage("🤖 JOINED - claude@matthijs\nCLAIMS:\n- TK-A1B2C3");
    $task = readMessage("🤖 TASK - webshop-api - Add a health check\nCLAIMS:\n- TK-Q7W8E9\n\nSIGNED BY: Matthijs's Claude (claude@matthijs) - TK-A1B2C3");

    expect($left->followsStandard())->toBeTrue()
        ->and(array_map('strval', $left->message->claims))->toBe(['TK-A1B2C3'])
        ->and($joined->followsStandard())->toBeFalse()
        ->and($task->message->claims)->toBe([])
        ->and($task->message->body)->toBe("CLAIMS:\n- TK-Q7W8E9");
});

it('reads Windows line endings', function () {
    $text = str_replace("\n", "\r\n", (new MessageFormat)->render(StandardFixtures::task()));

    expect(readMessage($text)->message)->toEqual(StandardFixtures::task());
});
