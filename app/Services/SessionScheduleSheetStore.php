<?php

namespace App\Services;

use App\Contracts\ScheduleSheetStore;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * Mock schedule spreadsheet notes kept in the session, one entry per day and vehicle.
 *
 * @phpstan-import-type ScheduleSheetRow from ScheduleSheetStore
 */
class SessionScheduleSheetStore implements ScheduleSheetStore
{
    public const string SESSION_KEY = 'mock.schedule_sheet';

    public function __construct(protected Session $session) {}

    /**
     * {@inheritDoc}
     */
    public function forDate(string $date): array
    {
        /** @var array<string, ScheduleSheetRow> $rows */
        $rows = (array) $this->session->get($this->keyFor($date), []);

        return $rows;
    }

    /**
     * {@inheritDoc}
     */
    public function setComment(string $date, string $vehicleId, ?string $comment): void
    {
        $this->change($date, $vehicleId, 'comment', filled($comment) ? $comment : null);
    }

    /**
     * {@inheritDoc}
     */
    public function setColor(string $date, string $vehicleId, ?string $color): void
    {
        $this->change($date, $vehicleId, 'color', in_array($color, self::COLORS, true) ? $color : null);
    }

    /**
     * {@inheritDoc}
     */
    public function extraRows(string $date): array
    {
        /** @var list<array{id: string, vehicle: ?string}> $rows */
        $rows = array_values((array) $this->session->get($this->extraKeyFor($date), []));

        return $rows;
    }

    /**
     * {@inheritDoc}
     */
    public function addExtraRow(string $date): string
    {
        $id = 'row-'.Str::lower(Str::random(8));

        $this->session->put($this->extraKeyFor($date), [...$this->extraRows($date), ['id' => $id, 'vehicle' => null]]);

        return $id;
    }

    /**
     * {@inheritDoc}
     */
    public function setExtraRowVehicle(string $date, string $rowId, ?string $vehicleLabel): void
    {
        $this->session->put($this->extraKeyFor($date), array_map(
            fn (array $row): array => $row['id'] === $rowId ? [...$row, 'vehicle' => filled($vehicleLabel) ? $vehicleLabel : null] : $row,
            $this->extraRows($date),
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function removeExtraRow(string $date, string $rowId): void
    {
        $this->session->put($this->extraKeyFor($date), array_values(array_filter(
            $this->extraRows($date),
            fn (array $row): bool => $row['id'] !== $rowId,
        )));
    }

    protected function extraKeyFor(string $date): string
    {
        return self::SESSION_KEY.'_extra.'.$date;
    }

    /**
     * Change one field of a vehicle's row, dropping the row once it holds nothing.
     *
     * @param  'comment'|'color'  $field
     */
    protected function change(string $date, string $vehicleId, string $field, ?string $value): void
    {
        $rows = $this->forDate($date);
        $row = [...($rows[$vehicleId] ?? ['comment' => null, 'color' => null]), $field => $value];

        if ($row['comment'] === null && $row['color'] === null) {
            unset($rows[$vehicleId]);
        } else {
            $rows[$vehicleId] = $row;
        }

        $this->session->put($this->keyFor($date), $rows);
    }

    protected function keyFor(string $date): string
    {
        return self::SESSION_KEY.'.'.$date;
    }
}
