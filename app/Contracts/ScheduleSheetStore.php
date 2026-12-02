<?php

namespace App\Contracts;

/**
 * Notes the dispatcher keeps on the daily vehicle schedule spreadsheet:
 * a comment and a highlight colour per vehicle per day (e.g. "swapped with Champ on 29/10").
 *
 * The trips themselves (vehicle, driver, times) live in BookingRequestStore.
 * The application currently binds a session-backed implementation.
 *
 * @phpstan-type ScheduleSheetRow array{comment: ?string, color: ?string}
 */
interface ScheduleSheetStore
{
    /**
     * Colours a row can be highlighted with.
     */
    public const array COLORS = ['yellow', 'green', 'pink', 'blue'];

    /**
     * The notes for one day, keyed by vehicle id. Vehicles without notes are left out.
     *
     * @return array<string, ScheduleSheetRow>
     */
    public function forDate(string $date): array;

    /**
     * Set or clear (null) a vehicle's comment for the day.
     */
    public function setComment(string $date, string $vehicleId, ?string $comment): void;

    /**
     * Set or clear (null) a vehicle's highlight colour for the day.
     */
    public function setColor(string $date, string $vehicleId, ?string $color): void;

    /**
     * Blank rows the dispatcher added at the end of the day's sheet, in order. Each can be given
     * a vehicle (its label) before a booker job is pulled onto it.
     *
     * @return list<array{id: string, vehicle: ?string}>
     */
    public function extraRows(string $date): array;

    /**
     * Add a blank row at the end of the day's sheet and return its id.
     */
    public function addExtraRow(string $date): string;

    /**
     * Choose (or clear) the vehicle of a blank row.
     */
    public function setExtraRowVehicle(string $date, string $rowId, ?string $vehicleLabel): void;

    /**
     * Remove a blank row.
     */
    public function removeExtraRow(string $date, string $rowId): void;
}
