<?php

declare(strict_types=1);

namespace App\Server;

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusStore;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Socket\ConnectionInterface;
use React\Socket\UnixServer;
use RuntimeException;
use Throwable;

/**
 * `aibus serve:start`: the client API on a Unix socket in the home folder, one JSON object per line. One server per home
 * folder (a lock file), the socket only for this user (umask 0077 before it is created).
 */
final class Server
{
    public const SOCKET = 'aibus.sock';

    public const LOCK = 'aibus.lock';

    /** @var resource|null */
    private $lock = null;

    private ?UnixServer $socket = null;

    private int $nextId = 1;

    private readonly LoopInterface $loop;

    /** @var list<callable(LoopInterface): void> */
    private array $timers = [];

    public function __construct(private readonly Api $api, private readonly BusStore $store)
    {
        $this->loop = Loop::get();
    }

    public static function socketPath(): string
    {
        return rtrim((string) config('aibus.home'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.self::SOCKET;
    }

    public function loop(): LoopInterface
    {
        return $this->loop;
    }

    /**
     * Runs until it is stopped (SIGTERM or SIGINT where pcntl is there).
     *
     * @throws RuntimeException when another server runs for this home folder
     */
    public function run(): void
    {
        $this->start();
        $this->loop->run();
    }

    public function start(): void
    {
        $home = (string) config('aibus.home');
        if (! is_dir($home)) {
            mkdir($home, 0700, true);
        }

        $this->lock = fopen($home.DIRECTORY_SEPARATOR.self::LOCK, 'c');
        if ($this->lock === false || ! flock($this->lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException("The aibus server already runs for {$home}.");
        }

        $path = self::socketPath();
        if (strlen($path) > 100) {
            throw new RuntimeException("The socket path is too long for a Unix socket ({$path}). Use a shorter AIBUS_HOME.");
        }
        if (file_exists($path)) {
            unlink($path);
        }

        $umask = umask(0077);
        try {
            $this->socket = new UnixServer($path, $this->loop);
        } finally {
            umask($umask);
        }

        $this->socket->on('connection', fn (ConnectionInterface $connection) => $this->accept($connection));

        $this->api->pruneNow((int) config('aibus.retention_days'));
        $this->loop->addPeriodicTimer(86400, fn () => $this->api->pruneNow((int) config('aibus.retention_days')));

        $this->api->useTimers(new LoopTimers($this->loop));
        $this->api->onStop(fn () => $this->stop());
        $this->api->syncRemotes();

        foreach ($this->timers as $timer) {
            $timer($this->loop);
        }

        if (function_exists('pcntl_signal')) {
            foreach ([SIGTERM, SIGINT] as $signal) {
                $this->loop->addSignal($signal, fn () => $this->stop());
            }
        }
    }

    /**
     * @param  callable(LoopInterface): void  $timer  set up when the server starts
     */
    public function addTimer(callable $timer): void
    {
        $this->timers[] = $timer;
    }

    public function stop(): void
    {
        $this->socket?->close();
        $path = self::socketPath();
        if (file_exists($path)) {
            @unlink($path);
        }
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
        $this->loop->stop();
    }

    private function accept(ConnectionInterface $stream): void
    {
        $write = function (array $payload) use ($stream) {
            $stream->write(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
        };
        $connection = new Connection($this->nextId++, $write);
        $this->api->connected($connection);

        /** @var list<Deferred> $pending */
        $pending = [];
        $buffer = '';

        $stream->on('data', function (string $data) use (&$buffer, &$pending, $connection, $write) {
            $buffer .= $data;
            while (($end = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $end));
                $buffer = substr($buffer, $end + 1);
                if ($line !== '') {
                    $this->request($connection, $line, $write, $pending);
                }
            }
        });

        $stream->on('close', function () use ($connection, &$pending) {
            foreach ($pending as $deferred) {
                $deferred->cancel();
            }
            $this->api->disconnected($connection);
        });
    }

    /**
     * @param  callable(array<string, mixed>): void  $write
     * @param  list<Deferred>  $pending
     */
    private function request(Connection $connection, string $line, callable $write, array &$pending): void
    {
        $request = json_decode($line, true);
        $id = is_array($request) ? ($request['id'] ?? null) : null;

        if (! is_array($request) || ! is_string($request['method'] ?? null)) {
            $write(['id' => $id, 'error' => ['code' => 'invalid', 'message' => 'A request is one JSON object per line: {"id": 1, "method": "...", "params": {...}}.']]);

            return;
        }

        try {
            $result = $this->api->handle($connection, $request['method'], is_array($request['params'] ?? null) ? $request['params'] : []);
        } catch (BusException $exception) {
            $write(['id' => $id, 'error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage(), 'problems' => $exception->problems]]);

            return;
        } catch (Throwable $exception) {
            fwrite(STDERR, 'aibus serve: '.$exception::class.' in '.$request['method'].PHP_EOL);
            $write(['id' => $id, 'error' => ['code' => 'internal', 'message' => 'The server could not handle this request.']]);

            return;
        }

        if ($result instanceof Deferred) {
            $result->bind(
                fn (array $answer) => $write(['id' => $id, 'result' => $answer]),
                fn (BusException $exception) => $write(['id' => $id, 'error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage(), 'problems' => $exception->problems]]),
            );
            $pending[] = $result;

            return;
        }

        $write(['id' => $id, 'result' => $result]);
    }
}
