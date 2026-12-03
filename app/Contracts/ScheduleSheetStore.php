<?php

namespace App\Contracts;

/**
 * Notes the dispatcher keeps on the daily vehicle schedule spreadsheet:
 * a comment and a highlight colour per vehicle per day (e.g. "swapped with Champ on 29/10").
 *
 * The trips themselves (vehicle, driver, times) live in BookingRequestStore.
 * The application currently binds a session-backed implementation.
 *
 * @phpstan-type ScheduleSheetRow array{comment: ?string, color: ?string, plate_color: ?string, time_pink: bool, vehicle_status: ?string, hidden: bool}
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
    public const array EMPTY_ROW = ['comment' => null, 'color' => null, 'plate_color' => null, 'time_pink' => false, 'vehicle_status' => null, 'hidden' => false];

    /**
     * What the dispatcher can mark a vehicle as for a day, over what its trips say.
     */
    public const array VEHICLE_STATUSES = ['available', 'busy'];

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
     * Mark a vehicle "available" or "busy" for the day whatever its trips, or clear the mark (null).
     */
    public function setVehicleStatus(string $date, string $vehicleId, ?string $status): void;

    /**
     * Hide (or show again) a vehicle's empty row on the day's sheet.
     */
    public function setHidden(string $date, string $vehicleId, bool $isHidden): void;

    /**
     * Rows the dispatcher added at the end of the day's sheet, in order. Each can be given a vehicle
     * (its label); the booker jobs then pulled onto it (trip ids) stay in that row.
     *
     * @return list<array{id: string, vehicle: ?string, trips: list<string>}>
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
     * Keep a trip in an added row (it is shown there instead of in its vehicle's own row).
     */
    public function attachTripToExtraRow(string $date, string $rowId, string $tripId): void;

    /**
     * Remove a blank row.
     */
    public function removeExtraRow(string $date, string $rowId): void;

    /**
     * The order of the vehicles' rows on the day's sheet (vehicle ids); empty until it is changed,
     * when the sheet keeps the fleet order. Vehicles not listed follow in fleet order.
     *
     * @return list<string>
     */
    public function rowOrder(string $date): array;

    /**
     * Keep the order of the vehicles' rows for the day.
     *
     * @param  list<string>  $vehicleIds
     */
    public function setRowOrder(string $date, array $vehicleIds): void;

    /**
     * The trips put on a vehicle that day, in the order they were put on (trip ids), so job lines keep their place.
     *
     * @return list<string>
     */
    public function tripOrder(string $date): array;

    /**
     * Record that a trip was (again) put on a vehicle that day: it goes last.
     */
    public function rememberTripPlaced(string $date, string $tripId): void;

    /**
     * Cells of the sheet the dispatcher can type over with their own text.
     */
    public const array CELL_FIELDS = ['plate', 'code', 'driver', 'time', 'department', 'booker'];

    /**
     * Text typed into the day's cells that is not a real vehicle, driver or request value
     * (e.g. an outside driver), keyed by row ("trip:BK-0001", "vehicle:VH-001", "extra:row-x") and field.
     *
     * @return array<string, array<string, string>>
     */
    public function cellTexts(string $date): array;

    /**
     * Keep (or clear with null / blank) the text typed into one cell of a row for the day.
     */
    public function setCellText(string $date, string $rowKey, string $field, ?string $text): void;
}
