<?php

namespace App\Livewire;

use App\Contracts\BookingRequestStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use Flux\Flux;
use Livewire\Attributes\Computed;

/**
 * Base for the admin pages that build the vehicle schedule: assign a vehicle,
 * driver and 24-hour times, then send the schedule to the Head of Admin.
 *
 * Used by the admin schedule (main) page and the admin bookings list.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 *
 * @property-read list<BookingRequest> $returnedSchedules
 * @property-read list<BookingRequest> $draftSchedules
 */
abstract class ScheduleDispatchList extends BookingDispatchList
{
    public string $departureTime = '';

    public ?string $returnTime = null;

    public string $scheduleNote = '';

    public bool $isSubmittingAllSchedules = false;

    /**
     * Upcoming trips the Head of Admin returned for changes (the admin team's notifications).
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function returnedSchedules(): array
    {
        return app(BookingRequestStore::class)->activeSchedules(ScheduleReviewStatus::ChangesRequested);
    }

    /**
     * Upcoming dispatched trips that have not been sent for review yet.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function draftSchedules(): array
    {
        return app(BookingRequestStore::class)->activeSchedules(ScheduleReviewStatus::Draft);
    }

    /**
     * Open the dispatch modal to assign or reassign a vehicle and driver.
     */
    public function startDispatch(string $id): void
    {
        $bookingRequest = $this->selectBookingRequestOrFail($id);

        abort_unless($this->isDispatchable($bookingRequest), 403);

        $this->prepareAssignment($bookingRequest);
        $this->departureTime = $bookingRequest['departure_time'];
        $this->returnTime = $bookingRequest['return_time'];

        Flux::modal('dispatch-booking')->show();
    }

    /**
     * Save the vehicle, driver and trip times; the request becomes approved.
     * Optionally send the schedule straight to the Head of Admin for review.
     */
    public function dispatchBookingRequest(bool $sendForReview = false): void
    {
        $bookingRequest = $this->selectedBookingRequestOrFail();

        abort_unless($this->isDispatchable($bookingRequest), 403);

        $this->validate([
            'departureTime' => ['required', 'date_format:H:i'],
            'returnTime' => ['nullable', 'date_format:H:i', 'after:departureTime'],
        ], attributes: [
            'departureTime' => __('departure time'),
            'returnTime' => __('return time'),
        ]);

        if (! $this->assignmentIsValid($bookingRequest, $this->departureTime, $this->returnTime)) {
            return;
        }

        $dispatched = app(BookingRequestStore::class)->assign(
            $bookingRequest['id'],
            auth()->user(),
            $this->vehicle,
            $this->driver,
            $this->departureTime,
            $this->returnTime,
            filled($this->approvalNote) ? trim($this->approvalNote) : $bookingRequest['status_note'],
        );

        $isSentForReview = $sendForReview && $this->sendForReviewIfReady($dispatched);

        $this->refreshBookingRequests();

        Flux::modal('dispatch-booking')->close();
        Flux::toast(variant: 'success', text: $isSentForReview
            ? __('Request :id dispatched and sent to the Head of Admin for review.', ['id' => $bookingRequest['id']])
            : __('Request :id dispatched. Send the schedule to the Head of Admin when it is ready.', ['id' => $bookingRequest['id']]));
    }

    /**
     * Ask for confirmation before sending one schedule, or every draft schedule, to the Head of Admin.
     */
    public function startScheduleSubmission(?string $id = null): void
    {
        $this->isSubmittingAllSchedules = $id === null;

        if ($id === null) {
            abort_if($this->draftSchedules === [], 403);
        } else {
            abort_unless($this->canSubmitSchedule($this->selectBookingRequestOrFail($id)), 403);
        }

        $this->scheduleNote = '';
        $this->resetErrorBag();

        Flux::modal('submit-schedule')->show();
    }

    /**
     * Send the chosen schedule(s) to the Head of Admin for review.
     */
    public function submitSchedules(): void
    {
        $this->validate(
            ['scheduleNote' => ['nullable', 'string', 'max:255']],
            attributes: ['scheduleNote' => __('note')],
        );

        $bookingRequests = $this->isSubmittingAllSchedules ? $this->draftSchedules : [$this->selectedBookingRequestOrFail()];

        abort_if($bookingRequests === [], 403);

        foreach ($bookingRequests as $bookingRequest) {
            abort_unless($this->canSubmitSchedule($bookingRequest), 403);
        }

        $note = filled($this->scheduleNote) ? trim($this->scheduleNote) : null;

        foreach ($bookingRequests as $bookingRequest) {
            app(BookingRequestStore::class)->submitSchedule($bookingRequest['id'], auth()->user(), $note);
        }

        $this->refreshBookingRequests();

        Flux::modal('submit-schedule')->close();
        Flux::modal('booking-request-detail')->close();
        Flux::toast(variant: 'success', text: trans_choice(
            '{1} Schedule :id sent to the Head of Admin for review.|[2,*] :count schedules sent to the Head of Admin for review.',
            count($bookingRequests),
            ['id' => $bookingRequests[0]['id']],
        ));
    }

    /**
     * Determine whether a request can be given a vehicle, driver and times: only once the
     * department head has approved it. The admin team arranges vehicles; it never approves.
     *
     * @param  BookingRequest  $bookingRequest
     */
    protected function isDispatchable(array $bookingRequest): bool
    {
        return $bookingRequest['status'] === BookingStatus::Approved;
    }

    /**
     * Determine whether a dispatched trip's schedule can be sent for review.
     *
     * @param  BookingRequest  $bookingRequest
     */
    protected function canSubmitSchedule(array $bookingRequest): bool
    {
        return $bookingRequest['status'] === BookingStatus::Approved
            && ($bookingRequest['schedule_review']?->isSubmittable() ?? false);
    }

    /**
     * Send a freshly dispatched schedule for review when it is in a state that allows it.
     *
     * @param  BookingRequest  $bookingRequest
     */
    protected function sendForReviewIfReady(array $bookingRequest): bool
    {
        if (! $this->canSubmitSchedule($bookingRequest)) {
            return false;
        }

        app(BookingRequestStore::class)->submitSchedule($bookingRequest['id'], auth()->user());

        return true;
    }

    /**
     * Forget cached computed data after the store changes.
     */
    protected function refreshBookingRequests(): void
    {
        parent::refreshBookingRequests();

        unset($this->returnedSchedules, $this->draftSchedules);
    }
}
