<?php

namespace App\Enums;

enum DriverStatus: string
{
    case Available = 'available';
    case OnLeave = 'on_leave';
    case Inactive = 'inactive';

    /**
     * Get the human readable label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Available => __('Available'),
            self::OnLeave => __('On leave'),
            self::Inactive => __('Inactive'),
        };
    }

    /**
     * Get the Flux badge color used to display the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Available => 'green',
            self::OnLeave => 'amber',
            self::Inactive => 'zinc',
        };
    }

    /**
     * Determine whether a driver with this status can be assigned to a trip.
     */
    public function isAssignable(): bool
    {
        return $this === self::Available;
    }
}
