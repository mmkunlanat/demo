<?php

namespace App\Enums;

/**
 * Where a dispatched trip's schedule (vehicle, driver and times) is in the
 * Head of Admin review: admin -> Head of Admin -> driver.
 */
enum ScheduleReviewStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';

    /**
     * Get the human readable label for the review status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Not sent for review'),
            self::PendingReview => __('Waiting for Head of Admin'),
            self::ChangesRequested => __('Returned for changes'),
            self::Approved => __('Schedule approved'),
        };
    }

    /**
     * Get the label of the review log entry that moved the schedule into this status.
     */
    public function logLabel(): string
    {
        return match ($this) {
            self::Draft => __('Schedule changed after review'),
            self::PendingReview => __('Schedule sent for review'),
            self::ChangesRequested => __('Changes requested'),
            self::Approved => __('Schedule approved and sent to the driver'),
        };
    }

    /**
     * Get the Flux badge color used to display the review status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Draft => 'zinc',
            self::PendingReview => 'amber',
            self::ChangesRequested => 'red',
            self::Approved => 'green',
        };
    }

    /**
     * Get the Heroicon name used to display the review status.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Draft => 'pencil-square',
            self::PendingReview => 'clock',
            self::ChangesRequested => 'arrow-uturn-left',
            self::Approved => 'check-badge',
        };
    }

    /**
     * Determine whether the admin team can send the schedule to the Head of Admin.
     */
    public function isSubmittable(): bool
    {
        return $this === self::Draft || $this === self::ChangesRequested;
    }
}
