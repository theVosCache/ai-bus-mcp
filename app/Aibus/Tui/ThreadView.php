<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use Illuminate\Support\Facades\Date;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\ScrollablePreview;
use TheVosCache\McpSuite\Tui\TextFit;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * An item with its thread, as a conversation: each message on its own, with who wrote it and when on top, its text
 * behind a bar in the writer's colour, and an empty line between messages. Replies are indented under the opening
 * message. A long thread scrolls (↑↓, PgUp/PgDn, Home/End) down to its end.
 */
final class ThreadView
{
    private readonly ScrollablePreview $preview;

    /**
     * @param  array<string, mixed>  $item  the item as message.get gives it
     */
    public function __construct(public array $item)
    {
        $this->preview = new ScrollablePreview;
    }

    /**
     * @return bool whether it was a scroll key
     */
    public function scroll(object $event): bool
    {
        if ($this->preview->wheel($event)) {
            return true;
        }
        if (! $event instanceof CodedKeyEvent) {
            return false;
        }
        match ($event->code) {
            KeyCode::Up => $this->preview->scroll(-1),
            KeyCode::Down => $this->preview->scroll(1),
            KeyCode::PageUp => $this->preview->page(-1),
            KeyCode::PageDown => $this->preview->page(1),
            KeyCode::Home => $this->preview->top(),
            KeyCode::End => $this->preview->bottom(),
            default => null,
        };

        return in_array($event->code, [KeyCode::Up, KeyCode::Down, KeyCode::PageUp, KeyCode::PageDown, KeyCode::Home, KeyCode::End], true);
    }

    /**
     * @param  bool  $focused  the keys go to this thread, next to something else
     */
    public function widget(bool $focused = false): Widget
    {
        $item = $this->item;

        return $this->preview->widget(
            fn (int $total, int $height, int $scroll): string => trim('Thread '.ScrollablePreview::position($total, $height, $scroll)),
            "{$item['bus']}/{$item['id']}",
            md5((string) json_encode($item)),
            fn (int $width): array => $this->lines($width),
            $focused,
        );
    }

    /**
     * @return list<Line>
     */
    private function lines(int $width): array
    {
        $item = $this->item;
        $width = max(20, $width);
        $top = "{$item['bus']}/{$item['id']}  {$item['type']}  ".BusData::state($item).($item['holder'] ? "  · held by {$item['holder']}" : '')
            .(isset($item['reviewers']) ? '  · reviewers '.count($item['places'])."/{$item['reviewers']}".($item['places'] !== [] ? ': '.implode(', ', $item['places']) : '') : '');
        // Every line is made to fit here: the preview counts them to know where the thread ends.
        $lines = [
            ...self::styled($top, $width, Theme::accent()->addModifier(Modifier::BOLD)),
            Line::fromString(' '),
        ];

        foreach ($item['thread'] as $index => $event) {
            $indent = $index === 0 ? '' : '    ';
            $colour = self::colourOf((string) $event['writer']);
            $when = LocalTime::format(Date::parse($event['created_at']), 'Y-m-d H:i');

            $room = $width - mb_strlen($indent);

            $lines[] = TextFit::sides([
                Span::fromString($indent),
                Span::styled((string) $event['writer'], Style::default()->fg($colour)->addModifier(Modifier::BOLD)),
                Span::styled("  {$when}  #{$event['event']}", Theme::muted()),
            ], [], $width);
            [$note, $noteColour] = match (($event['problems'] ?? []) !== [] ? 'problems' : ($event['remote'] ?? null)) {
                'problems' => ['does not follow the standard, does not count: '.implode(' ', $event['problems']), AnsiColor::Red],
                'pending' => ['waiting to be sent', AnsiColor::Yellow],
                'refused' => ['refused by the remote: '.implode(' ', $event['remote_problems'] ?? []), AnsiColor::Red],
                default => [null, AnsiColor::Red],
            };
            if ($note !== null) {
                array_push($lines, ...self::styled($note, $room, Style::default()->fg($noteColour), $indent));
            }
            foreach (TextFit::wrap((string) $event['text'], $room - 2) as $textLine) {
                $lines[] = Line::fromSpans(Span::fromString($indent), Span::styled('│ ', Style::default()->fg($colour)), Span::fromString($textLine));
            }
            $lines[] = Line::fromString(' ');
        }

        return $lines;
    }

    /**
     * @return list<Line>
     */
    private static function styled(string $text, int $width, Style $style, string $indent = ''): array
    {
        return array_map(fn (string $line): Line => Line::fromSpans(Span::fromString($indent), Span::styled($line, $style)), TextFit::wrap($text, $width));
    }

    /**
     * The same colour for a writer every time; the person (user@) always in white.
     */
    private static function colourOf(string $writer): AnsiColor
    {
        if (str_starts_with($writer, 'user@')) {
            return AnsiColor::White;
        }

        $colours = [AnsiColor::Cyan, AnsiColor::Green, AnsiColor::Yellow, AnsiColor::Magenta, AnsiColor::LightBlue, AnsiColor::LightRed];

        return $colours[crc32($writer) % count($colours)];
    }
}
