<?php

declare(strict_types=1);

namespace App\Aibus\Bus;

final readonly class Posted
{
    /**
     * @param  list<string>  $problems  why a message from a remote does not count; empty when it does
     * @param  list<string>  $warnings  what its writer should know, although it is posted
     */
    public function __construct(
        public string $bus,
        public int $event,
        public ?string $id,
        public string $type,
        public string $writer,
        public ?string $addressedTo,
        public string $text,
        public ?string $remoteState = null,
        public array $problems = [],
        public array $warnings = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bus' => $this->bus,
            'event' => $this->event,
            'id' => $this->id,
            'type' => $this->type,
            'writer' => $this->writer,
            'addressed_to' => $this->addressedTo,
            'text' => $this->text,
            ...($this->problems !== [] ? ['problems' => $this->problems] : []),
        ];
    }
}
