<?php

namespace App\Contracts;

/**
 * Notes the dispatcher keeps on the daily vehicle schedule spreadsheet:
 * a comment and a highlight colour per vehicle per day (e.g. "swapped with Champ on 29/10").
 *
 * The trips themselves (vehicle, driver, times) live in BookingRequestStore.
 * The application currently binds a session-backed implementation.
 *
 * @phpstan-type ScheduleSheetRow array{comment: ?string, color: ?string, plate_color: ?string, time_pink: bool, busy: bool}
 */
interface ScheduleSheetStore
{
    /**
     * Colours a row can be highlighted with.
     */
    public const array COLORS = ['yellow', 'green', 'pink', 'blue'];

    /**
     * Backgrounds the licence plate cell cycles through (yellow → green → white); null is the vehicle type's colour.
     */
    public const array PLATE_COLORS = ['yellow', 'green', 'white'];

    /**
     * A vehicle's notes for a day when nothing is set.
     */
    public const array EMPTY_ROW = ['comment' => null, 'color' => null, 'plate_color' => null, 'time_pink' => false, 'busy' => false];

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
     * Set the licence plate cell's background for the day (one of PLATE_COLORS, or null for the default).
     */
    public function setPlateColor(string $date, string $vehicleId, ?string $color): void;

    /**
     * Highlight (pink) or clear the time cell of a vehicle for the day.
     */
    public function setTimeHighlight(string $date, string $vehicleId, bool $isHighlighted): void;

    /**
     * Mark a vehicle busy (not free for more jobs) or free for the day, whatever its trips.
     */
    public function setBusy(string $date, string $vehicleId, bool $isBusy): void;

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
