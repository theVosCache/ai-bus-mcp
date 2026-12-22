<?php

declare(strict_types=1);

namespace App\Aibus\Bus;

/**
 * What a writer asks to post: the parts of a message the writer chooses. aibus adds the signature and the id.
 */
final readonly class Draft
{
    /**
     * @param  ?string  $replyTo  the id of the opening message for a reply; null for a new message
     * @param  list<string>  $refs  one ref per entry, without the leading `- `
     * @param  ?int  $reviewers  how many reviewers a PR asks for, on a bus on version 2 of the standard; 1 when left out
     */
    public function __construct(
        public string $type,
        public ?string $tldr = null,
        public ?string $project = null,
        public string $body = '',
        public ?string $to = null,
        public array $refs = [],
        public ?string $replyTo = null,
        public ?int $reviewers = null,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public static function fromArray(array $params): self
    {
        $refs = $params['refs'] ?? [];
        if (is_string($refs)) {
            $refs = preg_split('/\R/', $refs) ?: [];
        }

        return new self(
            type: strtoupper(trim((string) ($params['type'] ?? ''))),
            tldr: isset($params['tldr']) ? (string) $params['tldr'] : null,
            project: isset($params['project']) && $params['project'] !== '' ? (string) $params['project'] : null,
            body: (string) ($params['body'] ?? ''),
            to: isset($params['to']) && $params['to'] !== '' ? (string) $params['to'] : null,
            refs: array_values(array_filter(array_map(fn ($ref): string => (string) preg_replace('/^- /', '', trim((string) $ref)), (array) $refs), fn (string $ref): bool => $ref !== '')),
            replyTo: isset($params['id']) && $params['id'] !== '' ? strtoupper((string) $params['id']) : null,
            reviewers: self::reviewers($params['reviewers'] ?? null),
        );
    }

    /**
     * @throws BusException when it is not a whole number
     */
    private static function reviewers(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) ?? throw BusException::invalid('reviewers is a whole number: how many reviewers the PR asks for.');
    }
}
