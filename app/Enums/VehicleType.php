<?php

namespace App\Enums;

enum VehicleType: string
{
    case Sedan = 'sedan';
    case Suv = 'suv';
    case Van = 'van';
    case Pickup = 'pickup';

    /**
     * Get the human readable label for the vehicle type.
     */
    public function label(): string
    {
        return match ($this) {
            self::Sedan => __('Sedan'),
            self::Suv => __('SUV'),
            self::Van => __('Van'),
            self::Pickup => __('Pickup truck'),
        };
    }
}
