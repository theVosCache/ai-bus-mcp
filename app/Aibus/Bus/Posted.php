<?php

declare(strict_types=1);

namespace App\Aibus\Bus;

final readonly class Posted
{
    public function __construct(
        public string $bus,
        public int $event,
        public ?string $id,
        public string $type,
        public string $writer,
        public ?string $addressedTo,
        public string $text,
        public ?string $remoteState = null,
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
        ];
    }
}
