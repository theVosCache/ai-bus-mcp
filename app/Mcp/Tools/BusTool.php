<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Bus\BusException;
use App\Mcp\BusConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use RuntimeException;

/**
 * A bus tool: a thin call to the server's API. Refusals come back as tool errors with the server's sentence.
 */
abstract class BusTool extends Tool
{
    /**
     * @param  array<string, mixed>  $params
     */
    protected function call(string $method, array $params, float $timeout = 15.0): Response
    {
        try {
            $result = app(BusConnection::class)->call($method, $params, $timeout);
        } catch (BusException $exception) {
            return Response::error($exception->getMessage());
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::json($this->present($result));
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function present(array $result): array
    {
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    protected function busAndSession(JsonSchema $schema): array
    {
        return [
            'bus' => $schema->string()->description('The bus; the default bus when left out.'),
            'session' => $schema->string()->description('The session id from bus_session, when this MCP process is shared between chats. Left out: this connection\'s own session.'),
        ];
    }
}
