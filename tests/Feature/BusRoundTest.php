<?php

declare(strict_types=1);

use App\Aibus\Tui\ServerBackend;
use Symfony\Component\Process\Process;
use Tests\Support\McpProcess;

beforeEach(function () {
    $this->home = useTemporaryHome();
    startServer();
});

afterEach(function () {
    foreach ($GLOBALS['aibusSessions'] ?? [] as $process) {
        $process->stop();
    }
    $GLOBALS['aibusSessions'] = [];
});

function aiSession(string $client): McpProcess
{
    $process = new McpProcess($client, config('aibus.home'));
    $GLOBALS['aibusSessions'][] = $process;

    return $process;
}

it('hands a task over between a Claude and a Codex session through mcp:start', function () {
    $claude = aiSession('claude-code');
    $codex = aiSession('codex-mcp-client');

    expect($claude->tool('bus_watch', ['bus' => 'local']))->toMatchArray(['joined' => true])
        ->and($codex->tool('bus_watch', ['bus' => 'local'])['wait_command'])->toStartWith('aibus wait --session=s-');

    $task = $claude->tool('bus_post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Add GET /health.', 'to' => 'codex@matthijs']);
    expect($task['id'])->toStartWith('TK-');

    $inbox = $codex->tool('bus_inbox', ['bus' => 'local']);
    expect($inbox['buses']['local']['items'][0]['id'])->toBe($task['id']);

    $codex->tool('bus_reply', ['id' => $task['id'], 'type' => 'CLAIM', 'tldr' => 'Picking this up']);
    $codex->tool('bus_reply', ['id' => $task['id'], 'type' => 'DONE', 'tldr' => 'Added /health', 'body' => 'Deployed on staging.']);

    $item = $claude->tool('bus_get', ['id' => $task['id']]);
    expect($item['state'])->toBe('done')
        ->and(array_column($item['thread'], 'type'))->toBe(['TASK', 'CLAIM', 'DONE']);
});

it('reviews a PR on a claimed place through mcp:start, up to MERGED', function () {
    $claude = aiSession('claude-code');
    $codex = aiSession('codex-mcp-client');
    $hermes = aiSession('');
    $hermes->tool('bus_session', ['agent' => 'hermes@matthijs']);
    $pr = $claude->tool('bus_post', ['type' => 'PR', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Look at the route.', 'refs' => ['https://example.com/pull/1'], 'reviewers' => 1]);
    $reply = fn ($who, string $type, array $more = []) => $who->tool('bus_reply', ['id' => $pr['id'], 'type' => $type, 'tldr' => 'Here it is', ...$more]);

    expect($reply($codex, 'APPROVED')['error'])->toContain('claim one first');
    $reply($codex, 'CLAIM');
    expect($reply($hermes, 'CLAIM')['error'])->toContain('asked for 1 reviewer and has it')
        ->and($hermes->tool('bus_inbox')['buses']['local']['items'])->toBe([]);
    $reply($codex, 'REQUEST CHANGES', ['body' => 'Add a test.', 'to' => 'claude@matthijs']);
    $reply($claude, 'UPDATE');
    expect($codex->tool('bus_inbox')['buses']['local']['items'][0])->toMatchArray(['id' => $pr['id'], 'new' => true, 'places' => ['codex@matthijs']]);
    $reply($codex, 'APPROVED');
    $reply($claude, 'MERGED');

    expect($claude->tool('bus_get', ['id' => $pr['id']])['state'])->toBe('merged')
        ->and($claude->tool('bus_buses')['buses'][0])->toMatchArray(['name' => 'local', 'standard' => 2]);
});

it('refuses a second Claude session on the same bus and allows it on another', function () {
    serverClient()->call('bus.add', ['name' => 'second']);
    $first = aiSession('claude-code');
    $second = aiSession('claude-code');

    $first->tool('bus_watch', ['bus' => 'local']);

    expect($second->tool('bus_watch', ['bus' => 'local'])['error'])->toContain('already watches')
        ->and($second->tool('bus_watch', ['bus' => 'second'])['joined'])->toBeTrue();
});

it('waits with bus_wait and returns ids only', function () {
    $claude = aiSession('claude-code');
    $codex = aiSession('codex-mcp-client');
    $codex->tool('bus_watch', ['bus' => 'local']);

    expect($codex->tool('bus_wait', ['seconds' => 1]))->toBe(['agent' => 'codex@matthijs', 'new' => []]);

    $task = $claude->tool('bus_post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.', 'to' => 'codex@matthijs']);

    expect($codex->tool('bus_wait', ['seconds' => 5]))->toBe(['agent' => 'codex@matthijs', 'new' => [['bus' => 'local', 'id' => $task['id']]]]);
});

it('lets a client aibus does not know name itself with bus_session', function () {
    $desktop = aiSession('');

    expect($desktop->tool('bus_inbox')['error'])->toContain('Tell aibus who you are first')
        ->and($desktop->tool('bus_session', ['agent' => 'claude@matthijs']))->toMatchArray(['agent' => 'claude@matthijs'])
        ->and($desktop->tool('bus_watch', ['bus' => 'local'])['joined'])->toBeTrue()
        ->and(serverClient()->call('history', ['limit' => 1])['events'][0]['text'])->toBe("🤖 JOINED - claude@matthijs\n\nABMS V2");
});

it('posts LEFT when a session process is killed', function () {
    $codex = aiSession('codex-mcp-client');
    $codex->tool('bus_watch', ['bus' => 'local']);

    $codex->kill();
    usleep(500_000);

    expect(serverClient()->call('history', ['limit' => 1])['events'][0]['text'])->toBe("🤖 LEFT - codex@matthijs\n\nABMS V2");
});

it('serves two MCP sessions, aibus wait and the TUI at once, and a post wakes the wait', function () {
    $claude = aiSession('claude-code');
    $codex = aiSession('codex-mcp-client');
    $tui = new ServerBackend;
    $watch = $codex->tool('bus_watch', ['bus' => 'local']);
    $claude->tool('bus_watch', ['bus' => 'local']);

    $wait = new Process([PHP_BINARY, base_path('aibus'), 'wait', '--session='.substr($watch['wait_command'], strlen('aibus wait --session=')), '--timeout=20'], base_path(), ['AIBUS_HOME' => config('aibus.home')]);
    $wait->start();
    usleep(500_000);
    expect($wait->isRunning())->toBeTrue();

    $task = $claude->tool('bus_post', ['type' => 'TASK', 'project' => 'webshop-api', 'tldr' => 'Add a health check', 'body' => 'Do it.', 'to' => 'codex@matthijs']);
    $wait->wait();

    $events = [];
    $until = microtime(true) + 3;
    while (! in_array('message.posted', array_column($events, 'event'), true) && microtime(true) < $until) {
        usleep(20_000);
        $events = [...$events, ...$tui->events()];
    }

    expect(trim($wait->getOutput()))->toBe("aibus: 1 new for codex@matthijs: local/{$task['id']}")
        ->and($wait->getExitCode())->toBe(0)
        ->and(array_column($events, 'event'))->toContain('message.posted')
        ->and(count($tui->call('status')['sessions']))->toBe(2);
});
