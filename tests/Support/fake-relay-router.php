<?php

declare(strict_types=1);

/*
 * The relay API v1 over HTTP, for tests (`php -S` with this router): a FakeRelay kept in a state file between
 * requests. Needs FAKE_RELAY_STATE and FAKE_RELAY_TOKEN.
 */

use App\Aibus\Remote\RemoteError;
use Tests\Support\FakeRelay;

require __DIR__.'/../../vendor/autoload.php';

$stateFile = (string) getenv('FAKE_RELAY_STATE');
$relay = is_file($stateFile) ? unserialize((string) file_get_contents($stateFile)) : new FakeRelay('matthijs', ['team']);

$answer = function (int $status, array $body) use ($relay, $stateFile): void {
    file_put_contents($stateFile, serialize($relay));
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
};

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer '.getenv('FAKE_RELAY_TOKEN')) {
    $answer(401, ['message' => 'Unauthenticated.']);

    return;
}

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET' && $path === '/api/v1/me') {
    $answer(200, ['data' => $relay->me()]);

    return;
}

if (preg_match('#^/api/v1/buses/([a-z0-9-]+)/events$#', $path, $match) === 1) {
    if (! in_array($match[1], $relay->buses, true)) {
        $answer(403, ['code' => 'refused', 'message' => 'You are not a member of this bus.']);

        return;
    }
    // On version 2 a client says it reads that; one that does not would skip the messages.
    if (isset($relay->standard[$match[1]]) && $relay->standard[$match[1]]->value > (int) ($_SERVER['HTTP_AIBUS_STANDARD'] ?? 1)) {
        $answer(426, ['code' => 'update_needed', 'message' => 'Update aibus to 0.6.0 or newer; nothing is lost.', 'problems' => [], 'standard' => 2]);

        return;
    }
    if ($method === 'GET') {
        $page = $relay->pullFrom($match[1], (int) ($_GET['after'] ?? 0), (int) ($_GET['limit'] ?? 100));
        $answer(200, ['data' => $page['events'], 'next_after' => $page['next_after'], ...array_intersect_key($page, ['standard' => 1])]);

        return;
    }
    $body = json_decode((string) file_get_contents('php://input'), true);
    try {
        $stored = $relay->pushTo($match[1], (string) $body['text'], (string) $body['client_ref']);
        $answer(201, ['data' => array_diff_key($stored, ['client_ref' => 1, 'person' => 1])]);

        return;
    } catch (RemoteError $value) {
    }
    $status = match ($value->errorCode) {
        'not_standard', 'wrong_version' => 422,
        'id_taken' => 409,
        default => 403,
    };
    $answer($status, ['code' => $value->errorCode, 'message' => $value->getMessage(), 'problems' => $value->problems, ...($value->standard !== null ? ['standard' => $value->standard] : [])]);

    return;
}

$answer(404, ['code' => 'not_found', 'message' => 'Not found.']);
