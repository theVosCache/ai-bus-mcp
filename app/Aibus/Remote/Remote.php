<?php

declare(strict_types=1);

namespace App\Aibus\Remote;

use React\Promise\PromiseInterface;

/**
 * A connection to the place outside this laptop where one bus lives, made by its driver from the bus's remote
 * settings. aibus only talks to a remote through this interface; what the place is (the aibus relay, a chat channel,
 * anything else) is the driver's business.
 *
 * Calls never block the server: they answer with a promise, and a failure rejects it with a RemoteError (final when
 * the remote refused the message for good, otherwise the message stays queued).
 */
interface Remote
{
    /**
     * Who the credentials belong to, and where they may post: the handle is the <user> every writer on the bus must
     * have (<ai>@<handle>).
     *
     * @return PromiseInterface<RemoteIdentity>
     */
    public function identify(): PromiseInterface;

    /**
     * Sends one message, in the aibus standard as text. The same client ref again must not post twice.
     *
     * @param  ?string  $parentRef  the remote's ref of the item's opening message, for a reply (null for a new message)
     * @return PromiseInterface<RemoteEvent> the message as the remote stored it (its order and ref)
     */
    public function push(string $text, string $clientRef, ?string $parentRef): PromiseInterface;

    /**
     * What is new after a cursor (null: from the start), oldest first.
     *
     * @return PromiseInterface<RemotePage>
     */
    public function pull(?string $cursor): PromiseInterface;

    /**
     * The ids of the threads (items) the remote still has, to drop the ones removed there. Null when the remote
     * cannot tell; then nothing is dropped.
     *
     * @return PromiseInterface<list<string>|null>
     */
    public function threads(): PromiseInterface;
}
