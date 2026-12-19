<?php

declare(strict_types=1);

namespace App\Client;

use App\Aibus\Bus\BusException;
use App\Server\Server;
use Phar;
use RuntimeException;
use TheVosCache\McpSuite\Common\Setup\SetupGuard;

/**
 * A plain blocking client of the aibus server: one request, one answer, with a timeout. Starts the server when it is not
 * running, and after a restart of the server connects again and opens its sessions again.
 */
class ServerClient
{
    /** @var resource|null */
    private $stream = null;

    private int $nextId = 1;

    /** @var array<string, mixed> */
    private array $hello = [];

    /** @var array<string, array{watching: list<string>, default: bool, agent?: string}> */
    private array $sessions = [];

    /**
     * @param  array<string, mixed>  $identity  the hello parameters: client, name and (for mcp) ai
     */
    public function __construct(
        private readonly array $identity,
        private readonly bool $autostart = true,
        private readonly ?string $socket = null,
    ) {}

    /**
     * @return array<string, mixed> the hello answer
     */
    public function hello(): array
    {
        $this->connect();

        return $this->hello;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws BusException with the server's code and message
     * @throws RuntimeException when the server cannot be reached
     */
    public function call(string $method, array $params = [], float $timeout = 15.0): array
    {
        try {
            $result = $this->send($method, $params, $timeout);
        } catch (ConnectionLost) {
            $this->close();
            $result = $this->send($method, $params, $timeout);
        }

        $this->remember($method, $params, $result);

        return $result;
    }

    /**
     * The session the server uses when a request names none: the one from hello, or the first one opened.
     */
    public function defaultSession(): ?string
    {
        foreach ($this->sessions as $id => $session) {
            if ($session['default']) {
                return $id;
            }
        }

        return null;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function send(string $method, array $params, float $timeout): array
    {
        $this->connect();

        return $this->exchange($method, $params, $timeout);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function exchange(string $method, array $params, float $timeout): array
    {
        $id = $this->nextId++;
        $line = json_encode(['id' => $id, 'method' => $method, 'params' => (object) $params], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        if (@fwrite($this->stream, $line) === false) {
            throw new ConnectionLost;
        }

        $deadline = microtime(true) + $timeout;
        while (true) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new RuntimeException("The aibus server did not answer {$method} within {$timeout} seconds.");
            }
            stream_set_timeout($this->stream, (int) floor($left), (int) (($left - floor($left)) * 1_000_000));
            $answer = fgets($this->stream);
            if ($answer === false) {
                if (feof($this->stream)) {
                    throw new ConnectionLost;
                }

                continue;
            }

            $message = json_decode($answer, true);
            if (! is_array($message) || ($message['id'] ?? null) !== $id) {
                continue;
            }
            if (isset($message['error'])) {
                throw new BusException((string) ($message['error']['code'] ?? 'internal'), (string) ($message['error']['message'] ?? 'Error'), (array) ($message['error']['problems'] ?? []));
            }

            return (array) ($message['result'] ?? []);
        }
    }

    private function connect(): void
    {
        if (is_resource($this->stream)) {
            return;
        }

        $path = $this->socket ?? Server::socketPath();
        $stream = @stream_socket_client('unix://'.$path, $errno, $error, 2);

        if ($stream === false && $this->autostart) {
            $guard = resolve(SetupGuard::class);
            if (! $guard->isSetUp()) {
                throw new RuntimeException($guard->message());
            }
            self::startServer();
            $until = microtime(true) + 10;
            while ($stream === false && microtime(true) < $until) {
                usleep(100_000);
                $stream = @stream_socket_client('unix://'.$path, $errno, $error, 2);
            }
        }

        if ($stream === false) {
            throw new RuntimeException("The aibus server is not running (no socket at {$path}). Start it with `aibus serve:start`.");
        }

        $this->stream = $stream;
        $this->hello = $this->exchange('hello', ['api' => 1, ...$this->identity], 10);

        if ($this->sessions !== []) {
            $sessions = [];
            foreach ($this->sessions as $id => $session) {
                $sessions[] = ['id' => $id, ...$session];
            }
            $this->exchange('session.resume', ['sessions' => $sessions], 10);
            foreach ($this->sessions as $id => $session) {
                if ($session['default']) {
                    $this->hello['session'] = $id;
                }
            }
        } elseif (isset($this->hello['session'])) {
            $this->sessions[(string) $this->hello['session']] = ['watching' => [], 'default' => true, 'agent' => (string) $this->hello['agent']];
        }
    }

    /**
     * Keeps track of the sessions and what they watch, to open them again after a restart of the server.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $result
     */
    private function remember(string $method, array $params, array $result): void
    {
        $session = (string) ($result['session'] ?? $params['session'] ?? $this->hello['session'] ?? '');
        if ($session === '') {
            return;
        }

        if ($method === 'session.open') {
            $hasDefault = in_array(true, array_column($this->sessions, 'default'), true);
            $this->sessions[$session] = ['watching' => [], 'default' => ! $hasDefault, 'agent' => (string) ($result['agent'] ?? '')];
        }
        if ($method === 'watch' && isset($this->sessions[$session])) {
            $this->sessions[$session]['watching'][] = (string) $result['bus'];
            $this->sessions[$session]['watching'] = array_values(array_unique($this->sessions[$session]['watching']));
        }
        if ($method === 'unwatch' && isset($this->sessions[$session])) {
            $this->sessions[$session]['watching'] = array_values(array_diff($this->sessions[$session]['watching'], [(string) $result['bus']]));
        }
    }

    /**
     * Starts `aibus serve:start` in the background, detached from this process.
     */
    /**
     * @param  array<string, string>  $env  more environment for the server (setup starts it before its flag is saved)
     */
    public static function startServer(array $env = []): void
    {
        $script = Phar::running(false) !== '' ? Phar::running(false) : base_path('aibus');
        $command = Phar::running(false) !== ''
            ? escapeshellarg($script).' serve:start'
            : escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' serve:start';

        // The server must use the same home folder as this client, also when that was set in config only.
        $variables = ['AIBUS_HOME' => (string) config('aibus.home'), ...$env];
        $prefix = implode(' ', array_map(fn (string $key, string $value) => $key.'='.escapeshellarg($value), array_keys($variables), $variables));
        exec($prefix.' nohup '.$command.' > /dev/null 2>&1 &');
    }
}
