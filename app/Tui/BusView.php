<?php

declare(strict_types=1);

namespace App\Tui;

use App\Bus\BusException;
use Carbon\Carbon;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Text\Text;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;

/**
 * One bus on its own screen (Enter on the Buses tab): what it is, who watches it, and its remote. The remote's
 * settings are edited in a form built from the driver's own list of settings, so any driver works here; secret
 * settings are typed hidden and only shown as `…last4`. Saving asks the remote first (the server checks the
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

    /** @var array{driver: string, new: bool, fields: list<array<string, mixed>>, values: array<string, string>, changed: array<string, bool>, selected: int, editing: ?string}|null */
    private ?array $form = null;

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
    public function handle(?string $char, ?KeyCode $code): bool
    {
        if ($this->form !== null) {
            $this->handleForm($char, $code);

            return false;
        }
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

    public function hint(): string
    {
        if ($this->form !== null) {
            return $this->form['editing'] !== null
                ? 'Type the value   Enter: done   Esc: undo'
                : '↑↓: setting   Enter: change   Backspace: clear an optional one   s: save (checked with the remote)   Esc: cancel';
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
        if ($this->form !== null) {
            return Theme::pane($this->form['new'] ? "Bus {$this->bus} · put it on a remote" : "Bus {$this->bus} · change its remote", $this->formWidget());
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
            $lines[] = $this->row('Known as', "{$this->remote['name']} ({$this->remote['handle']}): writers on this bus are <ai>@{$this->remote['handle']}");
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
        $when = $sync['synced_at'] !== null ? Carbon::parse($sync['synced_at'])->setTimezone(date_default_timezone_get())->format('H:i:s') : 'not yet';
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
                $this->drivers = $this->backend->call('remote.drivers')['drivers'] ?? [];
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
        $values = [];
        foreach ($fields as $field) {
            $values[$field['key']] = $new ? '' : (string) ($this->remote['settings'][$field['key']] ?? '');
        }
        $this->form = ['driver' => $driver, 'new' => $new, 'fields' => $fields, 'values' => $values, 'changed' => [], 'selected' => 0, 'editing' => null];
    }

    private function handleForm(?string $char, ?KeyCode $code): void
    {
        $form = &$this->form;
        $field = $form['fields'][$form['selected']] ?? null;

        if ($form['editing'] !== null) {
            if ($code === KeyCode::Esc) {
                $form['editing'] = null;
            } elseif ($code === KeyCode::Backspace) {
                $form['editing'] = mb_substr($form['editing'], 0, -1);
            } elseif ($code === KeyCode::Enter && $field !== null) {
                $form['values'][$field['key']] = trim($form['editing']);
                $form['changed'][$field['key']] = true;
                $form['editing'] = null;
            } elseif ($char !== null) {
                $form['editing'] .= $char;
            }

            return;
        }

        match (true) {
            $code === KeyCode::Esc => $this->form = null,
            $code === KeyCode::Down => $form['selected'] = min(count($form['fields']) - 1, $form['selected'] + 1),
            $code === KeyCode::Up => $form['selected'] = max(0, $form['selected'] - 1),
            $code === KeyCode::Enter && $field !== null => $form['editing'] = $field['secret'] ? '' : $form['values'][$field['key']],
            $code === KeyCode::Backspace && $field !== null && ! $field['required'] => $this->clearField($field['key']),
            $char === 's' => $this->save(),
            default => null,
        };
    }

    private function clearField(string $key): void
    {
        $this->form['values'][$key] = '';
        $this->form['changed'][$key] = true;
    }

    private function save(): void
    {
        $form = $this->form;
        $settings = [];
        foreach ($form['fields'] as $field) {
            $key = $field['key'];
            if ($form['new'] ? $form['values'][$key] !== '' : ($form['changed'][$key] ?? false)) {
                $settings[$key] = $form['values'][$key];
            }
        }
        if ($settings === [] && ! $form['new']) {
            $this->form = null;
            $this->status->set('Nothing was changed.');

            return;
        }

        try {
            $answer = $this->backend->call('bus.remote.set', array_filter(['bus' => $this->bus, 'remote' => $form['new'] ? $form['driver'] : null, 'settings' => $settings]));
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
        $this->status->set($form['new'] ? "'{$this->bus}' is on {$form['driver']} now." : 'Saved the remote settings.', false);
        if ($warnings !== []) {
            $this->status->set('Saved, with warnings: '.implode(' ', $warnings), true);
        }
    }

    private function formWidget(): Widget
    {
        $form = $this->form;
        $lines = [
            Line::fromSpans(Span::styled($form['new']
                ? "Putting bus '{$this->bus}' on a remote. Its messages will be shared there, with everyone on that remote bus."
                : "Changing the remote of bus '{$this->bus}'. Only the settings you change are sent; the rest stays.", Theme::accent()->addModifier(Modifier::BOLD))),
            $this->row('Remote', $form['driver'].' · '.($this->driver($form['driver'])['description'] ?? '')),
        ];
        if (! $form['new'] && isset($this->info['where'])) {
            $lines[] = $this->row('Now', (string) $this->info['where']);
        }
        $lines[] = Line::fromString(' ');
        foreach ($form['fields'] as $index => $field) {
            $key = $field['key'];
            $selected = $index === $form['selected'];
            if ($selected && $form['editing'] !== null) {
                $value = ($field['secret'] ? str_repeat('•', mb_strlen($form['editing'])) : $form['editing']).'▏';
                $style = Theme::highlight();
            } else {
                $current = $form['values'][$key];
                $value = match (true) {
                    $current === '' => $field['required'] ? '(needed)' : '–',
                    $field['secret'] && ($form['changed'][$key] ?? false) => str_repeat('•', min(12, mb_strlen($current))).' (new)',
                    default => $current.(($form['changed'][$key] ?? false) ? ' (changed)' : ''),
                };
                $style = $current === '' ? Theme::muted() : null;
            }
            $lines[] = Line::fromSpans(
                Span::styled(($selected ? '› ' : '  ').str_pad((string) ($field['label'] ?? $key), 18), $selected ? Theme::highlight() : Theme::accent()),
                $style !== null ? Span::styled(' '.$value, $style) : Span::fromString(' '.$value),
            );
            $lines[] = Line::fromSpans(Span::styled('    '.ucfirst((string) $field['description']).($field['required'] ? '' : ' (optional)').($field['secret'] ? ' · secret, typed hidden' : ''), Theme::muted()));
        }
        $lines[] = Line::fromString(' ');
        $lines[] = Line::fromSpans(Span::styled('Press s to save: aibus first asks the remote whose credentials these are, and saves nothing when it refuses them.', Theme::muted()));

        return ParagraphWidget::fromText(Text::fromLines(...$lines));
    }
}
