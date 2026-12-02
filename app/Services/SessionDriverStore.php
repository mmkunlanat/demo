<?php

namespace App\Services;

use App\Contracts\DriverStore;
use App\Enums\DriverStatus;

/**
 * Mock driver storage kept in the session, seeded from config('booking.drivers').
 *
 * @phpstan-import-type Driver from DriverStore
 * @phpstan-import-type DriverAttributes from DriverStore
 *
 * @phpstan-type StoredDriver array{id: string, name: string, phone: string, license_number: string, status: string, notes: ?string}
 *
 * @extends SessionRecordCollection<StoredDriver>
 */
class SessionDriverStore extends SessionRecordCollection implements DriverStore
{
    /**
     * {@inheritDoc}
     */
    public function all(): array
    {
        $drivers = array_map(fn (array $record): array => $this->hydrate($record), array_values($this->records()));

        usort($drivers, fn (array $first, array $second): int => strcmp($first['name'], $second['name']));

        return $drivers;
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?array
    {
        $record = $this->records()[$id] ?? null;

        return $record === null ? null : $this->hydrate($record);
    }

    /**
     * {@inheritDoc}
     */
    public function findByName(string $name): ?array
    {
        foreach ($this->all() as $driver) {
            if ($driver['name'] === $name) {
                return $driver;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function create(array $attributes): array
    {
        $id = $this->nextIdentifier();
        $record = ['id' => $id, ...$this->onlyEditable($attributes)];

        $this->save($id, $record);

        return $this->hydrate($record);
    }

    /**
     * {@inheritDoc}
     */
    public function update(string $id, array $attributes): array
    {
        $record = [...$this->storedOrFail($id), ...$this->onlyEditable($attributes)];

        $this->save($id, $record);

        return $this->hydrate($record);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $id): void
    {
        $this->storedOrFail($id);
        $this->remove($id);
    }

    protected function sessionKey(): string
    {
        return 'mock.drivers';
    }

    protected function identifierPrefix(): string
    {
        return 'DR';
    }

    /**
     * @return array<string, StoredDriver>
     */
    protected function seedRecords(): array
    {
        $records = [];

        foreach (config()->array('booking.drivers') as $seed) {
            $records[(string) $seed['id']] = [
                'id' => (string) $seed['id'],
                'name' => (string) $seed['name'],
                'phone' => (string) $seed['phone'],
                'license_number' => (string) $seed['license_number'],
                'status' => (string) $seed['status'],
                'notes' => isset($seed['notes']) ? (string) $seed['notes'] : null,
            ];
        }

        return $records;
    }

    /**
     * @param  DriverAttributes  $attributes
     * @return array{name: string, phone: string, license_number: string, status: string, notes: ?string}
     */
    protected function onlyEditable(array $attributes): array
    {
        return [
            'name' => $attributes['name'],
            'phone' => $attributes['phone'],
            'license_number' => $attributes['license_number'],
            'status' => $attributes['status'],
            'notes' => $attributes['notes'] ?: null,
        ];
    }

    /**
     * @param  StoredDriver  $record
     * @return Driver
     */
    protected function hydrate(array $record): array
    {
        return [
            'id' => $record['id'],
            'name' => $record['name'],
            'phone' => $record['phone'],
            'license_number' => $record['license_number'],
            'status' => DriverStatus::from($record['status']),
            'notes' => $record['notes'],
        ];
    }
}
