<?php

namespace App\Enums;

enum VehicleStatus: string
{
    case Available = 'available';
    case Maintenance = 'maintenance';
    case Retired = 'retired';

    /**
     * Get the human readable label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Available => __('Available'),
            self::Maintenance => __('In maintenance'),
            self::Retired => __('Retired'),
        };
    }

    /**
     * Get the Flux badge color used to display the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Available => 'green',
            self::Maintenance => 'amber',
            self::Retired => 'zinc',
        };
    }

    /**
     * Determine whether a vehicle with this status can be assigned to a trip.
     */
    public function isAssignable(): bool
    {
        return $this === self::Available;
    }
}
