<?php

declare(strict_types=1);

namespace App\Aibus\Tui\Tabs;

use App\Aibus\Tui\TuiSettings;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Theme;
use Throwable;

/**
 * How this screen looks, for the user on this computer: items as a table or as cards (←→ or Enter). It counts at once and
 * is saved in the .env; no server or remote knows about it.
 */
final class SettingsTab extends BusTab
{
    public function title(): string
    {
        return 'Settings';
    }

    protected function rows(): array
    {
        return [['setting' => TuiSettings::ITEMS]];
    }

    protected function bars(): array
    {
        return [];
    }

    protected function body(): Widget
    {
        $options = [];
        foreach ([TuiSettings::TABLE => 'Table', TuiSettings::CARDS => 'Cards'] as $style => $label) {
            $chosen = ($style === TuiSettings::CARDS) === TuiSettings::showsCards();
            $options[] = Span::styled($chosen ? "[{$label}]" : " {$label} ", $chosen ? Theme::highlight() : Theme::muted());
            $options[] = Span::fromString(' ');
        }

        return Theme::pane('Settings', ParagraphWidget::fromLines(
            Line::fromSpans(Span::fromString('> Show items as   '), ...$options),
            Line::fromString(' '),
            Line::fromSpan(Span::styled('For Open and Closed. A table has more items on the screen.', Theme::muted())),
            Line::fromSpan(Span::styled('Cards show more of each item, with its thread next to them.', Theme::muted())),
        ));
    }

    protected function keys(): string
    {
        return '←→: table or cards';
    }

    protected function key(?string $char, ?KeyCode $code, ?array $row): void
    {
        if (! in_array($code, [KeyCode::Left, KeyCode::Right, KeyCode::Enter], true)) {
            return;
        }
        $style = TuiSettings::showsCards() ? TuiSettings::TABLE : TuiSettings::CARDS;
        try {
            TuiSettings::showItemsAs($style);
            TuiSettings::isSetInShell()
                ? $this->data->message->set(TuiSettings::ITEMS.' is set in your shell: that one wins the next time you start aibus tui.', true)
                : $this->data->message->set("Open and Closed show their items as {$style}.");
        } catch (Throwable $exception) {
            $this->data->message->set('Not saved, only for now: '.$exception->getMessage(), true);
        }
    }
}
