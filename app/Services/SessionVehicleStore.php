<?php

namespace App\Services;

use App\Contracts\VehicleStore;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;

/**
 * Mock vehicle storage kept in the session, seeded from config('booking.vehicles').
 *
 * @phpstan-import-type Vehicle from VehicleStore
 * @phpstan-import-type VehicleAttributes from VehicleStore
 *
 * @phpstan-type StoredVehicle array{id: string, plate: string, model: string, type: string, seats: int, status: string, notes: ?string}
 *
 * @extends SessionRecordCollection<StoredVehicle>
 */
class SessionVehicleStore extends SessionRecordCollection implements VehicleStore
{
    /**
     * {@inheritDoc}
     */
    public function all(): array
    {
        $vehicles = array_map(fn (array $record): array => $this->hydrate($record), array_values($this->records()));

        usort($vehicles, fn (array $first, array $second): int => strcmp($first['model'], $second['model']));

        return $vehicles;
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
    public function findByLabel(string $label): ?array
    {
        foreach ($this->all() as $vehicle) {
            if ($vehicle['label'] === $label) {
                return $vehicle;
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
        return 'mock.vehicles';
    }

    protected function identifierPrefix(): string
    {
        return 'VH';
    }

    /**
     * @return array<string, StoredVehicle>
     */
    protected function seedRecords(): array
    {
        $records = [];

        foreach (config()->array('booking.vehicles') as $seed) {
            $records[(string) $seed['id']] = [
                'id' => (string) $seed['id'],
                'plate' => (string) $seed['plate'],
                'model' => (string) $seed['model'],
                'type' => (string) $seed['type'],
                'seats' => (int) $seed['seats'],
                'status' => (string) $seed['status'],
                'notes' => isset($seed['notes']) ? (string) $seed['notes'] : null,
            ];
        }

        return $records;
    }

    /**
     * @param  VehicleAttributes  $attributes
     * @return array{plate: string, model: string, type: string, seats: int, status: string, notes: ?string}
     */
    protected function onlyEditable(array $attributes): array
    {
        return [
            'plate' => $attributes['plate'],
            'model' => $attributes['model'],
            'type' => $attributes['type'],
            'seats' => (int) $attributes['seats'],
            'status' => $attributes['status'],
            'notes' => $attributes['notes'] ?: null,
        ];
    }

    /**
     * @param  StoredVehicle  $record
     * @return Vehicle
     */
    protected function hydrate(array $record): array
    {
        return [
            'id' => $record['id'],
            'plate' => $record['plate'],
            'model' => $record['model'],
            'type' => VehicleType::from($record['type']),
            'seats' => $record['seats'],
            'status' => VehicleStatus::from($record['status']),
            'notes' => $record['notes'],
            'label' => $record['model'].' · '.$record['plate'],
        ];
    }
}
