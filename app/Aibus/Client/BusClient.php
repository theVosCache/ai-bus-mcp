<?php

declare(strict_types=1);

namespace App\Aibus\Client;

use App\Aibus\Bus\BusException;
use App\Aibus\Server\AibusService;
use App\Aibus\Support\ShellEnvironment;
use RuntimeException;
use TheVosCache\McpSuite\Common\Setup\SetupGuard;
use TheVosCache\McpSuite\Service\Client\DetachedCommand;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Client\Starter;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * A blocking client of the aibus service, on the service package's client: one request, one answer, with a timeout.
 * Starts the service when it is not running (only once aibus is set up). An MCP client that says which AI it is
 * (`ai`) opens its session right after hello (API v2); after a restart of the service it opens its sessions again,
 * with the buses they watched. The service's refusals come back as BusException with their problems.
 */
class BusClient
{
    private readonly ServiceClient $client;

    private readonly ?string $ai;

    /** @var array<string, mixed> */
    private array $hello = [];

    private bool $opened = false;

    /** @var array<string, array{watching: list<string>, default: bool, agent?: string}> */
    private array $sessions = [];

    /**
     * @param  array<string, mixed>  $identity  client, name and, for an AI aibus knows by its MCP client name, ai
     */
    public function __construct(array $identity, bool $autostart = true, ?string $socket = null)
    {
        $this->ai = isset($identity['ai']) && $identity['ai'] !== '' ? (string) $identity['ai'] : null;
        unset($identity['ai']);

        $this->client = new ServiceClient(
            $socket ?? AibusService::socketFile(),
            $identity,
            AibusService::API,
            $autostart ? self::starter() : null,
            'aibus',
        );
        $this->client->onReconnect(fn (ServiceClient $client) => $this->resume($client));
    }

    /**
     * @return array<string, mixed> the hello answer, with the person, agent and session of an AI's session.open
     */
    public function hello(): array
    {
        $this->hello = [...$this->hello, ...$this->guarded(fn (): array => $this->client->hello())];
        if ($this->ai !== null && ! $this->opened) {
            $opened = $this->guarded(fn (): array => $this->client->call('session.open', ['ai' => $this->ai], 10));
            // Only now: a failed session.open is tried again on the next call.
            $this->opened = true;
            $this->remember('session.open', [], $opened);
            $this->hello = [...$this->hello, ...$opened];
        }

        return $this->hello;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws BusException with the service's code, message and problems
     * @throws RuntimeException when the service cannot be reached
     */
    public function call(string $method, array $params = [], float $timeout = 15.0): array
    {
        $this->hello();
        $result = $this->guarded(fn (): array => $this->client->call($method, $params, $timeout));
        $this->remember($method, $params, $result);

        return $result;
    }

    /**
     * The session the service uses when a request names none: the one opened after hello, or the first one opened.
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
        $this->client->close();
    }

    /**
     * Starts `aibus serve:start` in the background, detached from this process, on this client's home. It reads the
     * .env itself, so it has the settings of now, also when this process started before they changed.
     *
     * @param  array<string, string>  $env  more environment for the service (setup starts it before its flag is saved)
     */
    public static function startServer(array $env = []): void
    {
        $definition = resolve(AibusService::class);
        $server = new DetachedCommand($definition->serveCommand(), [...$definition->serviceEnvironment(), ...$env]);
        ShellEnvironment::during($server->start(...));
    }

    /**
     * Starts the service, but only once aibus is set up (until then no service starts).
     */
    private static function starter(): Starter
    {
        return new class implements Starter
        {
            public function start(): void
            {
                $guard = resolve(SetupGuard::class);
                if (! $guard->isSetUp()) {
                    throw new RuntimeException($guard->message());
                }
                BusClient::startServer();
            }
        };
    }

    /**
     * After a restart of the service: the sessions again, with the buses they watched.
     */
    private function resume(ServiceClient $client): void
    {
        if ($this->sessions === []) {
            return;
        }
        $sessions = [];
        foreach ($this->sessions as $id => $session) {
            $sessions[] = ['id' => $id, ...$session];
        }
        $client->call('session.resume', array_filter(['ai' => $this->ai, 'sessions' => $sessions], fn ($value) => $value !== null), 10);
        $default = $this->defaultSession();
        if ($default !== null) {
            $this->hello['session'] = $default;
        }
    }

    /**
     * Keeps track of the sessions and what they watch, to open them again after a restart of the service.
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
     * @template T
     *
     * @param  callable(): T  $request
     * @return T
     */
    private function guarded(callable $request): mixed
    {
        try {
            return $request();
        } catch (ServiceError $error) {
            throw new BusException($error->errorCode, $error->getMessage(), array_values(array_map(strval(...), (array) ($error->data['problems'] ?? []))));
        }
    }
}
