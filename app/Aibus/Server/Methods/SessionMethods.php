<?php

declare(strict_types=1);

namespace App\Aibus\Server\Methods;

use App\Aibus\Bus\BusException;
use App\Aibus\Server\BusState;
use App\Aibus\Server\Session;
use TheVosCache\McpSuite\Abms\AgentId;
use TheVosCache\McpSuite\Service\Server\Call;

/**
 * Sessions of AIs: session.open (after hello: who the AI is), session.resume (after a restart of the service) and
 * session.list. Sessions live in the service's memory only.
 */
final class SessionMethods extends Methods
{
    protected function routes(): array
    {
        return [
            'session.open' => $this->open(...),
            'session.resume' => $this->resume(...),
            'session.list' => fn (Call $call): array => ['sessions' => $this->state->sessionList()],
        ];
    }

    /**
     * Opens a session. With `ai` an MCP client says which AI it is (claude, codex), as aibus knows it by its MCP
     * client name: the connection becomes that AI at aibus's person. With `agent` the AI names itself (<ai>@<user>,
     * a label like every agent id). Without either the session is for the AI the connection is. The first session of
     * a connection becomes its default. The answer says who the person, the agent and the session are.
     *
     * @return array<string, mixed>
     */
    private function open(Call $call): array
    {
        $connection = $call->connection;
        $this->state->requireAi($connection);
        $person = (string) config('aibus.person');
        $this->nameAi($call);

        $agent = $this->state->agentOf($connection);
        if (isset($call->params['agent']) && $call->params['agent'] !== '') {
            $agent = AgentId::tryParse((string) $call->params['agent']);
            if ($agent === null || $agent->isPerson()) {
                throw BusException::invalid("'{$call->params['agent']}' is not an agent id: lowercase <ai>@<user>, for example claude@matthijs.");
            }
        }
        if (! $agent instanceof AgentId) {
            throw BusException::invalid(BusState::NAME_YOURSELF);
        }

        $session = $this->state->newSession($connection, $agent);
        $connection->attributes['default_session'] ??= $session->id;

        return ['person' => $person, 'session' => $session->id, 'agent' => (string) $agent];
    }

    /**
     * After a restart of the service a client opens its sessions again, with the buses they watched (and, with `ai`,
     * says again which AI it is). Watching goes on without a new JOINED when the agent still counts as watching.
     *
     * @return array<string, mixed>
     */
    private function resume(Call $call): array
    {
        $connection = $call->connection;
        $this->state->requireAi($connection);
        $this->nameAi($call);
        $resumed = [];

        foreach ((array) ($call->params['sessions'] ?? []) as $entry) {
            $entry = (array) $entry;
            $id = (string) ($entry['id'] ?? '');
            if ($id === '' || isset($this->state->sessions[$id])) {
                continue;
            }
            $agent = isset($entry['agent']) ? AgentId::tryParse((string) $entry['agent']) : $this->state->agentOf($connection);
            if (! $agent instanceof AgentId) {
                continue;
            }
            $session = new Session($id, $connection->id, $agent);
            $this->state->sessions[$id] = $session;
            foreach ((array) ($entry['watching'] ?? []) as $bus) {
                try {
                    $this->state->startWatching($session, (string) $bus);
                } catch (BusException) {
                    // A bus that is gone, or watched by another session now: not resumed.
                }
            }
            $resumed[] = ['id' => $id, 'agent' => (string) $agent, 'watching' => array_keys($session->watching)];
            if (($entry['default'] ?? false) === true) {
                $current = $this->state->defaultSessionOf($connection);
                $fresh = $current !== null ? ($this->state->sessions[$current] ?? null) : null;
                if ($fresh !== null && $fresh->id !== $id && $fresh->watching === []) {
                    unset($this->state->sessions[$fresh->id]);
                }
                $connection->attributes['default_session'] = $id;
            }
        }

        return ['sessions' => $resumed];
    }

    /**
     * With `ai`, an MCP client says which AI it is: the connection becomes that AI at aibus's person.
     */
    private function nameAi(Call $call): void
    {
        $ai = (string) ($call->params['ai'] ?? '');
        if ($ai === '') {
            return;
        }
        $person = (string) config('aibus.person');
        $named = AgentId::tryParse("{$ai}@{$person}");
        if ($named === null || $named->isPerson()) {
            throw BusException::invalid("'{$ai}' is not an AI name for an agent id.");
        }
        $call->connection->attributes['agent'] = $named;
    }
}
