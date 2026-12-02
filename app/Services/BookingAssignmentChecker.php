<?php

namespace App\Services;

use App\Contracts\BookingRequestStore;
use App\Contracts\DriverStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;

/**
 * Checks whether a vehicle and driver can be assigned to a booking request.
 *
 * Used by both the approver page and the admin dispatch page so the rules stay identical.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 */
class BookingAssignmentChecker
{
    public function __construct(
        protected BookingRequestStore $bookingRequests,
        protected VehicleStore $vehicles,
        protected DriverStore $drivers,
    ) {}

    /**
     * Get the problems with an assignment, keyed by "vehicle" or "driver". Empty when it is fine.
     *
     * @param  BookingRequest  $bookingRequest
     * @return array<'vehicle'|'driver', string>
     */
    public function problems(array $bookingRequest, string $vehicleLabel, string $driverName, string $departureTime, ?string $returnTime): array
    {
        $problems = [];
        $vehicle = $this->vehicles->findByLabel($vehicleLabel);
        $driver = $this->drivers->findByName($driverName);

        if ($vehicle === null || ! $vehicle['status']->isAssignable()) {
            $problems['vehicle'] = __('This vehicle is not available for trips.');
        } elseif ($vehicle['seats'] < $bookingRequest['passengers']) {
            $problems['vehicle'] = __('This vehicle has :seats seats but the trip needs :passengers.', [
                'seats' => $vehicle['seats'],
                'passengers' => $bookingRequest['passengers'],
            ]);
        } elseif ($clashingId = $this->clashingApprovedRequestId($bookingRequest, 'vehicle', $vehicleLabel, $departureTime, $returnTime)) {
            $problems['vehicle'] = __('Already assigned to :id at an overlapping time.', ['id' => $clashingId]);
        }

        if ($driver === null || ! $driver['status']->isAssignable()) {
            $problems['driver'] = __('This driver is not available for trips.');
        } elseif ($clashingId = $this->clashingApprovedRequestId($bookingRequest, 'driver', $driverName, $departureTime, $returnTime)) {
            $problems['driver'] = __('Already assigned to :id at an overlapping time.', ['id' => $clashingId]);
        }

        return $problems;
    }

    /**
     * Find another approved request on the same day that uses this vehicle or driver at an overlapping time.
     *
     * A trip without a return time is treated as lasting until the end of the day.
     *
     * @param  BookingRequest  $bookingRequest
     * @param  'vehicle'|'driver'  $field
     */
    public function clashingApprovedRequestId(array $bookingRequest, string $field, string $value, string $departureTime, ?string $returnTime): ?string
    {
        $endsAt = $returnTime ?: '23:59';

        foreach ($this->bookingRequests->all() as $other) {
            $overlaps = $other['id'] !== $bookingRequest['id']
                && $other['status'] === BookingStatus::Approved
                && $other['travel_date'] === $bookingRequest['travel_date']
                && $other[$field] === $value
                && $other['departure_time'] < $endsAt
                && $departureTime < ($other['return_time'] ?? '23:59');

            if ($overlaps) {
                return $other['id'];
            }
        }

        return null;
    }
}
