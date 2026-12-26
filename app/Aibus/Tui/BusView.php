<?php

declare(strict_types=1);

namespace App\Aibus\Tui;

use App\Aibus\Bus\BusException;
use App\Aibus\Remote\ConnectLine;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Text\Text;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\TextInput;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * One bus on its own screen (Enter on the Buses tab): what it is, who watches it, and its remote. The remote's
 * settings are edited in a form built from the driver's own list of settings, so any driver works here; secret
 * settings are typed hidden and only shown as `…last4`. Each setting is an input field (`TextInput`). Saving asks the remote first (the server checks the
 * credentials), as `aibus bus:remote` does.
 */
final class BusView
{
    /** @var array<string, mixed> the bus as bus.list gives it */
    private array $info = [];

    /** @var array<string, mixed>|null the answer of bus.remote (settings, handle, warnings, sync) */
    private ?array $remote = null;

    private ?string $remoteError = null;

    /** @var list<array<string, mixed>> */
    private array $drivers = [];

    private ?RemoteForm $form = null;

    /** The driver list shown to pick one (a local bus getting a remote): the selected index. */
    private ?int $picking = null;

    private bool $confirmRemove = false;

    public function __construct(
        private readonly Backend $backend,
        private readonly StatusMessage $status,
        public readonly string $bus,
    ) {
        $this->load(check: true);
    }

    /**
     * Loads the bus again. With `check` the remote is asked about the credentials too (a call to the remote, so only
     * when the screen opens, after a change and on `t`).
     */
    public function load(bool $check = false): void
    {
        try {
            $info = null;
            foreach ($this->backend->call('bus.list')['buses'] ?? [] as $bus) {
                if ($bus['name'] === $this->bus) {
                    $info = $bus;
                }
            }
            if ($info === null) {
                throw new BusException('not_found', "There is no bus '{$this->bus}' anymore.");
            }
            $this->info = $info;
            if (($info['remote'] ?? null) === null) {
                $this->remote = null;
                $this->remoteError = null;
            } elseif ($check) {
                try {
                    $this->remote = $this->backend->call('bus.remote', ['bus' => $this->bus]);
                    $this->remoteError = null;
                } catch (BusException|RuntimeException $exception) {
                    $this->remoteError = $exception->getMessage();
                }
            }
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);
        }
    }

    /**
     * @return bool true when the screen closes
     */
    public function handle(object $event): bool
    {
        if ($this->form instanceof RemoteForm) {
            $this->handleForm($this->form, $event);

            return false;
        }
        if ($event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) !== 0) {
            return false;
        }

        $char = $event instanceof CharKeyEvent ? $event->char : null;
        $code = $event instanceof CodedKeyEvent ? $event->code : null;
        if ($this->picking !== null) {
            $this->handlePicker($char, $code);

            return false;
        }
        if ($this->confirmRemove) {
            if ($char === 'y') {
                $this->confirmRemove = false;
                $this->act('bus.remote.remove', ['bus' => $this->bus], "'{$this->bus}' is a local bus again.");
            } elseif ($char === 'n' || $code === KeyCode::Esc) {
                $this->confirmRemove = false;
            }

            return false;
        }

        $isRemote = ($this->info['remote'] ?? null) !== null;

        match (true) {
            $code === KeyCode::Esc, $char === 'q' => null,
            $char === 'e' && $isRemote => $this->openForm((string) $this->info['remote'], false),
            $char === 'r' && ! $isRemote => $this->pickDriver(),
            $char === 'x' && $isRemote => $this->confirmRemove = true,
            $char === 't' && $isRemote => $this->check(),
            $char === 's' && $isRemote => $this->act('bus.sync', ['bus' => $this->bus], "Synced '{$this->bus}'.", check: false),
            default => null,
        };

        return $code === KeyCode::Esc || $char === 'q';
    }

    /**
     * While a form, the driver list or the question is open, Tab and Esc are for it.
     */
    public function isEditing(): bool
    {
        return $this->form !== null || $this->picking !== null || $this->confirmRemove;
    }

    public function hint(): string
    {
        if ($this->form !== null) {
            return 'Paste a connect line or type   Tab/↑↓: setting   Ctrl+U: clear   Enter: next, saves on the last   Ctrl+S: save   Esc: cancel';
        }
        if ($this->picking !== null) {
            return '↑↓: driver   Enter: choose   Esc: cancel';
        }

        return ($this->info['remote'] ?? null) !== null
            ? 'Esc: back   e: edit remote settings   t: check the credentials   s: sync now   x: make local'
            : 'Esc: back   r: put this bus on a remote';
    }

    public function widget(): Widget
    {
        if ($this->form instanceof RemoteForm) {
            return $this->formWidget($this->form);
        }
        if ($this->picking !== null) {
            return Theme::pane("Bus {$this->bus} · put it on a remote: choose the kind", $this->pickerWidget());
        }

        $body = Theme::pane("Bus · {$this->bus}", ParagraphWidget::fromText(Text::fromLines(...$this->lines())));

        return $this->confirmRemove
            ? Theme::overlay($body, 'Confirm', "Make '{$this->bus}' a local bus again?\nIts messages stay here; what was not sent yet is not sent anymore. The remote keeps its own copy.\n\ny: yes   n: no")
            : $body;
    }

    /**
     * @return list<Line>
     */
    private function lines(): array
    {
        $info = $this->info;
        $lines = [
            $this->row('Bus', $this->bus.(($info['default'] ?? false) ? '  (default)' : '')),
            $this->row('Where', (string) ($info['where'] ?? 'local: only on this laptop')),
            $this->row('Watching', implode(', ', $info['watching'] ?? []) ?: 'nobody'),
        ];

        if (($info['remote'] ?? null) === null) {
            $lines[] = Line::fromString(' ');
            $lines[] = Line::fromSpans(Span::styled('A local bus: its messages stay on this laptop. Press r to put it on a remote (only while it has no messages).', Theme::muted()));

            return $lines;
        }

        if (isset($info['sync'])) {
            $lines[] = $this->row('Sync', self::syncLine($info['sync']));
        }
        $lines[] = Line::fromString(' ');
        $lines[] = Line::fromSpans(Span::styled('Remote: '.$info['remote'], Theme::accent()->addModifier(Modifier::BOLD)));

        if ($this->remote !== null) {
            foreach ($this->fieldsOf((string) $info['remote']) as $field) {
                $value = $this->remote['settings'][$field['key']] ?? null;
                $lines[] = $this->row('  '.($field['label'] ?? $field['key']), $value ?? '–', $value === null ? Theme::muted() : null);
            }
            if (($this->remote['handle'] ?? '') !== '') {
                $lines[] = $this->row('Known as', "{$this->remote['name']} ({$this->remote['handle']}): writers on this bus are <ai>@{$this->remote['handle']}");
            }
            foreach ($this->remote['warnings'] ?? [] as $warning) {
                $lines[] = Line::fromSpans(Span::styled('! '.$warning, Theme::danger()));
            }
        }
        if ($this->remoteError !== null) {
            $lines[] = Line::fromSpans(Span::styled('! '.$this->remoteError, Theme::danger()));
        }

        return $lines;
    }

    private function row(string $label, string $value, ?Style $style = null): Line
    {
        return Line::fromSpans(
            Span::styled(str_pad($label, 20), Theme::muted()),
            $style !== null ? Span::styled($value, $style) : Span::fromString($value),
        );
    }

    /**
     * @param  array<string, mixed>  $sync
     */
    public static function syncLine(array $sync): string
    {
        $when = $sync['synced_at'] !== null ? LocalTime::format(Date::parse($sync['synced_at']), 'H:i:s') : 'not yet';
        $line = "{$when} · {$sync['pending']} waiting";

        return $sync['error'] !== null ? "{$line} · {$sync['error']}" : $line;
    }

    private function check(): void
    {
        $this->load(check: true);
        if ($this->remoteError === null) {
            $this->status->set(($this->remote['warnings'] ?? []) === [] ? 'The remote accepts the credentials.' : 'The remote answered; see the warnings.');
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function act(string $method, array $params, string $done, bool $check = true): void
    {
        try {
            $this->backend->call($method, $params);
            $this->status->set($done);
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);
        }
        $this->load($check);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadDrivers(): array
    {
        if ($this->drivers === []) {
            try {
                $this->drivers = array_values((array) ($this->backend->call('remote.drivers')['drivers'] ?? []));
            } catch (BusException|RuntimeException $exception) {
                $this->status->set($exception->getMessage(), true);
            }
        }

        return $this->drivers;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fieldsOf(string $driver): array
    {
        return $this->driver($driver)['settings'] ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function driver(string $name): ?array
    {
        foreach ($this->loadDrivers() as $candidate) {
            if ($candidate['name'] === $name) {
                return $candidate;
            }
        }

        return null;
    }

    private function pickDriver(): void
    {
        $drivers = $this->loadDrivers();
        if ($drivers === []) {
            $this->status->set('There is no remote driver (config aibus.remote_drivers).', true);
        } elseif (count($drivers) === 1) {
            $this->openForm((string) $drivers[0]['name'], true);
        } else {
            $this->picking = 0;
        }
    }

    private function handlePicker(?string $char, ?KeyCode $code): void
    {
        $count = count($this->drivers);
        match (true) {
            $code === KeyCode::Esc => $this->picking = null,
            $code === KeyCode::Down => $this->picking = min($count - 1, (int) $this->picking + 1),
            $code === KeyCode::Up => $this->picking = max(0, (int) $this->picking - 1),
            $code === KeyCode::Enter => $this->openForm((string) $this->drivers[(int) $this->picking]['name'], true),
            default => null,
        };
    }

    private function pickerWidget(): Widget
    {
        $lines = [];
        foreach ($this->drivers as $index => $driver) {
            $selected = $index === $this->picking;
            $lines[] = Line::fromSpans(
                Span::styled(($selected ? '› ' : '  ').$driver['name'], $selected ? Theme::highlight() : Theme::accent()),
                Span::styled('  '.$driver['description'], Theme::muted()),
            );
        }

        return ParagraphWidget::fromText(Text::fromLines(...$lines));
    }

    private function openForm(string $driver, bool $new): void
    {
        $this->picking = null;
        $fields = $this->fieldsOf($driver);
        $inputs = [];
        $original = [];
        foreach ($fields as $field) {
            $key = $field['key'];
            // A secret is never sent back: its field starts empty, and empty means "keep it".
            $original[$key] = $new || $field['secret'] ? '' : (string) ($this->remote['settings'][$key] ?? '');
            $inputs[$key] = new TextInput($original[$key], masked: (bool) $field['secret']);
        }
        // First a field to paste a connect line into (the relay shows one): it fills in the settings below.
        array_unshift($fields, ['key' => '', 'line' => true, 'label' => 'Connect line', 'description' => 'paste a connect line from the remote to fill in the settings below; it can hold the token, so it is typed hidden', 'required' => false, 'secret' => true]);
        $inputs[''] = new TextInput('', masked: true);
        $this->form = new RemoteForm($driver, $new, $fields, $inputs, $original);
    }

    private function handleForm(RemoteForm $form, object $event): void
    {
        $count = count($form->fields);
        $control = $event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) !== 0;
        $code = $event instanceof CodedKeyEvent ? $event->code : null;

        $onLine = ($form->fields[$form->focus]['line'] ?? false) === true;
        if ($onLine && ($code === KeyCode::Tab || $code === KeyCode::Down || $code === KeyCode::Enter || ($control && strtolower($event->char) === 's'))) {
            if (! $this->applyLine($form)) {
                return;
            }
            if ($code === KeyCode::Enter) {
                $form->focus++;

                return;
            }
        }

        if ($control && strtolower($event->char) === 's') {
            $this->save($form);

            return;
        }

        match ($code) {
            KeyCode::Esc => $this->form = null,
            KeyCode::Tab, KeyCode::Down => $form->focus = ($form->focus + 1) % max(1, $count),
            KeyCode::BackTab, KeyCode::Up => $form->focus = ($form->focus - 1 + $count) % max(1, $count),
            KeyCode::Enter => $form->focus >= $count - 1 ? $this->save($form) : $form->focus++,
            default => $count > 0 && $form->inputs[$form->fields[$form->focus]['key']]->handle($event),
        };
    }

    /**
     * Fills the settings in from the pasted connect line, if there is one.
     *
     * @return bool false when the line is not right (the status says why)
     */
    private function applyLine(RemoteForm $form): bool
    {
        $input = $form->inputs[''];
        if (trim($input->value()) === '') {
            return true;
        }
        try {
            /** @var list<array{key: string}> $settingFields */
            $settingFields = array_values(array_filter($form->fields, fn ($field) => ! ($field['line'] ?? false)));
            $settings = ConnectLine::parse($input->value())->settingsFor($form->driver, $settingFields);
        } catch (InvalidArgumentException $exception) {
            $this->status->set($exception->getMessage(), true);

            return false;
        }
        $labels = [];
        foreach ($form->fields as $field) {
            if (isset($settings[$field['key']])) {
                $form->inputs[$field['key']]->setValue($settings[$field['key']]);
                $labels[] = $field['label'] ?? $field['key'];
            }
        }
        $input->clear();
        $this->status->set('Filled in from the connect line: '.implode(', ', $labels).'. Check them, then Ctrl+S saves.');

        return true;
    }

    private function save(RemoteForm $form): void
    {
        $settings = [];
        foreach ($form->fields as $index => $field) {
            $key = $field['key'];
            if ($field['line'] ?? false) {
                continue;
            }
            $value = trim($form->inputs[$key]->value());
            $keep = $field['secret'] && ! $form->new;
            if ($value === '' && $field['required'] && ! $keep) {
                $form->focus = $index;
                $this->status->set(($field['label'] ?? $key).' is needed.', true);

                return;
            }
            if ($form->new ? $value !== '' : ($keep ? $value !== '' : $value !== $form->original[$key])) {
                $settings[$key] = $value;
            }
        }
        if ($settings === [] && ! $form->new) {
            $this->form = null;
            $this->status->set('Nothing was changed.');

            return;
        }

        try {
            $answer = $this->backend->call('bus.remote.set', array_filter(['bus' => $this->bus, 'remote' => $form->new ? $form->driver : null, 'settings' => $settings]));
        } catch (BusException|RuntimeException $exception) {
            $this->status->set($exception->getMessage(), true);

            return;
        }

        $this->form = null;
        $this->load();
        if ($answer !== []) {
            $this->remote = $answer;
            $this->remoteError = null;
        } else {
            $this->load(check: true);
        }
        $warnings = $this->remote['warnings'] ?? [];
        $this->status->set($form->new ? "'{$this->bus}' is on {$form->driver} now." : 'Saved the remote settings.', false);
        if ($warnings !== []) {
            $this->status->set('Saved, with warnings: '.implode(' ', $warnings), true);
        }
    }

    private function formWidget(RemoteForm $form): Widget
    {
        $header = [
            Line::fromSpans(Span::styled($form->new
                ? "Putting bus '{$this->bus}' on a remote. Its messages will be shared there, with everyone on that remote bus."
                : "Changing the remote of bus '{$this->bus}'. Only the settings you change are sent; the rest stays.", Theme::accent()->addModifier(Modifier::BOLD))),
            $this->row('Remote', $form->driver.' · '.($this->driver($form->driver)['description'] ?? '')),
        ];
        if (! $form->new && isset($this->info['where'])) {
            $header[] = $this->row('Now', (string) $this->info['where']);
        }

        $constraints = [Constraint::length(count($header) + 2)];
        $widgets = [Theme::pane($form->new ? "Bus {$this->bus} · put it on a remote" : "Bus {$this->bus} · change its remote", ParagraphWidget::fromText(Text::fromLines(...$header)))];

        foreach ($form->fields as $index => $field) {
            $key = $field['key'];
            $focused = $index === $form->focus;
            $placeholder = match (true) {
                $field['line'] ?? false => 'paste '.ConnectLine::PREFIX.'… here',
                $field['secret'] && ! $form->new => 'unchanged: '.($this->remote['settings'][$key] ?? '–').' · type a new one to replace it',
                default => '',
            };
            $kind = ($field['required'] ? 'required' : 'optional').($field['secret'] ? ', secret: typed hidden' : '');
            $constraints[] = Constraint::length(4);
            $widgets[] = self::field(($field['label'] ?? $key).' · '.$kind, ParagraphWidget::fromText(Text::fromLines(
                self::fieldLine($form->inputs[$key], $focused, $placeholder, (bool) $field['secret']),
                Line::fromSpans(Span::styled(ucfirst((string) $field['description']), Theme::muted())),
            )), $focused);
        }

        $constraints[] = Constraint::min(1);
        $widgets[] = ParagraphWidget::fromText(Text::fromLines(Line::fromSpans(Span::styled(
            ' Ctrl+S (or Enter on the last setting) saves: aibus first asks the remote whose credentials these are, and saves nothing when it refuses them.',
            Theme::muted(),
        ))));

        return GridWidget::default()->direction(Direction::Vertical)->constraints(...$constraints)->widgets(...$widgets);
    }

    /**
     * An input field: a pane whose border lights up while it has the focus.
     */
    private static function field(string $title, Widget $widget, bool $focused): BlockWidget
    {
        return Theme::pane($title, $widget)
            ->borderStyle($focused ? Theme::accent() : Style::default()->fg(AnsiColor::DarkGray))
            ->titleStyle($focused ? Theme::accent()->addModifier(Modifier::BOLD) : Style::default());
    }

    /**
     * A field as one line: the caret is a block on the character under it; without focus the plain text, or the
     * placeholder (muted) when the field is empty. A secret shows as dots.
     */
    private static function fieldLine(TextInput $input, bool $focused, string $placeholder, bool $masked): Line
    {
        $shown = $masked ? str_repeat('•', mb_strlen($input->value())) : $input->value();
        if (! $focused) {
            return $shown === '' ? Line::fromSpans(Span::styled($placeholder, Theme::muted())) : Line::fromString($shown);
        }

        $cursor = min($input->cursor(), mb_strlen($shown));
        $under = mb_substr($shown, $cursor, 1);
        $spans = [Span::fromString(mb_substr($shown, 0, $cursor)), Span::styled($under === '' ? ' ' : $under, Theme::accent()->addModifier(Modifier::REVERSED))];
        $after = mb_substr($shown, $cursor + 1);
        if ($after !== '') {
            $spans[] = Span::fromString($after);
        }
        if ($shown === '' && $placeholder !== '') {
            $spans[] = Span::styled(' '.$placeholder, Theme::muted());
        }

        return Line::fromSpans(...$spans);
    }
}
