<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * A real `aibus mcp:start bus` process kept open, as one AI session: tool calls one by one, like an MCP client.
 */
final class McpProcess
{
    private Process $process;

    private InputStream $input;

    private int $nextId = 1;

    private string $buffer = '';

    public function __construct(string $client, string $home)
    {
        $this->input = new InputStream;
        $this->process = new Process([PHP_BINARY, base_path('aibus'), 'mcp:start', 'bus'], base_path(), [
            'AIBUS_HOME' => $home,
            'AIBUS_PERSON' => 'matthijs',
        ]);
        $this->process->setInput($this->input);
        $this->process->setTimeout(null);
        $this->process->start();

        $this->request('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass, 'clientInfo' => ['name' => $client, 'version' => '1']]);
        $this->input->write(json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])."\n");
    }

    /**
     * Calls a tool; returns the decoded JSON of its answer, or ['error' => text] for a tool error.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function tool(string $name, array $arguments = []): array
    {
        $result = $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $text = $result['result']['content'][0]['text'] ?? '';

        if (($result['result']['isError'] ?? false) === true) {
            return ['error' => $text];
        }

        return json_decode($text, true) ?? ['text' => $text];
    }

    public function kill(): void
    {
        $this->process->signal(SIGKILL);
        $this->process->wait();
    }

    public function stop(): void
    {
        $this->input->close();
        $this->process->stop(2);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params): array
    {
        $id = $this->nextId++;
        $this->input->write(json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params])."\n");

        $until = microtime(true) + 20;
        while (microtime(true) < $until) {
            $this->buffer .= $this->process->getIncrementalOutput();
            while (($end = strpos($this->buffer, "\n")) !== false) {
                $line = substr($this->buffer, 0, $end);
                $this->buffer = substr($this->buffer, $end + 1);
                $message = json_decode($line, true);
                if (is_array($message) && ($message['id'] ?? null) === $id) {
                    return $message;
                }
            }
            if (! $this->process->isRunning()) {
                throw new RuntimeException('mcp:start stopped: '.$this->process->getErrorOutput());
            }
            usleep(20_000);
        }

        throw new RuntimeException("No answer to {$method}: ".$this->process->getErrorOutput());
    }
}
