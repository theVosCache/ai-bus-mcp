<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * One message on a bus, as the standard describes it. A message built here is not checked yet: StandardRules and
 * BusChecks say whether it follows the standard.
 */
final readonly class Message
{
    /**
     * @param  ?string  $project  the project name (none for JOINED, LEFT and the CHECK IN types; optional for FYI)
     * @param  ?string  $tldr  the TLDR, or the optional message after the AI id or a CHECK IN type
     * @param  ?AgentId  $agent  the AI in line 1 of JOINED and LEFT
     * @param  list<Ref>  $refs
     * @param  list<MessageId>  $claims  the `CLAIMS:` list, only on LEFT
     * @param  ?AgentId  $signer  the writer, from the signature
     * @param  ?MessageId  $id  the opening message's id, from the signature
     */
    public function __construct(
        public MessageType $type,
        public ?string $project = null,
        public ?string $tldr = null,
        public ?AgentId $agent = null,
        public ?AgentId $addressedTo = null,
        public string $body = '',
        public array $refs = [],
        public array $claims = [],
        public ?AgentId $signer = null,
        public ?MessageId $id = null,
    ) {}

    /**
     * Whether this message opens its own thread (its id is its own), as opposed to a reply carrying the id of the
     * opening message. An FYI with an FY- id can be either; the bus decides by whether that id exists.
     */
    public function isOpening(): bool
    {
        return $this->id !== null && $this->id->type() === $this->type;
    }

    /**
     * The writer: the signer, or the AI in line 1 for JOINED and LEFT.
     */
    public function writer(): ?AgentId
    {
        return $this->signer ?? $this->agent;
    }
}
