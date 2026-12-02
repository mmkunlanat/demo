<?php

namespace App\Services;

use App\Contracts\ScheduleSheetStore;
use Illuminate\Contracts\Session\Session;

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
