<?php

namespace App\Contracts;

use App\Enums\VehicleStatus;
use App\Enums\VehicleType;

/**
 * Storage for the organisation's vehicles (fleet master data).
 *
 * @phpstan-type Vehicle array{
 *     id: string,
 *     plate: string,
 *     model: string,
 *     type: VehicleType,
 *     seats: int,
 *     status: VehicleStatus,
 *     notes: ?string,
 *     label: string,
 * }
 * @phpstan-type VehicleAttributes array{
 *     plate: string,
 *     model: string,
 *     type: string,
 *     seats: int,
 *     status: string,
 *     notes: ?string,
 * }
 */
interface VehicleStore
{
    /**
     * Get every vehicle, ordered by model.
     *
     * @return list<Vehicle>
     */
    public function all(): array;

    /**
     * Find a vehicle by its identifier.
     *
     * @return Vehicle|null
     */
    public function find(string $id): ?array;

    /**
     * Find a vehicle by the label stored on booking requests ("Model · Plate").
     *
     * @return Vehicle|null
     */
    public function findByLabel(string $label): ?array;

    /**
     * @param  VehicleAttributes  $attributes
     * @return Vehicle
     */
    public function create(array $attributes): array;

    /**
     * @param  VehicleAttributes  $attributes
     * @return Vehicle
     */
    public function update(string $id, array $attributes): array;

    public function delete(string $id): void;
}
