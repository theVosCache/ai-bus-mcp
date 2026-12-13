<?php

declare(strict_types=1);

namespace App\Bus;

use App\Standard\V1\BusKind;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The configured buses (the `buses` table). `local` exists from the start and is the default until another is set.
 */
final class BusRegistry
{
    private const NAME = '/^[a-z0-9][a-z0-9-]{0,39}$/';

    /**
     * @return list<array{name: string, default: bool, remote: ?string, kind: string}>
     */
    public function all(): array
    {
        return $this->db()->table('buses')->orderBy('name')->get()
            ->map(fn ($row) => [
                'name' => $row->name,
                'default' => (bool) $row->is_default,
                'remote' => $row->remote,
                'kind' => $row->remote === null ? 'local' : 'remote',
            ])->values()->all();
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

    public function add(string $name): void
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw BusException::invalid("'{$name}' is not a bus name: lowercase letters, digits and -, at most 40 characters.");
        }
        if ($this->exists($name)) {
            throw BusException::refused("There is already a bus '{$name}'.");
        }

        $this->db()->table('buses')->insert(['name' => $name, 'is_default' => false, 'remote' => null, 'settings' => null, 'created_at' => now()]);
    }

    public function remove(string $name): void
    {
        $this->resolve($name);
        if ($this->db()->table('buses')->where('name', $name)->value('is_default')) {
            throw BusException::refused("'{$name}' is the default bus. Make another bus the default first.");
        }

        $this->db()->transaction(function () use ($name) {
            foreach (['events', 'items', 'agent_bus'] as $table) {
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

    private function db(): ConnectionInterface
    {
        return DB::connection('aibus');
    }
}
