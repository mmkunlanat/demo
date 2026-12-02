<?php

namespace App\Enums;

/**
 * How far the driver has got with an approved trip, in the order the steps happen.
 */
enum TripProgress: string
{
    case Assigned = 'assigned';
    case Accepted = 'accepted';
    case EnRoute = 'en_route';
    case AtPickup = 'at_pickup';
    case Delivered = 'delivered';

    /**
     * Get the human readable label for the step.
     */
    public function label(): string
    {
        return match ($this) {
            self::Assigned => __('Waiting for driver'),
            self::Accepted => __('Accepted by driver'),
            self::EnRoute => __('On the way to pickup'),
            self::AtPickup => __('At pickup point'),
            self::Delivered => __('Passengers delivered'),
        };
    }

    /**
     * Get the label of the button the driver presses to reach this step.
     */
    public function actionLabel(): string
    {
        return match ($this) {
            self::Assigned => __('Assign'),
            self::Accepted => __('Accept job'),
            self::EnRoute => __('Start trip'),
            self::AtPickup => __('Arrived at pickup'),
            self::Delivered => __('Passengers delivered'),
        };
    }

    /**
     * Get the Flux badge color used to display the step.
     */
    public function color(): string
    {
        return match ($this) {
            self::Assigned => 'amber',
            self::Accepted => 'sky',
            self::EnRoute, self::AtPickup => 'violet',
            self::Delivered => 'green',
        };
    }

    /**
     * Get the Flux icon used to display the step.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Assigned => 'inbox-arrow-down',
            self::Accepted => 'hand-thumb-up',
            self::EnRoute => 'truck',
            self::AtPickup => 'map-pin',
            self::Delivered => 'check-circle',
        };
    }

    /**
     * The step that follows this one, or null once passengers are delivered.
     */
    public function next(): ?self
    {
        return match ($this) {
            self::Assigned => self::Accepted,
            self::Accepted => self::EnRoute,
            self::EnRoute => self::AtPickup,
            self::AtPickup => self::Delivered,
            self::Delivered => null,
        };
    }

    /**
     * Determine whether the driver is actively working on the trip.
     */
    public function isInProgress(): bool
    {
        return in_array($this, [self::Accepted, self::EnRoute, self::AtPickup], true);
    }
}
