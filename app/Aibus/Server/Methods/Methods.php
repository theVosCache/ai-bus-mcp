<?php

declare(strict_types=1);

namespace App\Aibus\Server\Methods;

use App\Aibus\Bus\BusException;
use App\Aibus\Server\BusState;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Deferred;
use TheVosCache\McpSuite\Service\Server\Handler;

/**
 * A group of aibus methods. Each method is a function of the call; a refusal of the bus (BusException) becomes the
 * service's error answer with its code, sentence and problems.
 */
abstract class Methods implements Handler
{
    public function __construct(protected readonly BusState $state) {}

    /**
     * @return array<string, callable(Call): (array<string, mixed>|Deferred)> method name => what it does
     */
    abstract protected function routes(): array;

    public function methods(): array
    {
        return array_keys($this->routes());
    }

    public function handle(Call $call): array|Deferred
    {
        try {
            return ($this->routes()[$call->method])($call);
        } catch (BusException $exception) {
            throw BusState::serviceError($exception);
        }
    }
}
