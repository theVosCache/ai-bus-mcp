<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;

/**
 * A single-line text field with a cursor and a selection (copied and trimmed from mdvrc-v2). php-tui only draws,
 * so the keys are handled here, one at a time. A masked field shows dots, for secrets.
 */
final class TextInput
{
    private string $value = '';

    private int $cursor = 0;

    /** Where a selection started; it runs between this and the cursor. Null when nothing is selected. */
    private ?int $anchor = null;

    public function __construct(string $value = '', private readonly bool $masked = false)
    {
        $this->setValue($value);
    }

    public function value(): string
    {
        return $this->value;
    }

    public function setValue(string $value): void
    {
        $this->value = str_replace(["\n", "\r"], '', $value);
        $this->cursor = mb_strlen($this->value);
        $this->anchor = null;
    }

    public function clear(): void
    {
        $this->setValue('');
    }

    public function hasSelection(): bool
    {
        return $this->anchor !== null && $this->anchor !== $this->cursor;
    }

    /**
     * @return bool whether the input used the key
     */
    public function handle(object $event): bool
    {
        if ($event instanceof CharKeyEvent) {
            if (($event->modifiers & KeyModifiers::ALT) !== 0) {
                return false;
            }
            if (($event->modifiers & KeyModifiers::CONTROL) !== 0) {
                // Ctrl+A selects everything, Ctrl+U clears the field.
                return match (strtolower($event->char)) {
                    'a' => $this->selectAll(),
                    'u' => $this->clearKey(),
                    default => false,
                };
            }
            $this->insert($event->char);

            return true;
        }

        if (! $event instanceof CodedKeyEvent) {
            return false;
        }

        $extend = ($event->modifiers & KeyModifiers::SHIFT) !== 0;

        return match ($event->code) {
            KeyCode::Backspace => $this->backspace(),
            KeyCode::Delete => $this->deleteForward(),
            KeyCode::Left => $this->hasSelection() && ! $extend ? $this->collapse(false) : $this->moveTo($this->cursor - 1, $extend),
            KeyCode::Right => $this->hasSelection() && ! $extend ? $this->collapse(true) : $this->moveTo($this->cursor + 1, $extend),
            KeyCode::Home => $this->moveTo(0, $extend),
            KeyCode::End => $this->moveTo(mb_strlen($this->value), $extend),
            default => false,
        };
    }

    /**
     * The field as one line: the cursor is a block on the character under it, a selection is highlighted. Without
     * focus it is the plain text, or the placeholder (muted) when the field is empty.
     */
    public function line(bool $focused, string $placeholder = ''): Line
    {
        $shown = $this->masked ? str_repeat('•', mb_strlen($this->value)) : $this->value;

        if (! $focused) {
            return $shown === '' ? Line::fromSpans(Span::styled($placeholder, Theme::muted())) : Line::fromString($shown);
        }

        [$from, $to] = $this->selection();
        $spans = [];
        $before = mb_substr($shown, 0, $from);
        if ($before !== '') {
            $spans[] = Span::fromString($before);
        }
        if ($from !== $to) {
            $spans[] = Span::styled(mb_substr($shown, $from, $to - $from), Theme::highlight());
        }
        $after = mb_substr($shown, $to);
        $under = mb_substr($after, 0, 1);
        $caret = Theme::accent()->addModifier(Modifier::REVERSED);
        if ($this->cursor === $to) {
            $spans[] = Span::styled($under === '' ? ' ' : $under, $caret);
            $after = mb_substr($after, 1);
        }
        if ($after !== '') {
            $spans[] = Span::fromString($after);
        }
        if ($shown === '' && $placeholder !== '') {
            $spans[] = Span::styled(' '.$placeholder, Theme::muted());
        }

        return Line::fromSpans(...$spans);
    }

    private function selectAll(): bool
    {
        $this->anchor = 0;
        $this->cursor = mb_strlen($this->value);

        return true;
    }

    private function clearKey(): bool
    {
        $this->clear();

        return true;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function selection(): array
    {
        if ($this->anchor === null) {
            return [$this->cursor, $this->cursor];
        }

        return [min($this->anchor, $this->cursor), max($this->anchor, $this->cursor)];
    }

    private function deleteSelection(): bool
    {
        if (! $this->hasSelection()) {
            $this->anchor = null;

            return false;
        }

        [$from, $to] = $this->selection();
        $this->value = mb_substr($this->value, 0, $from).mb_substr($this->value, $to);
        $this->cursor = $from;
        $this->anchor = null;

        return true;
    }

    private function collapse(bool $toEnd): bool
    {
        [$from, $to] = $this->selection();
        $this->cursor = $toEnd ? $to : $from;
        $this->anchor = null;

        return true;
    }

    private function insert(string $text): void
    {
        $text = str_replace(["\n", "\r"], '', $text);
        $this->deleteSelection();
        $this->value = mb_substr($this->value, 0, $this->cursor).$text.mb_substr($this->value, $this->cursor);
        $this->cursor += mb_strlen($text);
    }

    private function backspace(): bool
    {
        if (! $this->deleteSelection() && $this->cursor > 0) {
            $this->value = mb_substr($this->value, 0, $this->cursor - 1).mb_substr($this->value, $this->cursor);
            $this->cursor--;
        }

        return true;
    }

    private function deleteForward(): bool
    {
        if (! $this->deleteSelection()) {
            $this->value = mb_substr($this->value, 0, $this->cursor).mb_substr($this->value, $this->cursor + 1);
        }

        return true;
    }

    private function moveTo(int $position, bool $extend): bool
    {
        $this->anchor = $extend ? ($this->anchor ?? $this->cursor) : null;
        $this->cursor = max(0, min(mb_strlen($this->value), $position));

        return true;
    }
}
