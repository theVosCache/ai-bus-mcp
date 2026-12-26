<?php

declare(strict_types=1);

namespace App\Aibus\Server\Methods;

use App\Aibus\Bus\BusException;
use App\Aibus\Bus\BusStore;
use App\Aibus\Bus\Draft;
use App\Aibus\Bus\Posted;
use App\Aibus\Server\BusState;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Deferred;

/**
 * The messages: message.list, message.get, message.post, message.reply, message.close, message.merge, history and prune.
 */
final class MessageMethods extends Methods
{
    protected function routes(): array
    {
        return [
            'message.list' => fn (Call $call): array => ['items' => $this->state->store->list($this->state->busOf($call->params), $this->filters($call->params))],
            'message.get' => fn (Call $call): array => $this->state->store->get($this->state->busOf($call->params), (string) ($call->params['id'] ?? '')),
            'message.post' => fn (Call $call): array|Deferred => $this->post($call, 'message.post', $call->params),
            'message.reply' => fn (Call $call): array|Deferred => $this->post($call, 'message.reply', $call->params),
            'message.close' => fn (Call $call): array|Deferred => $this->post($call, 'message.reply', [...$call->params, 'type' => 'CLOSED', 'tldr' => $call->params['tldr'] ?? 'Closed']),
            'message.merge' => $this->merge(...),
            'history' => $this->history(...),
            'prune' => $this->prune(...),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|Deferred
     */
    private function post(Call $call, string $method, array $params): array|Deferred
    {
        $agent = $this->state->writer($call->connection, $params);
        $bus = $this->state->busOf($params);
        $draft = Draft::fromArray($params);

        if ($method === 'message.post' && $draft->replyTo !== null) {
            throw BusException::invalid('message.post starts a new message; use message.reply to reply in a thread.');
        }
        if ($method === 'message.reply' && $draft->replyTo === null) {
            throw BusException::invalid('message.reply needs the id of the message it replies to.');
        }
        if (in_array($draft->type, ['JOINED', 'LEFT', 'CHECK IN'], true)) {
            throw BusException::refused("aibus posts {$draft->type} itself.");
        }

        $this->state->posting = true;
        try {
            $posted = $this->state->store->post($bus, $draft, $agent);
        } catch (BusException $exception) {
            $this->state->store->logActivity($bus, $agent, $method, false);
            throw $exception;
        } finally {
            $this->state->posting = false;
        }
        $this->state->touch($call->connection, $params);

        $message = [...$posted->toArray(), ...($posted->warnings !== [] ? ['warnings' => $posted->warnings] : [])];
        if ($posted->remoteState !== BusStore::PENDING) {
            return $message;
        }

        $answer = fn () => [...$message, 'remote' => $this->remoteAnswer($posted)];

        return $this->state->later($this->state->remoteSync->sync($bus)->then($answer), BusState::REMOTE_POST_SECONDS, $answer);
    }

    /**
     * Marks a PR of the user's own agents as merged. Version 1 lets anyone post a MERGED; this does not.
     *
     * @return array<string, mixed>|Deferred
     */
    private function merge(Call $call): array|Deferred
    {
        $item = $this->state->store->get($this->state->busOf($call->params), (string) ($call->params['id'] ?? ''));
        $user = $this->state->writer($call->connection, $call->params)->user;
        if ($item['type'] === 'PR' && ! str_ends_with((string) $item['poster'], '@'.$user)) {
            throw BusException::refused("Only a PR of your own agents is marked as merged this way; this one is from {$item['poster']}.");
        }

        return $this->post($call, 'message.reply', [...$call->params, 'type' => 'MERGED', 'tldr' => $call->params['tldr'] ?? 'Merged']);
    }

    /**
     * What happened to a post on a remote bus: sent (with the remote's seq), refused by the remote (it does not count),
     * or queued (sent when the remote can be reached).
     *
     * @return array<string, mixed>
     */
    private function remoteAnswer(Posted $posted): array
    {
        $state = $this->state->store->remoteState($posted->event) ?? ['state' => BusStore::PENDING, 'seq' => null, 'problems' => []];

        return match ($state['state']) {
            BusStore::SENT => ['state' => 'sent', 'seq' => $state['seq']],
            BusStore::REFUSED => [
                'state' => 'refused',
                'problems' => $state['problems'],
                'note' => 'The remote refused this message, so it does not count (for a claim: someone else was first). Read the item again with bus_get.',
            ],
            default => [
                'state' => 'queued',
                'note' => 'Not sent yet'.(($error = $this->state->remoteSync->state($posted->bus)['error'] ?? null) !== null ? ": {$error}" : '.').' aibus sends it as soon as the remote can be reached.',
            ],
        };
    }

    /**
     * The newest events (`limit`, 100 when left out), or with `day` every event of that day (`limit` only when given).
     *
     * @return array<string, mixed>
     */
    private function history(Call $call): array
    {
        $bus = isset($call->params['bus']) ? $this->state->buses->resolve((string) $call->params['bus']) : null;
        $limit = isset($call->params['limit']) ? (int) $call->params['limit'] : null;
        $day = $call->params['day'] ?? null;
        if ($day === null) {
            return ['events' => $this->state->store->history($bus, $limit ?? 100)];
        }

        return ['events' => $this->state->store->historyOfDay(is_string($day) ? $day : (string) json_encode($day), $bus, $limit)];
    }

    /**
     * Removes the items finished more than `days` ago (the retention when left out), with their messages. With
     * `dry_run` it only counts them. Only the user prunes.
     *
     * @return array<string, mixed>
     */
    private function prune(Call $call): array
    {
        $this->state->requireUser($call->connection, 'Only the user cleans up closed items (aibus item:prune).');

        $days = max(0, (int) ($call->params['days'] ?? config('aibus.retention_days')));
        if (($call->params['dry_run'] ?? false) === true) {
            return ['days' => $days, 'count' => $this->state->store->prunable($days), 'removed' => false];
        }

        return ['days' => $days, 'count' => $this->state->pruneNow($days), 'removed' => true];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function filters(array $params): array
    {
        return array_intersect_key($params, array_flip(['type', 'state', 'writer', 'to', 'project', 'all']));
    }
}
