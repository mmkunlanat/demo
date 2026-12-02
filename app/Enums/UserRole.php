<?php

namespace App\Enums;

enum UserRole: string
{
    case Booker = 'booker';
    case Approver = 'approver';
    case Driver = 'driver';
    case Admin = 'admin';
    case AdminLead = 'admin_lead';

    /**
     * Get the human readable label for the role.
     */
    public function label(): string
    {
        return match ($this) {
            self::Booker => __('Booker'),
            self::Approver => __('Approver'),
            self::Driver => __('Driver'),
            self::Admin => __('Administrator'),
            self::AdminLead => __('Head of Admin'),
        };
    }

    /**
     * Get a short description of what the role may do.
     */
    public function description(): string
    {
        return match ($this) {
            self::Booker => __('Requests vehicles and tracks their own bookings.'),
            self::Approver => __('Approves or rejects requests and assigns vehicles.'),
            self::Driver => __('Is assigned to trips and drives the vehicle.'),
            self::Admin => __('Manages master data, settings and reports.'),
            self::AdminLead => __('Reviews vehicle schedules before they are sent to drivers.'),
        };
    }

    /**
     * Get the Flux badge color used to display the role.
     */
    public function color(): string
    {
        return match ($this) {
            self::Booker => 'sky',
            self::Approver => 'violet',
            self::Driver => 'amber',
            self::Admin => 'red',
            self::AdminLead => 'fuchsia',
        };
    }
}
