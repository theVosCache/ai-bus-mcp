<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Aibus\Bus\BusException;
use App\Aibus\Server\AibusService;
use App\Aibus\Server\BusState;
use App\Aibus\Server\RemoteAnswers;
use Closure;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Deferred;
use TheVosCache\McpSuite\Service\Server\ManualTimers;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * The aibus service in-process, without a socket, on manual timers: connect clients, call methods and get the answer
 * (or a Deferred for a long-poll) and the bus's refusals as BusException, as the API tests had them before the service
 * package.
 */
final class InProcessApi
{
    public readonly Service $service;

    public readonly ManualTimers $timers;

    /** @var array<int, mixed> answers to the requests sent through the service itself (hello, status) */
    private array $answers = [];

    private int $nextId = 1;

    public function __construct()
    {
        $this->timers = new ManualTimers;
        $this->service = new Service(app(AibusService::class), $this->timers);
        $this->service->start();
    }

    /**
     * The service as it is after a restart: a new state in memory (no sessions), the same database.
     */
    public static function restarted(): self
    {
        app()->forgetInstance(BusState::class);
        app()->forgetInstance(RemoteAnswers::class);
        app()->forgetInstance(AibusService::class);
        app()->forgetInstance(ServiceDefinition::class);

        return new self;
    }

    public function state(): BusState
    {
        return app(BusState::class);
    }

    /**
     * A client that said hello as `$kind`; an AI (`$ai`) also opens its session, as the MCP process does.
     *
     * @param  (Closure(array<string, mixed>): void)|null  $push  gets the events (and late answers) for this client
     */
    public function connect(string $kind, ?string $ai = null, ?Closure $push = null, string $name = 'test'): Connection
    {
        $connection = $this->open($push);
        $this->handle($connection, 'hello', ['client' => $kind, 'name' => $name]);
        if ($ai !== null) {
            $this->handle($connection, 'session.open', ['ai' => $ai]);
        }

        return $connection;
    }

    /**
     * A client that has not said hello yet.
     *
     * @param  (Closure(array<string, mixed>): void)|null  $push  gets the events (and late answers) for this client
     */
    public function open(?Closure $push = null): Connection
    {
        return $this->service->connect(function (array $message) use ($push) {
            if (isset($message['id']) && array_key_exists($message['id'], $this->answers)) {
                $this->answers[$message['id']] = $message;

                return;
            }
            if ($push !== null) {
                $push($message);
            }
        });
    }

    /**
     * One request: its answer, a Deferred for an answer that comes later, or the refusal as a BusException.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|Deferred
     */
    public function handle(Connection $connection, string $method, array $params = []): array|Deferred
    {
        if (in_array($method, ['hello', 'status', 'service.stop', 'unsubscribe'], true)) {
            return $this->throughService($connection, $method, $method === 'hello' ? ['api' => AibusService::API, ...$params] : $params);
        }
        if ($connection->kind === null) {
            throw BusException::invalid('Say hello first.');
        }
        foreach (app(AibusService::class)->handlers() as $handler) {
            if (in_array($method, $handler->methods(), true)) {
                try {
                    return $handler->handle(new Call($method, $params, $connection, $this->service));
                } catch (ServiceError $error) {
                    throw self::busException($error);
                }
            }
        }

        throw BusException::notFound("The aibus service has no method '{$method}'.");
    }

    /**
     * The client went away (exited, or was killed).
     */
    public function disconnect(Connection $connection): void
    {
        $this->service->disconnect($connection);
    }

    /**
     * The answer of a Deferred once it came: [result or null, error or null].
     *
     * @return array{0: Closure(): ?array<string, mixed>, 1: Closure(): ?BusException}
     */
    public static function watch(Deferred $deferred): array
    {
        $result = null;
        $error = null;
        $deferred->bind(function (array $value) use (&$result) {
            $result = $value;
        }, function (ServiceError $failure) use (&$error) {
            $error = self::busException($failure);
        });

        // Read when called (by reference): the answer comes after this returns.
        return [function () use (&$result) {
            return $result;
        }, function () use (&$error) {
            return $error;
        }];
    }

    public static function busException(ServiceError $error): BusException
    {
        return new BusException($error->errorCode, $error->getMessage(), array_values((array) ($error->data['problems'] ?? [])));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function throughService(Connection $connection, string $method, array $params): array
    {
        $id = $this->nextId++;
        $this->answers[$id] = null;
        $this->service->receive($connection, (string) json_encode(['id' => $id, 'method' => $method, 'params' => (object) $params]));
        $answer = $this->answers[$id];
        unset($this->answers[$id]);
        if (! is_array($answer)) {
            throw new RuntimeException("No answer to {$method}.");
        }
        if (isset($answer['error'])) {
            $error = (array) $answer['error'];
            throw new BusException((string) $error['code'], (string) $error['message'], array_values((array) ($error['problems'] ?? [])));
        }

        return (array) $answer['result'];
    }
}
