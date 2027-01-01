<?php

declare(strict_types=1);

namespace App\Aibus\Server;

use App\Aibus\Aibus;
use App\Aibus\Bus\MoveToVersion2;
use App\Aibus\Bus\Storage\Database;
use App\Aibus\Server\Methods\BusMethods;
use App\Aibus\Server\Methods\MessageMethods;
use App\Aibus\Server\Methods\RemoteMethods;
use App\Aibus\Server\Methods\ServerMethods;
use App\Aibus\Server\Methods\SessionMethods;
use App\Aibus\Server\Methods\WatchMethods;
use App\Aibus\Skill\StandardCopy;
use App\Aibus\Support\ShellEnvironment;
use Phar;
use RuntimeException;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\SocketPath;

/**
 * The aibus service (`aibus serve:start`) on the service package: the one owner of the bus data, for every client on
 * this laptop, on `<home>/aibus.sock`. API version 2 (docs/api/v2.md): the package's hello, then session.open for an AI.
 */
final class AibusService extends ServiceDefinition
{
    public const string SOCKET = 'aibus.sock';

    public const int API = 2;

    /** The client kinds; what an AI or `aibus wait` may not do is refused by the methods themselves. */
    public const array KINDS = ['mcp', 'wait', 'tui', 'gui', 'cli'];

    /** @var list<Handler>|null */
    private ?array $handlers = null;

    /** @var resource|null the lock of the home, when the socket is not in it */
    private $homeLock;

    public function __construct(private readonly BusState $state) {}

    /**
     * `<home>/aibus.sock`; in the dev build (a checkout with APP_ENV=local) in `~/.dev/aibus/`, with a name of its own
     * for a worktree (the suite's rule, SocketPath). Not socketIn() for all: that would move the socket of an
     * installed aibus to `<home>/run/`.
     */
    public static function socketFile(): string
    {
        if (Phar::running(false) === '' && app()->environment('local')) {
            return SocketPath::current(Aibus::NAME, (string) config('aibus.home'), self::SOCKET);
        }

        return rtrim((string) config('aibus.home'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.self::SOCKET;
    }

    /**
     * The launchd agent's plist (`aibus service:install`), whether or not it is installed.
     */
    public static function launchAgentPlist(): string
    {
        return rtrim((string) resolve('mcp-suite-service.agents_folder'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.resolve(self::class)->launchAgentLabel().'.plist';
    }

    public function name(): string
    {
        return 'aibus';
    }

    public function socketPath(): string
    {
        return self::socketFile();
    }

    public function apiVersion(): int
    {
        return self::API;
    }

    public function version(): string
    {
        return (string) config('app.version');
    }

    /**
     * Every kind may call every aibus method (the methods refuse what is not for an AI or for `aibus wait`); only the
     * user's own clients may stop the service with service.stop.
     */
    public function clientKinds(): array
    {
        $methods = array_values(array_unique(array_merge(...array_map(fn (Handler $handler) => $handler->methods(), $this->handlers()))));
        $kinds = [];
        foreach (self::KINDS as $kind) {
            $kinds[$kind] = in_array($kind, ['mcp', 'wait'], true) ? $methods : ['*'];
        }

        return $kinds;
    }

    public function handlers(): array
    {
        return $this->handlers ??= [
            resolve(BusMethods::class),
            resolve(SessionMethods::class),
            resolve(WatchMethods::class),
            resolve(MessageMethods::class),
            resolve(RemoteMethods::class),
            resolve(ServerMethods::class),
        ];
    }

    public function errorCodes(): array
    {
        return ['not_standard', 'unavailable'];
    }

    public function status(Service $service): array
    {
        $watchers = $this->state->watchers();

        return [
            'home' => (string) config('aibus.home'),
            'person' => (string) config('aibus.person'),
            'timezone' => LocalTime::zone()->getName(),
            'schema' => Database::step(),
            'buses' => $this->state->busList($watchers),
            'sessions' => $this->state->sessionList(),
            'watchers' => $watchers,
            'prune' => ['days' => (int) config('aibus.retention_days'), 'last_run' => $this->state->lastPrune],
            'remotes' => $this->state->remoteSync->states(),
        ];
    }

    /**
     * The database brought up to date, the local buses on version 2 of the message standard, the standard copied to the home, the daily cleanup, the watching rules every
     * minute and the remote buses synced every `remote_interval` seconds.
     */
    public function boot(Service $service): void
    {
        $this->lockHome($service);
        Database::open();
        resolve(MoveToVersion2::class)->localBuses();
        $this->state->store->fillReviews();
        StandardCopy::sync();
        $this->state->attach($service);

        $days = (int) config('aibus.retention_days');
        $this->state->pruneNow($days);
        $timers = $service->timers();
        $timers->every(86400, function () use ($days): void {
            $this->state->pruneNow($days);
        });
        $timers->every(60, fn () => $this->state->housekeeping());
        $timers->every(max(5, (int) config('aibus.remote_interval')), function (): void {
            $this->state->remoteSync->syncAll();
        });
        $this->state->remoteSync->syncAll();
    }

    public function stopping(Service $service): void
    {
        if (is_resource($this->homeLock)) {
            fclose($this->homeLock);
        }
        $this->homeLock = null;
    }

    /**
     * One service per home, also in the dev build: the package's lock is next to the socket, so there it does not see a
     * service on the same home whose socket is in the home.
     */
    private function lockHome(Service $service): void
    {
        $home = rtrim((string) config('aibus.home'), DIRECTORY_SEPARATOR);
        $path = $home.DIRECTORY_SEPARATOR.basename(self::SOCKET, '.sock').'.lock';
        if ($path === $this->lockPath()) {
            return;
        }

        if (! is_dir($home)) {
            mkdir($home, 0700, true);
        }
        $lock = fopen($path, 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            // The socket is there already: without a stop it stays, and keeps this process alive.
            $service->stop();
            throw new RuntimeException("The aibus service already runs for {$home}, on another socket. Stop it first: APP_ENV=development php aibus serve:stop");
        }
        $this->homeLock = $lock;
    }

    public function disconnected(Connection $connection, Service $service): void
    {
        $this->state->disconnected($connection);
    }

    /**
     * `aibus serve:start`: the built PHAR, or php with this checkout's aibus (also when the process that starts it is
     * another script, such as the tests).
     */
    public function serveCommand(): array
    {
        $phar = Phar::running(false);

        return $phar !== '' ? [$phar, 'serve:start'] : [PHP_BINARY, base_path('aibus'), 'serve:start'];
    }

    /**
     * The service started by a client or by launchd uses the same home as the one that started it. A home that comes
     * from the .env is left out: the service reads that same .env and finds it there. With the home in its environment
     * it would look for a .env in that home instead, and could get other settings than the ones that count here.
     */
    public function serviceEnvironment(): array
    {
        if (! ShellEnvironment::has('AIBUS_HOME') && getenv('AIBUS_HOME') === config('aibus.home')) {
            return [];
        }

        return ['AIBUS_HOME' => (string) config('aibus.home')];
    }
}
