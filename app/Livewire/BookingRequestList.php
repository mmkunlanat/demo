<?php

namespace App\Livewire;

use App\Contracts\BookingRequestStore;
use App\Enums\BookingStatus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Base for pages that list booking requests with search, status and travel date filters.
 *
 * Extending pages decide which requests are visible and in which order trips are listed.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 *
 * @property-read list<BookingRequest> $bookingRequests
 * @property-read list<BookingRequest> $filteredBookingRequests
 * @property-read array<string, int> $statusCounts
 * @property-read bool $hasInvalidDateRange
 * @property-read bool $hasActiveFilters
 */
abstract class BookingRequestList extends Component
{
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dateTo = '';

    /**
     * Load the booking requests this page may show.
     *
     * @return list<BookingRequest>
     */
    abstract protected function loadBookingRequests(): array;

    /**
     * Extra page-specific filtering on top of search, status and dates.
     *
     * @param  BookingRequest  $bookingRequest
     */
    protected function matchesExtraFilters(array $bookingRequest): bool
    {
        return true;
    }

    /**
     * Whether the latest trip is listed first (history) or the soonest trip (work queue).
     */
    protected function listsLatestTripFirst(): bool
    {
        return true;
    }

    /**
     * Every booking request this page may show.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function bookingRequests(): array
    {
        return $this->loadBookingRequests();
    }

    /**
     * Booking requests matching the search, status and travel date range, sorted by travel date.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function filteredBookingRequests(): array
    {
        if ($this->hasInvalidDateRange) {
            return [];
        }

        $status = BookingStatus::tryFrom($this->statusFilter);
        $search = Str::lower(trim($this->search));
        $dateFrom = $this->validDateOrNull($this->dateFrom);
        $dateTo = $this->validDateOrNull($this->dateTo);

        $matches = array_values(array_filter(
            $this->bookingRequests,
            function (array $bookingRequest) use ($status, $search, $dateFrom, $dateTo): bool {
                if ($status !== null && $bookingRequest['status'] !== $status) {
                    return false;
                }

                if (! $this->matchesExtraFilters($bookingRequest)) {
                    return false;
                }

                if ($dateFrom !== null && $bookingRequest['travel_date'] < $dateFrom) {
                    return false;
                }

                if ($dateTo !== null && $bookingRequest['travel_date'] > $dateTo) {
                    return false;
                }

                if ($search === '') {
                    return true;
                }

                $haystack = Str::lower(implode(' ', [
                    $bookingRequest['id'],
                    $bookingRequest['requester_name'],
                    $bookingRequest['requester_department'] ?? '',
                    $bookingRequest['origin'],
                    $bookingRequest['destination'],
                    $bookingRequest['purpose'],
                ]));

                return str_contains($haystack, $search);
            },
        ));

        $latestTripFirst = $this->listsLatestTripFirst();

        usort($matches, function (array $first, array $second) use ($latestTripFirst): int {
            $comparison = [$first['travel_date'], $first['departure_time']] <=> [$second['travel_date'], $second['departure_time']];

            return $latestTripFirst ? -$comparison : $comparison;
        });

        return $matches;
    }

    /**
     * Number of booking requests per status value, plus the overall total under ''.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function statusCounts(): array
    {
        $counts = ['' => count($this->bookingRequests)];

        foreach (BookingStatus::cases() as $status) {
            $counts[$status->value] = count(array_filter(
                $this->bookingRequests,
                fn (array $bookingRequest): bool => $bookingRequest['status'] === $status,
            ));
        }

        return $counts;
    }

    /**
     * Determine whether the start of the date range is after its end.
     */
    #[Computed]
    public function hasInvalidDateRange(): bool
    {
        $dateFrom = $this->validDateOrNull($this->dateFrom);
        $dateTo = $this->validDateOrNull($this->dateTo);

        return $dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo;
    }

    /**
     * Determine whether any filter is currently applied.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->search !== '' || $this->statusFilter !== '' || $this->dateFrom !== '' || $this->dateTo !== '';
    }

    /**
     * Fill the travel date range from a quick preset.
     */
    public function applyDatePreset(string $preset): void
    {
        $today = Date::today();

        [$dateFrom, $dateTo] = match ($preset) {
            'upcoming' => [$today, null],
            'last-30-days' => [$today->subDays(30), $today],
            'this-month' => [$today->startOfMonth(), $today->endOfMonth()],
            'past' => [null, $today->subDay()],
            default => [null, null],
        };

        $this->dateFrom = $dateFrom?->toDateString() ?? '';
        $this->dateTo = $dateTo?->toDateString() ?? '';
    }

    /**
     * Clear every filter.
     */
    public function clearFilters(): void
    {
        $this->reset('search', 'statusFilter', 'dateFrom', 'dateTo');
    }

    /**
     * Forget cached list data after the store changes.
     */
    protected function refreshBookingRequests(): void
    {
        unset($this->bookingRequests, $this->filteredBookingRequests, $this->statusCounts);
    }

    /**
     * Return the date when it is a valid Y-m-d string.
     */
    protected function validDateOrNull(string $date): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && strtotime($date) !== false ? $date : null;
    }
}
