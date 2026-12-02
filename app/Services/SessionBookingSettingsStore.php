<?php

namespace App\Services;

use App\Contracts\BookingSettingsStore;
use Illuminate\Contracts\Session\Session;

/**
 * Mock settings storage kept in the session, defaulting to config('booking.settings').
 *
 * @phpstan-import-type BookingSettings from BookingSettingsStore
 */
class SessionBookingSettingsStore implements BookingSettingsStore
{
    public const string SESSION_KEY = 'mock.settings';

    public function __construct(protected Session $session) {}

    /**
     * {@inheritDoc}
     */
    public function get(): array
    {
        $settings = [...config()->array('booking.settings'), ...(array) $this->session->get(self::SESSION_KEY, [])];

        return [
            'organisation_name' => (string) $settings['organisation_name'],
            'default_origin' => (string) $settings['default_origin'],
            'max_passengers' => (int) $settings['max_passengers'],
            'service_starts_at' => (string) $settings['service_starts_at'],
            'service_ends_at' => (string) $settings['service_ends_at'],
            'allow_same_day_booking' => (bool) $settings['allow_same_day_booking'],
            'due_soon_days' => (int) $settings['due_soon_days'],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function update(array $settings): array
    {
        $this->session->put(self::SESSION_KEY, $settings);

        return $this->get();
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): array
    {
        $this->session->forget(self::SESSION_KEY);

        return $this->get();
    }
}
