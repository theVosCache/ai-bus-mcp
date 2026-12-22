<?php

declare(strict_types=1);

namespace App\Aibus\Bus;

use App\Aibus\Remote\BusRemote;
use App\Aibus\RemoteDrivers\RemoteDrivers;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use stdClass;
use TheVosCache\McpSuite\Abms\BusKind;
use TheVosCache\McpSuite\Abms\Version;

/**
 * The configured buses (the `buses` table). `local` exists from the start and is the default until another is set.
 */
final readonly class BusRegistry
{
    private const string NAME = '/^[a-z0-9][a-z0-9-]{0,39}$/';

    public function __construct(private RemoteDrivers $drivers) {}

    /**
     * The buses; a remote bus with its driver and where it lives (never a secret).
     *
     * @return list<array{name: string, default: bool, remote: ?string, kind: string, where: ?string, standard: int}>
     */
    public function all(): array
    {
        return array_values($this->db()->table('buses')->orderBy('name')->get()
            ->map(fn (stdClass $row) => [
                'name' => (string) $row->name,
                'default' => (bool) $row->is_default,
                'remote' => $row->remote === null ? null : (string) $row->remote,
                'kind' => $row->remote === null ? 'local' : 'remote',
                'where' => $row->remote === null ? null : $this->where($row),
                'standard' => (int) $row->standard,
            ])->all());
    }

    /**
     * The remote of a bus, with its settings (secrets included), or null for a local bus.
     */
    public function remoteOf(string $name): ?BusRemote
    {
        $row = $this->db()->table('buses')->where('name', $name)->first();
        if ($row === null || $row->remote === null) {
            return null;
        }
        $settings = json_decode((string) $row->remote_settings, true);

        return new BusRemote($row->name, (string) $row->remote, is_array($settings) ? array_map(strval(...), $settings) : [], (string) $row->remote_handle);
    }

    /**
     * @return list<string>
     */
    public function remoteBuses(): array
    {
        return array_values($this->db()->table('buses')->whereNotNull('remote')->orderBy('name')->pluck('name')->map(fn ($name) => (string) $name)->all());
    }

    /**
     * Puts a bus on a remote, or (null) makes it local again. Messages waiting to be sent stay on this laptop only. A bus
     * new on a remote starts on version 1 of the message standard, until its remote says otherwise.
     */
    public function setRemote(string $name, ?BusRemote $remote): void
    {
        $this->resolve($name);
        $this->db()->transaction(function () use ($name, $remote) {
            if ($remote instanceof BusRemote && $this->kind($name) === BusKind::Local) {
                $this->setStandard($name, Version::V1);
            }
            $this->db()->table('buses')->where('name', $name)->update([
                'remote' => $remote?->driver,
                'remote_settings' => $remote !== null ? json_encode($remote->settings) : null,
                'remote_handle' => $remote?->handle,
            ]);
            if ($remote === null) {
                $this->db()->table('events')->where('bus', $name)->where('remote_state', 'pending')->update(['remote_state' => null, 'client_ref' => null]);
                $this->db()->table('remote_cursors')->where('bus', $name)->delete();
            }
        });
    }

    public function hasMessages(string $name): bool
    {
        return $this->db()->table('events')->where('bus', $name)->exists();
    }

    private function where(stdClass $row): string
    {
        try {
            $settings = json_decode((string) $row->remote_settings, true);

            return $row->remote.': '.$this->drivers->get((string) $row->remote)->where(is_array($settings) ? array_map(strval(...), $settings) : [], (string) $row->name);
        } catch (BusException) {
            return (string) $row->remote.' (driver not installed)';
        }
    }

    public function exists(string $name): bool
    {
        return $this->db()->table('buses')->where('name', $name)->exists();
    }

    /**
     * The bus by name, or the default bus when the name is null.
     */
    public function resolve(?string $name): string
    {
        if ($name === null || $name === '') {
            return (string) $this->db()->table('buses')->where('is_default', true)->value('name');
        }

        if (! $this->exists($name)) {
            throw BusException::notFound("There is no bus '{$name}'. Buses: ".implode(', ', array_column($this->all(), 'name')).'.');
        }

        return $name;
    }

    public function kind(string $name): BusKind
    {
        return $this->db()->table('buses')->where('name', $name)->value('remote') === null ? BusKind::Local : BusKind::Remote;
    }

    /**
     * The version of the message standard the bus is on: what aibus writes there, and whose rules hold.
     */
    public function standard(string $name): Version
    {
        return Version::tryFrom((int) $this->db()->table('buses')->where('name', $name)->value('standard')) ?? Version::V1;
    }

    public function setStandard(string $name, Version $standard): void
    {
        $this->db()->table('buses')->where('name', $name)->update(['standard' => $standard->value]);
    }

    /**
     * @param  ?BusRemote  $remote  the bus's remote (checked by the caller); a local bus without one
     */
    public function add(string $name, ?BusRemote $remote = null): void
    {
        $this->checkNew($name);

        $this->db()->table('buses')->insert([
            'name' => $name,
            'is_default' => false,
            'remote' => $remote?->driver,
            'settings' => null,
            'remote_settings' => $remote !== null ? json_encode($remote->settings) : null,
            'remote_handle' => $remote?->handle,
            'standard' => ($remote instanceof BusRemote ? Version::V1 : Version::V2)->value,
            'created_at' => now(),
        ]);
    }

    /**
     * Throws when a new bus cannot have this name.
     */
    public function checkNew(string $name): void
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw BusException::invalid("'{$name}' is not a bus name: lowercase letters, digits and -, at most 40 characters.");
        }
        if ($this->exists($name)) {
            throw BusException::refused("There is already a bus '{$name}'.");
        }
    }

    public function remove(string $name): void
    {
        $this->resolve($name);
        if ($this->db()->table('buses')->where('name', $name)->value('is_default')) {
            throw BusException::refused("'{$name}' is the default bus. Make another bus the default first.");
        }

        $this->db()->transaction(function () use ($name) {
            foreach (['events', 'items', 'agent_bus', 'remote_cursors'] as $table) {
                $this->db()->table($table)->where('bus', $name)->delete();
            }
            $this->db()->table('buses')->where('name', $name)->delete();
        });
    }

    public function setDefault(string $name): void
    {
        $this->resolve($name);
        $this->db()->transaction(function () use ($name) {
            $this->db()->table('buses')->update(['is_default' => false]);
            $this->db()->table('buses')->where('name', $name)->update(['is_default' => true]);
        });
    }

    private function db(): Connection
    {
        return DB::connection('aibus');
    }
}
