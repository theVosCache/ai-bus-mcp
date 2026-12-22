<?php

declare(strict_types=1);

namespace App\Aibus\Server;

use App\Aibus\Bus\MoveToVersion2;
use App\Aibus\Bus\Storage\Database;
use App\Aibus\Server\Methods\BusMethods;
use App\Aibus\Server\Methods\MessageMethods;
use App\Aibus\Server\Methods\RemoteMethods;
use App\Aibus\Server\Methods\ServerMethods;
use App\Aibus\Server\Methods\SessionMethods;
use App\Aibus\Server\Methods\WatchMethods;
use App\Aibus\Skill\StandardCopy;
use Phar;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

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

    public function __construct(private readonly BusState $state) {}

    public static function socketFile(): string
    {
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
        return [
            'home' => (string) config('aibus.home'),
            'schema' => Database::step(),
            'buses' => $this->state->busList(),
            'sessions' => $this->state->sessionList(),
            'watchers' => $this->state->store->watchers(),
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
        Database::open();
        resolve(MoveToVersion2::class)->localBuses();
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
     * The service started by a client or by launchd uses the same home as the one that started it.
     */
    public function serviceEnvironment(): array
    {
        return ['AIBUS_HOME' => (string) config('aibus.home')];
    }
}
