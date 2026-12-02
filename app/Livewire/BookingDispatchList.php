<?php

namespace App\Livewire;

use App\Contracts\BookingRequestStore;
use App\Contracts\DriverStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Services\BookingAssignmentChecker;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

/**
 * Base for pages that decide on booking requests: open details, reject,
 * and assign a vehicle and driver.
 *
 * Used by the approver page and the admin dispatch page.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 * @phpstan-import-type Vehicle from VehicleStore
 * @phpstan-import-type Driver from DriverStore
 *
 * @property-read BookingRequest|null $selectedBookingRequest
 * @property-read list<Vehicle> $assignableVehicles
 * @property-read list<Driver> $assignableDrivers
 */
abstract class BookingDispatchList extends BookingRequestList
{
    public ?string $selectedId = null;

    public string $vehicle = '';

    public string $driver = '';

    public string $approvalNote = '';

    public string $rejectionReason = '';

    /**
     * Every booking request from every requester.
     *
     * @return list<BookingRequest>
     */
    protected function loadBookingRequests(): array
    {
        return app(BookingRequestStore::class)->all();
    }

    /**
     * The request currently open in a modal.
     *
     * @return BookingRequest|null
     */
    #[Computed]
    public function selectedBookingRequest(): ?array
    {
        return $this->selectedId === null ? null : app(BookingRequestStore::class)->find($this->selectedId);
    }

    /**
     * Vehicles that are currently available for trips.
     *
     * @return list<Vehicle>
     */
    #[Computed]
    public function assignableVehicles(): array
    {
        return array_values(array_filter(
            app(VehicleStore::class)->all(),
            fn (array $vehicle): bool => $vehicle['status']->isAssignable(),
        ));
    }

    /**
     * Drivers that are currently available for trips.
     *
     * @return list<Driver>
     */
    #[Computed]
    public function assignableDrivers(): array
    {
        return array_values(array_filter(
            app(DriverStore::class)->all(),
            fn (array $driver): bool => $driver['status']->isAssignable(),
        ));
    }

    /**
     * Open the detail modal for a request.
     */
    public function showBookingRequest(string $id): void
    {
        $this->selectBookingRequestOrFail($id);

        Flux::modal('booking-request-detail')->show();
    }

    /**
     * Reset modal state once the detail modal is closed.
     */
    public function closeBookingRequest(): void
    {
        $this->selectedId = null;
    }

    /**
     * Open the rejection modal for a pending request.
     */
    public function startRejection(string $id): void
    {
        $bookingRequest = $this->selectBookingRequestOrFail($id);

        abort_unless($bookingRequest['status'] === BookingStatus::Pending, 403);

        $this->rejectionReason = '';
        $this->resetErrorBag();

        Flux::modal('confirm-rejection')->show();
    }

    /**
     * Reject the selected pending request with a reason.
     */
    public function rejectBookingRequest(): void
    {
        $bookingRequest = $this->selectedBookingRequestOrFail();

        abort_unless($bookingRequest['status'] === BookingStatus::Pending, 403);

        $this->validate(
            ['rejectionReason' => ['required', 'string', 'max:255']],
            attributes: ['rejectionReason' => __('reason')],
        );

        app(BookingRequestStore::class)->reject($bookingRequest['id'], auth()->user(), trim($this->rejectionReason));

        $this->refreshBookingRequests();

        Flux::modal('confirm-rejection')->close();
        Flux::toast(variant: 'warning', text: __('Request :id rejected.', ['id' => $bookingRequest['id']]));
    }

    /**
     * Pre-fill the vehicle and driver: keep the current assignment, or suggest
     * the smallest available vehicle with enough seats.
     *
     * @param  BookingRequest  $bookingRequest
     */
    protected function prepareAssignment(array $bookingRequest): void
    {
        $smallestFittingVehicle = collect($this->assignableVehicles)
            ->filter(fn (array $vehicle): bool => $vehicle['seats'] >= $bookingRequest['passengers'])
            ->sortBy('seats')
            ->first();

        $this->vehicle = $bookingRequest['vehicle'] ?? $smallestFittingVehicle['label'] ?? '';
        $this->driver = $bookingRequest['driver'] ?? '';
        $this->approvalNote = '';
        $this->resetErrorBag();
    }

    /**
     * Validate the chosen vehicle, driver and note for the given trip times.
     *
     * @param  BookingRequest  $bookingRequest
     */
    protected function assignmentIsValid(array $bookingRequest, string $departureTime, ?string $returnTime): bool
    {
        $this->validate([
            'vehicle' => ['required', 'string', Rule::in(array_column($this->assignableVehicles, 'label'))],
            'driver' => ['required', 'string', Rule::in(array_column($this->assignableDrivers, 'name'))],
            'approvalNote' => ['nullable', 'string', 'max:255'],
        ], attributes: [
            'vehicle' => __('vehicle'),
            'driver' => __('driver'),
            'approvalNote' => __('note'),
        ]);

        $problems = app(BookingAssignmentChecker::class)->problems($bookingRequest, $this->vehicle, $this->driver, $departureTime, $returnTime);

        foreach ($problems as $field => $message) {
            $this->addError($field, $message);
        }

        return $problems === [];
    }

    /**
     * Select a request for the modals, or fail when it does not exist.
     *
     * @return BookingRequest
     */
    protected function selectBookingRequestOrFail(string $id): array
    {
        $bookingRequest = app(BookingRequestStore::class)->find($id) ?? abort(404);

        $this->selectedId = $id;
        unset($this->selectedBookingRequest);

        return $bookingRequest;
    }

    /**
     * @return BookingRequest
     */
    protected function selectedBookingRequestOrFail(): array
    {
        return $this->selectedBookingRequest ?? abort(404);
    }

    /**
     * Forget cached computed data after the store changes.
     */
    protected function refreshBookingRequests(): void
    {
        parent::refreshBookingRequests();

        unset($this->selectedBookingRequest);
    }
}
