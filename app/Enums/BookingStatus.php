<?php

namespace App\Enums;

enum BookingStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Completed = 'completed';

    /**
     * Get the human readable label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending approval'),
            self::Approved => __('Approved'),
            self::Rejected => __('Rejected'),
            self::Cancelled => __('Cancelled'),
            self::Completed => __('Completed'),
        };
    }

    /**
     * Get the Flux badge color used to display the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'amber',
            self::Approved => 'green',
            self::Rejected => 'red',
            self::Cancelled => 'zinc',
            self::Completed => 'blue',
        };
    }

    /**
     * Get the Flux icon used to display the status.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Pending => 'clock',
            self::Approved => 'check-circle',
            self::Rejected => 'x-circle',
            self::Cancelled => 'no-symbol',
            self::Completed => 'flag',
        };
    }

    /**
     * Determine whether the booker may still edit a request with this status.
     */
    public function isEditable(): bool
    {
        return $this === self::Pending;
    }

    /**
     * Determine whether the booker may still cancel a request with this status:
     * only while it waits for the department head's decision.
     */
    public function isCancellableByBooker(): bool
    {
        return $this === self::Pending;
    }
}
