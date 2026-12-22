<?php

declare(strict_types=1);

namespace App\Aibus\RemoteDrivers\Relay;

use App\Aibus\Remote\Remote;
use App\Aibus\Remote\RemoteError;
use App\Aibus\Remote\RemoteEvent;
use App\Aibus\Remote\RemoteIdentity;
use App\Aibus\Remote\RemotePage;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use Throwable;

/**
 * One bus on the aibus relay over HTTPS with the person's token. The relay's `seq` is the order and the ref; the
 * cursor is the last seq read. Every request says which version of the message standard aibus reads.
 */
final readonly class RelayRemote implements Remote
{
    public const int PAGE = 500;

    /** Tells the relay up to which version of the message standard this aibus reads. */
    private const array STANDARD = ['Aibus-Standard' => '2'];

    public function __construct(
        private Browser $browser,
        private string $url,
        private string $token,
        private string $bus,
    ) {}

    public function identify(): PromiseInterface
    {
        return $this->request('GET', 'me')->then(fn (array $body) => new RemoteIdentity(
            name: (string) ($body['data']['name'] ?? ''),
            handle: (string) ($body['data']['handle'] ?? ''),
            canUseBus: in_array($this->bus, array_map(strval(...), (array) ($body['data']['buses'] ?? [])), true),
        ));
    }

    public function push(string $text, string $clientRef, ?string $parentRef): PromiseInterface
    {
        return $this->request('POST', $this->events(), ['text' => $text, 'client_ref' => $clientRef])
            ->then(fn (array $body) => $this->event((array) ($body['data'] ?? [])));
    }

    public function pull(?string $cursor): PromiseInterface
    {
        $after = (int) ($cursor ?? 0);

        return $this->request('GET', $this->events().'?'.http_build_query(['after' => $after, 'limit' => self::PAGE]))
            ->then(function (array $body) use ($after) {
                $events = array_map($this->event(...), array_values(array_filter((array) ($body['data'] ?? []), is_array(...))));

                return new RemotePage($events, (string) max($after, (int) ($body['next_after'] ?? $after)), count($events) >= self::PAGE, self::standard($body));
            });
    }

    /**
     * The relay has no list of its threads, so this reads all its events and keeps their ids. A bus with many events
     * makes this slow; RemoteSync only asks now and then.
     */
    public function threads(): PromiseInterface
    {
        return $this->threadsAfter(0, []);
    }

    /**
     * @param  array<string, true>  $ids
     * @return PromiseInterface<list<string>>
     */
    private function threadsAfter(int $after, array $ids): PromiseInterface
    {
        return $this->request('GET', $this->events().'?'.http_build_query(['after' => $after, 'limit' => self::PAGE]))
            ->then(function (array $body) use ($after, $ids) {
                $events = array_values(array_filter((array) ($body['data'] ?? []), is_array(...)));
                foreach ($events as $event) {
                    if (is_string($event['id'] ?? null) && $event['id'] !== '') {
                        $ids[strtoupper($event['id'])] = true;
                    }
                }
                $next = (int) ($body['next_after'] ?? $after);

                return count($events) >= self::PAGE && $next > $after ? $this->threadsAfter($next, $ids) : array_keys($ids);
            });
    }

    private function events(): string
    {
        return 'buses/'.rawurlencode($this->bus).'/events';
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function event(array $event): RemoteEvent
    {
        $seq = (int) ($event['seq'] ?? 0);

        return new RemoteEvent($seq, (string) $seq, (string) ($event['text'] ?? ''), isset($event['created_at']) ? (string) $event['created_at'] : null);
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private static function standard(array $body): ?int
    {
        return is_int($body['standard'] ?? null) ? $body['standard'] : null;
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return PromiseInterface<array<string, mixed>>
     */
    private function request(string $method, string $path, ?array $body = null): PromiseInterface
    {
        $headers = ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json', ...self::STANDARD];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        /** @var PromiseInterface<array<string, mixed>> */
        return $this->browser
            ->request($method, $this->url.'/api/v1/'.$path, $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->then(
                /** @return array<string, mixed> */
                function (ResponseInterface $response): array {
                    $status = $response->getStatusCode();
                    $decoded = json_decode((string) $response->getBody(), true);
                    if ($status < 200 || $status >= 300) {
                        throw self::error($status, $decoded);
                    }

                    return is_array($decoded) ? $decoded : [];
                },
                function (Throwable $error) {
                    throw $error instanceof RemoteError ? $error : RemoteError::unreachable($error->getMessage());
                },
            );
    }

    /**
     * 422 and 409 refuse the message for good (the standard, a thread rule, an id or client ref taken); everything
     * else keeps it queued. 426: the bus is on a version of the standard this aibus cannot read.
     */
    private static function error(int $status, mixed $body): RemoteError
    {
        $body = is_array($body) ? $body : [];
        $code = is_string($body['code'] ?? null) ? $body['code'] : 'http_'.$status;
        $message = is_string($body['message'] ?? null) ? $body['message'] : "The relay answered with HTTP {$status}.";
        $problems = array_values(array_filter((array) ($body['problems'] ?? []), is_string(...)));

        return match (true) {
            $status === 401 => new RemoteError('The relay does not accept the token (HTTP 401): it may have expired or been revoked. Make a new token and set it with aibus bus:remote <bus> --change=token.', 'unauthorized'),
            $status === 422, $status === 409 => new RemoteError($message, $code, $problems, final: true, standard: self::standard($body)),
            $status === 426 => new RemoteError("This aibus is too old for the bus. {$message}", $code, $problems),
            default => new RemoteError($message, $code, $problems),
        };
    }
}
