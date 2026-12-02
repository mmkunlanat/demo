<?php

namespace App\Enums;

use App\Contracts\BookingRequestStore;

/**
 * Where a request is in the booking flow, as the booker sees it.
 *
 * Department head approval → admin assigns a vehicle and driver → the Head of Admin
 * reviews the schedule → the vehicle is arranged and the driver takes the job.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 */
enum BookingStage: string
{
    case AwaitingDepartmentApproval = 'awaiting_department_approval';
    case AwaitingVehicleAssignment = 'awaiting_vehicle_assignment';
    case AwaitingScheduleReview = 'awaiting_schedule_review';
    case VehicleArranged = 'vehicle_arranged';
    case DriverAccepted = 'driver_accepted';
    case OnTrip = 'on_trip';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /**
     * Work out the stage from a request's status, schedule review and trip progress.
     *
     * @param  BookingRequest  $bookingRequest
     */
    public static function of(array $bookingRequest): self
    {
        return match ($bookingRequest['status']) {
            BookingStatus::Pending => self::AwaitingDepartmentApproval,
            BookingStatus::Rejected => self::Rejected,
            BookingStatus::Cancelled => self::Cancelled,
            BookingStatus::Completed => self::Completed,
            BookingStatus::Approved => match ($bookingRequest['schedule_review']) {
                ScheduleReviewStatus::PendingReview => self::AwaitingScheduleReview,
                ScheduleReviewStatus::Approved => match ($bookingRequest['trip_progress']) {
                    null, TripProgress::Assigned => self::VehicleArranged,
                    TripProgress::Accepted => self::DriverAccepted,
                    TripProgress::EnRoute, TripProgress::AtPickup => self::OnTrip,
                    TripProgress::Delivered => self::Completed,
                },
                default => self::AwaitingVehicleAssignment,
            },
        };
    }

    /**
     * Get the human readable label for the stage.
     */
    public function label(): string
    {
        return match ($this) {
            self::AwaitingDepartmentApproval => __('Waiting for department head approval'),
            self::AwaitingVehicleAssignment => __('Waiting for the admin to arrange a vehicle'),
            self::AwaitingScheduleReview => __('Waiting for the Head of Admin to check the schedule'),
            self::VehicleArranged => __('Vehicle arranged'),
            self::DriverAccepted => __('Driver accepted the job'),
            self::OnTrip => __('On the trip'),
            self::Completed => __('Completed'),
            self::Rejected => __('Rejected'),
            self::Cancelled => __('Cancelled'),
        };
    }

    /**
     * Get the Flux badge color used to display the stage.
     */
    public function color(): string
    {
        return match ($this) {
            self::AwaitingDepartmentApproval, self::AwaitingVehicleAssignment, self::AwaitingScheduleReview => 'amber',
            self::VehicleArranged, self::DriverAccepted, self::OnTrip => 'green',
            self::Completed => 'blue',
            self::Rejected => 'red',
            self::Cancelled => 'zinc',
        };
    }
}
