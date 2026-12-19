<?php

declare(strict_types=1);

namespace App\Aibus\Standard\V1;

/**
 * One line of the `REFS:` list (without its `- `): an issue, a repo, a link or another message on the bus.
 */
final readonly class Ref
{
    private const string LINK = 'https?:\/\/\S+';

    private function __construct(
        public RefKind $kind,
        public ?string $link = null,
        public ?string $key = null,
        public ?string $title = null,
        public ?string $target = null,
        public ?MessageId $message = null,
    ) {}

    public static function issue(string $key, string $title, string $link): self
    {
        return new self(RefKind::Issue, link: $link, key: $key, title: $title);
    }

    public static function repo(string $target, string $link): self
    {
        return new self(RefKind::Repo, link: $link, target: $target);
    }

    public static function link(string $link): self
    {
        return new self(RefKind::Link, link: $link);
    }

    public static function message(MessageId $id): self
    {
        return new self(RefKind::Message, message: $id);
    }

    /**
     * Reads one ref, or null when it is none of the four kinds.
     */
    public static function tryParse(string $text): ?self
    {
        $link = self::LINK;

        if (($id = MessageId::tryParse($text)) !== null) {
            return self::message($id);
        }

        if (preg_match("/^{$link}$/", $text) === 1) {
            return self::link($text);
        }

        if (preg_match("/^([A-Z][A-Z0-9_]*-[0-9]+) - (.+) - ({$link})$/", $text, $match) === 1) {
            return self::issue($match[1], $match[2], $match[3]);
        }

        if (preg_match("/^([A-Za-z0-9._-]+(?::[^\s#]+)?(?:#[0-9]+)?) - ({$link})$/", $text, $match) === 1) {
            return self::repo($match[1], $match[2]);
        }

        return null;
    }

    public function render(): string
    {
        return match ($this->kind) {
            RefKind::Issue => "{$this->key} - {$this->title} - {$this->link}",
            RefKind::Repo => "{$this->target} - {$this->link}",
            RefKind::Link => (string) $this->link,
            RefKind::Message => (string) $this->message,
        };
    }
}
