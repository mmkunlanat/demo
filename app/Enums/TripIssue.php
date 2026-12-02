<?php

namespace App\Enums;

/**
 * Problems a driver can report during a trip.
 */
enum TripIssue: string
{
    case Delay = 'delay';
    case Breakdown = 'breakdown';
    case PassengerNoShow = 'passenger_no_show';
    case RouteChange = 'route_change';
    case Other = 'other';

    /**
     * Get the human readable label for the issue.
     */
    public function label(): string
    {
        return match ($this) {
            self::Delay => __('Running late'),
            self::Breakdown => __('Vehicle problem'),
            self::PassengerNoShow => __('Passenger did not show up'),
            self::RouteChange => __('Route changed'),
            self::Other => __('Other problem'),
        };
    }
}
