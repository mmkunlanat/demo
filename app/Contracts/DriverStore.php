<?php

namespace App\Contracts;

use App\Enums\DriverStatus;

/**
 * Storage for the organisation's drivers (master data).
 *
 * @phpstan-type Driver array{
 *     id: string,
 *     name: string,
 *     phone: string,
 *     license_number: string,
 *     status: DriverStatus,
 *     notes: ?string,
 * }
 * @phpstan-type DriverAttributes array{
 *     name: string,
 *     phone: string,
 *     license_number: string,
 *     status: string,
 *     notes: ?string,
 * }
 */
interface DriverStore
{
    /**
     * Get every driver, ordered by name.
     *
     * @return list<Driver>
     */
    public function all(): array;

    /**
     * @return Driver|null
     */
    public function find(string $id): ?array;

    /**
     * Find a driver by the name stored on booking requests.
     *
     * @return Driver|null
     */
    public function findByName(string $name): ?array;

    /**
     * @param  DriverAttributes  $attributes
     * @return Driver
     */
    public function create(array $attributes): array;

    /**
     * @param  DriverAttributes  $attributes
     * @return Driver
     */
    public function update(string $id, array $attributes): array;

    public function delete(string $id): void;
}
