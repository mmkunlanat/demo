<?php

namespace App\Contracts;

use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Enums\TripIssue;
use App\Enums\TripProgress;
use App\Models\User;

/**
 * Storage for vehicle booking requests, shared by the booker, approver, admin, Head of Admin and driver pages.
 *
 * The application currently binds a session-backed mock implementation.
 * Swap the binding in AppServiceProvider for an Eloquent-backed
 * implementation once the database tables exist.
 *
 * @phpstan-type TripLogEntry array{
 *     at: string,
 *     kind: 'progress'|'issue'|'note',
 *     progress: ?TripProgress,
 *     issue: ?TripIssue,
 *     note: ?string,
 *     by: ?string,
 * }
 * @phpstan-type ScheduleReviewLogEntry array{
 *     at: string,
 *     status: ScheduleReviewStatus,
 *     note: ?string,
 *     by: ?string,
 * }
 * @phpstan-type BookingStop array{
 *     detail: string,
 *     time: ?string,
 *     passengers: int,
 *     place: string,
 *     added_by?: ?string,
 * }
 * @phpstan-type BookingRequest array{
 *     id: string,
 *     parent_id: ?string,
 *     requester_id: ?int,
 *     requester_name: string,
 *     requester_department: ?string,
 *     related_departments: list<string>,
 *     requester_phone: ?string,
 *     preferred_driver: ?string,
 *     booking_date: ?string,
 *     travel_date: string,
 *     departure_time: string,
 *     return_time: ?string,
 *     origin: string,
 *     destination: string,
 *     passengers: int,
 *     purpose: string,
 *     notes: ?string,
 *     stops: list<BookingStop>,
 *     stop_completions: list<?string>,
 *     status: BookingStatus,
 *     vehicle: ?string,
 *     driver: ?string,
 *     status_note: ?string,
 *     approver_name: ?string,
 *     decided_at: ?string,
 *     trip_progress: ?TripProgress,
 *     trip_log: list<TripLogEntry>,
 *     schedule_review: ?ScheduleReviewStatus,
 *     review_log: list<ScheduleReviewLogEntry>,
 *     created_at: string,
 *     updated_at: string,
 * }
 * @phpstan-type BookingRequestAttributes array{
 *     travel_date: string,
 *     departure_time: string,
 *     return_time: ?string,
 *     origin: string,
 *     destination: string,
 *     passengers: int,
 *     purpose: string,
 *     notes: ?string,
 *     stops?: list<BookingStop>,
 *     requester_name?: string,
 *     requester_department?: ?string,
 *     related_departments?: list<string>,
 *     requester_phone?: ?string,
 *     preferred_driver?: ?string,
 *     booking_date?: ?string,
 * }
 *
 * `stops` holds the FM form's mission rows (up to 6). The first stop is mirrored in
 * purpose / destination, so pages that only read those fields keep working.
 * Requests made before stops existed have an empty list.
 *
 * The requester_* and preferred_driver attributes are only read by create(): the new request
 * form can name someone other than the signed-in booker and suggest a driver. The driver the
 * admin assigns is still kept in `driver`; `preferred_driver` is only the booker's wish.
 * `booking_date` is the date the booker wrote on the form (Y-m-d); `created_at` stays the
 * moment it was actually sent. Older requests have no booking date.
 *
 * `related_departments` names the other departments a request concerns. Everyone in those
 * departments may read the request (read only); only the booker may edit or cancel it.
 */
interface BookingRequestStore
{
    /**
     * Get every booking request, newest first.
     *
     * @return list<BookingRequest>
     */
    public function all(): array;

    /**
     * Get the booking requests made by one requester, newest first.
     *
     * @return list<BookingRequest>
     */
    public function forRequester(User $requester): array;

    /**
     * Get the requests made for a department or naming it as a related department, newest first.
     *
     * @return list<BookingRequest>
     */
    public function forDepartment(string $department): array;

    /**
     * Get the trips assigned to a driver whose schedule the Head of Admin has approved.
     *
     * @return list<BookingRequest>
     */
    public function forDriver(string $driverName): array;

    /**
     * Get every request that has a schedule (an assigned vehicle and driver), newest first.
     *
     * @return list<BookingRequest>
     */
    public function forScheduleReview(): array;

    /**
     * Get the upcoming (approved, not yet completed or cancelled) trips in one review status.
     *
     * @return list<BookingRequest>
     */
    public function activeSchedules(ScheduleReviewStatus $status): array;

    /**
     * Send a dispatched trip's schedule to the Head of Admin for review.
     *
     * @return BookingRequest
     */
    public function submitSchedule(string $id, User $submittedBy, ?string $note = null): array;

    /**
     * Approve a schedule under review; the trip is then released to its driver.
     *
     * @return BookingRequest
     */
    public function approveSchedule(string $id, User $reviewer, ?string $note = null): array;

    /**
     * Return a schedule under review to the admin team with the changes needed.
     *
     * @return BookingRequest
     */
    public function requestScheduleChanges(string $id, User $reviewer, string $comment): array;

    /**
     * Move an approved trip to the driver's next step and log it.
     *
     * Reaching TripProgress::Delivered completes the booking.
     *
     * @return BookingRequest
     */
    public function advanceTrip(string $id, TripProgress $progress, ?string $note, string $by): array;

    /**
     * Take some stops (indexes into `stops`) of an approved request still waiting for a vehicle,
     * so the admin team can put them on one vehicle. When only part of the stops is chosen, they
     * move to a new part of the request (e.g. BK-0005-2, `parent_id` BK-0005) with the same
     * requester and approval; the rest stay on the original. Choosing every stop returns the request as it is.
     *
     * @param  list<int>  $indexes
     * @return BookingRequest the request (or new part) that now holds exactly the chosen stops
     */
    public function splitStops(string $id, array $indexes): array;

    /**
     * Add a stop to a scheduled trip from the vehicle schedule (marked as added by the admin team).
     * A schedule already sent for review or approved goes back to draft, to be sent again.
     *
     * @param  array{detail: string, time: ?string, passengers: int, place: string}  $stop
     * @return BookingRequest
     */
    public function addStop(string $id, array $stop, User $addedBy): array;

    /**
     * Insert a stop added by the admin team right after the stop at $afterIndex (-1: first).
     * A reviewed schedule goes back to draft.
     *
     * @param  array{detail: string, time: ?string, passengers: int, place: string}  $stop
     * @return BookingRequest
     */
    public function insertStop(string $id, int $afterIndex, array $stop, User $addedBy): array;

    /**
     * Replace the text of one stop of a scheduled trip (typed in the vehicle schedule). A reviewed schedule goes back to draft.
     *
     * @param  array{detail: string, time: ?string, passengers: int, place: string}  $stop
     * @return BookingRequest
     */
    public function updateStop(string $id, int $index, array $stop, User $changedBy): array;

    /**
     * Move a trip that is not on a vehicle yet (or whose driver has not accepted it) to another travel date.
     *
     * @return BookingRequest
     */
    public function changeTravelDate(string $id, string $travelDate, User $changedBy): array;

    /**
     * Take a stop off a scheduled trip (it must keep at least one). A stop the admin team added is
     * deleted; a stop from the booker's request goes back to the requests waiting for a vehicle,
     * as its own part of the request. A reviewed schedule goes back to draft.
     *
     * @return BookingRequest the trip without the stop
     */
    public function removeStop(string $id, int $index, User $removedBy): array;

    /**
     * Take an approved trip off the vehicle schedule: it loses its vehicle, driver and schedule
     * review and waits for a vehicle again.
     *
     * @return BookingRequest
     */
    public function unassign(string $id, User $removedBy): array;

    /**
     * Mark one destination of a trip as done (index into its stops; a trip without stops has one).
     * The trip stays open after the last destination: the driver then presses "finish job",
     * which moves it to TripProgress::Delivered (advanceTrip) and completes the booking.
     *
     * `stop_completions` holds the time each destination was done (null while it is not).
     *
     * @return BookingRequest
     */
    public function completeStop(string $id, int $index, string $by): array;

    /**
     * Mark a finished destination as not done again (only while the trip is still open).
     *
     * @return BookingRequest
     */
    public function undoStop(string $id, int $index, string $by): array;

    /**
     * Add a note to the trip log, optionally reporting a problem.
     *
     * @return BookingRequest
     */
    public function addTripNote(string $id, ?TripIssue $issue, string $note, string $by): array;

    /**
     * Find a booking request by its identifier.
     *
     * @return BookingRequest|null
     */
    public function find(string $id): ?array;

    /**
     * Create a new pending booking request on behalf of the requester.
     *
     * @param  BookingRequestAttributes  $attributes
     * @return BookingRequest
     */
    public function create(array $attributes, User $requester): array;

    /**
     * Update the trip details of an existing booking request.
     *
     * @param  BookingRequestAttributes  $attributes
     * @return BookingRequest
     */
    public function update(string $id, array $attributes): array;

    /**
     * Approve a pending request and assign the vehicle and driver.
     *
     * @return BookingRequest
     */
    public function approve(string $id, User $approver, string $vehicle, string $driver, ?string $note = null): array;

    /**
     * Approve a pending request without a vehicle or driver; the admin team assigns them later.
     *
     * @return BookingRequest
     */
    public function approveRequest(string $id, User $approver, ?string $note = null): array;

    /**
     * Dispatch a request: assign or reassign the vehicle and driver and set the trip times.
     *
     * Pending and approved requests end up approved. Changing a schedule that was
     * already sent for review or approved returns it to draft, to be sent again.
     *
     * @return BookingRequest
     */
    public function assign(string $id, User $assignedBy, string $vehicle, string $driver, string $departureTime, ?string $returnTime, ?string $note = null): array;

    /**
     * Correct a trip's vehicle, driver, times, department or booker name straight from the schedule,
     * whatever stage it is at (a completed trip stays completed). A new driver on a trip still under
     * way must accept it again, and a schedule under or past review goes back to draft.
     *
     * @param  array{vehicle?: string, driver?: string, departure_time?: string, return_time?: ?string, requester_department?: ?string, requester_name?: string}  $changes
     * @return BookingRequest
     */
    public function correctTrip(string $id, array $changes, User $changedBy): array;

    /**
     * Mark an approved trip as completed.
     *
     * @return BookingRequest
     */
    public function complete(string $id): array;

    /**
     * Reject a pending request with the reason given by the approver.
     *
     * @return BookingRequest
     */
    public function reject(string $id, User $approver, string $reason): array;

    /**
     * Cancel a request on behalf of the booker.
     *
     * @return BookingRequest
     */
    public function cancel(string $id, ?string $reason = null): array;
}
