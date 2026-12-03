<?php

namespace App\Concerns;

use App\Contracts\BookingSettingsStore;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

trait BookingRequestValidationRules
{
    /**
     * The FM form has room for six mission rows.
     */
    public const int MAX_BOOKING_STOPS = 6;

    /**
     * Get the validation rules used to validate vehicle booking requests.
     *
     * The earliest travel date, service hours and passenger limit come from the admin settings.
     *
     * @return array<string, array<int, ValidationRule|string>>
     */
    protected function bookingRequestRules(): array
    {
        $settings = app(BookingSettingsStore::class)->get();
        $earliestTravelDate = $settings['allow_same_day_booking'] ? 'today' : 'tomorrow';

        return [
            'travel_date' => ['required', 'date_format:Y-m-d', "after_or_equal:{$earliestTravelDate}"],
            'departure_time' => ['required', 'date_format:H:i', "after_or_equal:{$settings['service_starts_at']}", "before_or_equal:{$settings['service_ends_at']}"],
            'return_time' => ['nullable', 'date_format:H:i', 'after:departure_time', "before_or_equal:{$settings['service_ends_at']}"],
            'origin' => ['required', 'string', 'max:255'],
            'destination' => ['required', 'string', 'max:255', 'different:origin'],
            'passengers' => ['required', 'integer', 'min:1', "max:{$settings['max_passengers']}"],
            'purpose' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Get the validation rules for the FM form's mission rows (1 to 6 stops).
     *
     * @return array<string, array<int, ValidationRule|string>>
     */
    protected function bookingStopRules(): array
    {
        $settings = app(BookingSettingsStore::class)->get();

        return [
            'stops' => ['required', 'array', 'min:1', 'max:'.self::MAX_BOOKING_STOPS],
            'stops.*.detail' => ['required', 'string', 'max:255'],
            'stops.*.time' => ['nullable', 'date_format:H:i'],
            'stops.*.passengers' => ['required', 'integer', 'min:1', "max:{$settings['max_passengers']}"],
            'stops.*.place' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Get the extra rules for the new request form: who the request is for, a contact
     * number, an optional preferred driver, and a required end time.
     *
     * @param  list<string>  $departments
     * @return array<string, array<int, mixed>>
     */
    protected function newRequestRules(array $departments): array
    {
        $settings = app(BookingSettingsStore::class)->get();

        return [
            'booking_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'before_or_equal:travel_date'],
            'requester_name' => ['required', 'string', 'max:255'],
            'requester_department' => ['required', 'string', Rule::in($departments)],
            'requester_phone' => ['required', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{9,20}$/'],
            'preferred_driver' => ['nullable', 'string', 'max:255'],
            'return_time' => ['required', 'date_format:H:i', 'after:departure_time', "before_or_equal:{$settings['service_ends_at']}"],
        ];
    }

    /**
     * Get the rules for the other departments a request concerns (optional, known departments only).
     *
     * @param  list<string>  $departments
     * @return array<string, array<int, mixed>>
     */
    protected function relatedDepartmentRules(array $departments): array
    {
        return [
            'related_departments' => ['array'],
            'related_departments.*' => ['string', 'distinct', Rule::in($departments)],
        ];
    }

    /**
     * Get the custom validation messages for booking request fields.
     *
     * @return array<string, string>
     */
    protected function bookingRequestMessages(): array
    {
        $settings = app(BookingSettingsStore::class)->get();
        $outsideServiceHours = __('Trips must be within service hours (:start–:end).', [
            'start' => $settings['service_starts_at'],
            'end' => $settings['service_ends_at'],
        ]);

        return [
            'departure_time.after_or_equal' => $outsideServiceHours,
            'departure_time.before_or_equal' => $outsideServiceHours,
            'return_time.before_or_equal' => $outsideServiceHours,
            'requester_phone.regex' => __('Enter a phone number of 9 to 20 digits.'),
            'booking_date.before_or_equal' => __('The booking date cannot be later than today or the date of use.'),
        ];
    }

    /**
     * Get the human readable attribute names for booking request fields.
     *
     * @return array<string, string>
     */
    protected function bookingRequestAttributes(): array
    {
        return [
            'travel_date' => __('travel date'),
            'departure_time' => __('departure time'),
            'return_time' => __('return time'),
            'origin' => __('origin'),
            'destination' => __('destination'),
            'passengers' => __('passengers'),
            'purpose' => __('purpose'),
            'notes' => __('notes'),
            'booking_date' => __('booking date'),
            'requester_name' => __('requester name'),
            'requester_department' => __('department'),
            'related_departments' => __('related departments'),
            'related_departments.*' => __('related department'),
            'requester_phone' => __('contact phone number'),
            'preferred_driver' => __('driver'),
            'stops' => __('mission rows'),
            'stops.*.detail' => __('mission details'),
            'stops.*.time' => __('time'),
            'stops.*.passengers' => __('number of people'),
            'stops.*.place' => __('place'),
        ];
    }
}
