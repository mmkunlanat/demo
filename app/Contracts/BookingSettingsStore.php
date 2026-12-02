<?php

namespace App\Contracts;

/**
 * Organisation-wide settings and booking rules.
 *
 * @phpstan-type BookingSettings array{
 *     organisation_name: string,
 *     default_origin: string,
 *     max_passengers: int,
 *     service_starts_at: string,
 *     service_ends_at: string,
 *     allow_same_day_booking: bool,
 *     due_soon_days: int,
 * }
 */
interface BookingSettingsStore
{
    /**
     * Get the current settings.
     *
     * @return BookingSettings
     */
    public function get(): array;

    /**
     * Replace the settings.
     *
     * @param  BookingSettings  $settings
     * @return BookingSettings
     */
    public function update(array $settings): array;

    /**
     * Restore the default settings.
     *
     * @return BookingSettings
     */
    public function reset(): array;
}
