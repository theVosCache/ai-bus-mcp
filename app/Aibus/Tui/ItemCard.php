<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\CardList;
use TheVosCache\McpSuite\Tui\TextFit;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * One item on the Open or Closed tab as a card, or as one line where there is no room for cards.
 */
final class ItemCard
{
    /** The frame, the type and state, two lines of TLDR, and who it is from and for. */
    public const int HEIGHT = 6;

    private const int TLDR_LINES = 2;

    /**
     * @param  array<string, mixed>  $item
     * @param  string  $age  how long ago it was opened, or finished
     * @param  bool  $focused  the keys go to the cards, not to the thread next to them
     */
    public static function card(array $item, string $age, int $width, bool $chosen, bool $focused): Widget
    {
        $inner = $width - 4;
        $tldr = TextFit::wrap((string) $item['tldr'], $inner, self::TLDR_LINES);

        return CardList::card("{$item['bus']} · {$item['id']}", [
            TextFit::sides(
                [Span::fromString(implode(' · ', array_filter([(string) $item['type'], (string) $item['project']])))],
                [Span::styled(BusData::state($item), Style::default()->addModifier(Modifier::BOLD))],
                $inner,
            ),
            ...array_map(Line::fromString(...), array_pad($tldr, self::TLDR_LINES, ' ')),
            TextFit::sides(
                [Span::styled($item['poster'].' → '.($item['addressed_to'] ?? 'anyone'), Theme::muted())],
                [Span::styled($age, Theme::muted())],
                $inner,
            ),
        ], $width, $chosen, $focused);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public static function row(array $item, string $age, int $width, bool $chosen): Line
    {
        return TextFit::sides(
            [Span::styled(($chosen ? '> ' : '  ')."{$item['bus']} · {$item['id']} · {$item['tldr']}", $chosen ? Theme::highlight() : Style::default())],
            [Span::fromString(BusData::state($item)), Span::styled(" {$age}", Theme::muted())],
            $width,
        );
    }
}
