<?php

namespace App\Services;

use App\Contracts\BookingRequestStore;
use App\Contracts\StaffDirectory;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Enums\TripIssue;
use App\Enums\TripProgress;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Mock booking request storage kept in the user's session.
 *
 * Nothing is written to the database. The booker, approver, admin, Head of Admin
 * and driver pages read the same session, so a change on one page shows up on the
 * others. The first time the store is read it is seeded with sample requests: four
 * made by the signed-in user and six made by other (fictional) employees.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 * @phpstan-import-type BookingRequestAttributes from BookingRequestStore
 * @phpstan-import-type BookingStop from BookingRequestStore
 *
 * @phpstan-type StoredTripLogEntry array{at: string, kind: 'progress'|'issue'|'note', progress: ?string, issue: ?string, note: ?string, by: ?string}
 * @phpstan-type StoredReviewLogEntry array{at: string, status: string, note: ?string, by: ?string}
 * @phpstan-type StoredBookingStop array{detail: string, time: ?string, passengers: int, place: string, added_by?: ?string}
 * @phpstan-type StoredBookingRequestChanges array{related_departments?: list<string>, travel_date?: string, departure_time?: string, return_time?: ?string, origin?: string, destination?: string, passengers?: int, purpose?: string, notes?: ?string, stops?: list<StoredBookingStop>, stop_completions?: list<?string>, status?: string, vehicle?: ?string, driver?: ?string, status_note?: ?string, approver_name?: ?string, decided_at?: ?string, trip_progress?: ?string, trip_log?: list<StoredTripLogEntry>, schedule_review?: ?string, review_log?: list<StoredReviewLogEntry>}
 * @phpstan-type StoredBookingRequest array{id: string, parent_id?: ?string, requester_id: ?int, requester_name: string, requester_department: ?string, related_departments?: list<string>, requester_phone?: ?string, preferred_driver?: ?string, booking_date?: ?string, travel_date: string, departure_time: string, return_time: ?string, origin: string, destination: string, passengers: int, purpose: string, notes: ?string, stops?: list<StoredBookingStop>, stop_completions?: list<?string>, status: string, vehicle: ?string, driver: ?string, status_note: ?string, approver_name: ?string, decided_at: ?string, trip_progress: ?string, trip_log: list<StoredTripLogEntry>, schedule_review: ?string, review_log: list<StoredReviewLogEntry>, created_at: string, updated_at: string}
 */
class SessionBookingRequestStore implements BookingRequestStore
{
    public const string SESSION_KEY = 'bookings.records';

    public const string SEQUENCE_KEY = 'bookings.record_sequence';

    public function __construct(
        protected Session $session,
        protected Guard $auth,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function all(): array
    {
        $requests = array_map(
            fn (array $record): array => $this->hydrate($record),
            array_values($this->records()),
        );

        usort($requests, fn (array $first, array $second): int => strcmp($second['created_at'], $first['created_at']));

        return $requests;
    }

    /**
     * {@inheritDoc}
     */
    public function forRequester(User $requester): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (array $bookingRequest): bool => $bookingRequest['requester_id'] === $requester->id,
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function forDepartment(string $department): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (array $bookingRequest): bool => $bookingRequest['requester_department'] === $department
                || in_array($department, $bookingRequest['related_departments'], true),
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function forDriver(string $driverName): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (array $bookingRequest): bool => $bookingRequest['driver'] === $driverName
                && $bookingRequest['schedule_review'] === ScheduleReviewStatus::Approved
                && in_array($bookingRequest['status'], [BookingStatus::Approved, BookingStatus::Completed, BookingStatus::Cancelled], true),
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function forScheduleReview(): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (array $bookingRequest): bool => $bookingRequest['schedule_review'] !== null,
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function activeSchedules(ScheduleReviewStatus $status): array
    {
        return array_values(array_filter(
            $this->forScheduleReview(),
            fn (array $bookingRequest): bool => $bookingRequest['status'] === BookingStatus::Approved
                && $bookingRequest['schedule_review'] === $status,
        ));
    }

    /**
     * {@inheritDoc}
     */
    public function submitSchedule(string $id, User $submittedBy, ?string $note = null): array
    {
        return $this->changeScheduleReview($id, ScheduleReviewStatus::PendingReview, $note, $submittedBy->name);
    }

    /**
     * {@inheritDoc}
     */
    public function approveSchedule(string $id, User $reviewer, ?string $note = null): array
    {
        return $this->changeScheduleReview($id, ScheduleReviewStatus::Approved, $note, $reviewer->name);
    }

    /**
     * {@inheritDoc}
     */
    public function requestScheduleChanges(string $id, User $reviewer, string $comment): array
    {
        return $this->changeScheduleReview($id, ScheduleReviewStatus::ChangesRequested, $comment, $reviewer->name);
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?array
    {
        $record = $this->records()[$id] ?? null;

        return $record === null ? null : $this->hydrate($record);
    }

    /**
     * {@inheritDoc}
     */
    public function create(array $attributes, User $requester): array
    {
        $records = $this->records();
        $now = Date::now()->toIso8601String();
        $id = $this->nextIdentifier();

        $records[$id] = [
            ...$this->onlyTripDetails($attributes),
            'stops' => $this->onlyStops($attributes['stops'] ?? []),
            'id' => $id,
            'requester_id' => $requester->id,
            'requester_name' => filled($attributes['requester_name'] ?? null) ? $attributes['requester_name'] : $requester->name,
            'requester_department' => $attributes['requester_department'] ?? null,
            'related_departments' => $this->onlyRelatedDepartments($attributes['related_departments'] ?? [], $attributes['requester_department'] ?? null),
            'requester_phone' => $attributes['requester_phone'] ?? null,
            'preferred_driver' => $attributes['preferred_driver'] ?? null,
            'booking_date' => $attributes['booking_date'] ?? null,
            'status' => BookingStatus::Pending->value,
            'vehicle' => null,
            'driver' => null,
            'status_note' => null,
            'approver_name' => null,
            'decided_at' => null,
            'trip_progress' => null,
            'trip_log' => [],
            'schedule_review' => null,
            'review_log' => [],
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->persist($records);

        return $this->hydrate($records[$id]);
    }

    /**
     * {@inheritDoc}
     */
    public function update(string $id, array $attributes): array
    {
        $changes = $this->onlyTripDetails($attributes);

        if (array_key_exists('related_departments', $attributes)) {
            $changes['related_departments'] = $this->onlyRelatedDepartments($attributes['related_departments'], $this->storedOrFail($id)['requester_department']);
        }

        // An edit without mission rows (e.g. the booker's edit modal) keeps the stored rows
        // and mirrors the edited purpose / destination into the first one.
        if (! array_key_exists('stops', $changes)) {
            $stops = $this->storedOrFail($id)['stops'] ?? [];

            if ($stops !== []) {
                $stops[0]['detail'] = $changes['purpose'];
                $stops[0]['place'] = $changes['destination'];
                $changes['stops'] = $stops;
            }
        }

        return $this->modify($id, $changes);
    }

    /**
     * {@inheritDoc}
     */
    public function assign(string $id, User $assignedBy, string $vehicle, string $driver, string $departureTime, ?string $returnTime, ?string $note = null): array
    {
        $current = $this->storedOrFail($id);

        // A request the approver already approved (with no vehicle yet) keeps their name and decision time.
        $keepsApproverDecision = $current['status'] === BookingStatus::Approved->value
            && $current['vehicle'] === null
            && $current['approver_name'] !== null;

        return $this->modify($id, [
            'status' => BookingStatus::Approved->value,
            'vehicle' => $vehicle,
            'driver' => $driver,
            'departure_time' => $departureTime,
            'return_time' => $returnTime ?: null,
            'status_note' => $note,
            'approver_name' => $keepsApproverDecision ? $current['approver_name'] : $assignedBy->name,
            'decided_at' => $keepsApproverDecision ? $current['decided_at'] : Date::now()->toIso8601String(),
            ...$this->assignmentProgress($id, $driver, $vehicle, $assignedBy),
            ...$this->assignmentReview($id, $vehicle, $driver, $departureTime, $returnTime ?: null, $assignedBy),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function correctTrip(string $id, array $changes, User $changedBy): array
    {
        $current = $this->storedOrFail($id);
        $changes = array_intersect_key($changes, array_flip(['vehicle', 'driver', 'departure_time', 'return_time', 'requester_department', 'requester_name']));

        $vehicle = $changes['vehicle'] ?? (string) $current['vehicle'];
        $driver = $changes['driver'] ?? (string) $current['driver'];
        $departureTime = $changes['departure_time'] ?? $current['departure_time'];
        $returnTime = array_key_exists('return_time', $changes) ? ($changes['return_time'] ?: null) : $current['return_time'];

        if (array_key_exists('return_time', $changes)) {
            $changes['return_time'] = $returnTime;
        }

        $isUnderWay = $current['status'] === BookingStatus::Approved->value;

        return $this->modify($id, [
            ...$changes,
            ...($isUnderWay && $current['vehicle'] !== null ? $this->assignmentProgress($id, $driver, $vehicle, $changedBy) : []),
            ...($current['vehicle'] !== null ? $this->assignmentReview($id, $vehicle, $driver, $departureTime, $returnTime, $changedBy) : []),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function approveRequest(string $id, User $approver, ?string $note = null): array
    {
        return $this->modify($id, [
            'status' => BookingStatus::Approved->value,
            'status_note' => $note,
            'approver_name' => $approver->name,
            'decided_at' => Date::now()->toIso8601String(),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function approve(string $id, User $approver, string $vehicle, string $driver, ?string $note = null): array
    {
        $current = $this->storedOrFail($id);

        return $this->modify($id, [
            ...$this->assignmentReview($id, $vehicle, $driver, $current['departure_time'], $current['return_time'], $approver),
            'status' => BookingStatus::Approved->value,
            'vehicle' => $vehicle,
            'driver' => $driver,
            'status_note' => $note,
            'approver_name' => $approver->name,
            'decided_at' => Date::now()->toIso8601String(),
            ...$this->assignmentProgress($id, $driver, $vehicle, $approver),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function complete(string $id): array
    {
        return $this->modify($id, [
            'status' => BookingStatus::Completed->value,
            'trip_progress' => TripProgress::Delivered->value,
            'trip_log' => $this->appendLog($id, 'progress', TripProgress::Delivered, null, __('Closed by an administrator.'), null),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function reject(string $id, User $approver, string $reason): array
    {
        return $this->modify($id, [
            'status' => BookingStatus::Rejected->value,
            'status_note' => $reason,
            'approver_name' => $approver->name,
            'decided_at' => Date::now()->toIso8601String(),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function cancel(string $id, ?string $reason = null): array
    {
        return $this->modify($id, [
            'status' => BookingStatus::Cancelled->value,
            'status_note' => $reason,
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function advanceTrip(string $id, TripProgress $progress, ?string $note, string $by): array
    {
        return $this->modify($id, [
            'trip_progress' => $progress->value,
            'trip_log' => $this->appendLog($id, 'progress', $progress, null, $note, $by),
            ...($progress === TripProgress::Delivered ? ['status' => BookingStatus::Completed->value] : []),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function completeStop(string $id, int $index, string $by): array
    {
        $record = $this->storedOrFail($id);
        $completions = $this->stopCompletionsWith($record, $index, Date::now()->toIso8601String());

        return $this->modify($id, [
            'stop_completions' => $completions,
            'trip_log' => $this->appendLog($id, 'note', null, null, __('Destination :number done: :place', ['number' => $index + 1, 'place' => $this->stopPlaceOf($record, $index)]), $by),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function undoStop(string $id, int $index, string $by): array
    {
        $record = $this->storedOrFail($id);
        $completions = $this->stopCompletionsWith($record, $index, null);

        return $this->modify($id, [
            'stop_completions' => $completions,
            'trip_log' => $this->appendLog($id, 'note', null, null, __('Destination :number marked not done: :place', ['number' => $index + 1, 'place' => $this->stopPlaceOf($record, $index)]), $by),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function splitStops(string $id, array $indexes): array
    {
        $record = $this->storedOrFail($id);
        $stops = $record['stops'] ?? [];
        $indexes = array_values(array_unique($indexes));
        sort($indexes);

        if ($record['status'] !== BookingStatus::Approved->value || $record['vehicle'] !== null) {
            throw new InvalidArgumentException("Booking request [{$id}] is not waiting for a vehicle.");
        }

        if ($indexes === [] || array_diff($indexes, array_keys($stops === [] ? [0 => null] : $stops)) !== []) {
            throw new InvalidArgumentException("Booking request [{$id}] has no such stops.");
        }

        if ($stops === [] || count($indexes) === count($stops)) {
            return $this->hydrate($record);
        }

        $chosen = array_values(array_intersect_key($stops, array_flip($indexes)));
        $remaining = array_values(array_diff_key($stops, array_flip($indexes)));
        $partId = $this->nextPartIdentifier($record['parent_id'] ?? $record['id']);
        $now = Date::now()->toIso8601String();

        $records = $this->records();
        $records[$id] = [...$record, ...$this->stopSummary($remaining, $record['departure_time']), 'updated_at' => $now];
        $records[$partId] = [
            ...$record,
            ...$this->stopSummary($chosen, $record['departure_time']),
            'id' => $partId,
            'parent_id' => $record['parent_id'] ?? $record['id'],
            'stop_completions' => [],
            'trip_log' => [],
            'review_log' => [],
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->persist($records);

        return $this->hydrate($records[$partId]);
    }

    /**
     * {@inheritDoc}
     */
    public function addStop(string $id, array $stop, User $addedBy): array
    {
        $record = $this->storedOrFail($id);
        $stops = [...$this->stopsOrImplicitStop($record), [
            'detail' => $stop['detail'],
            'time' => $stop['time'] ?: null,
            'passengers' => (int) $stop['passengers'],
            'place' => $stop['place'],
            'added_by' => $addedBy->name,
        ]];

        return $this->modify($id, [
            ...$this->stopSummary($stops, $record['departure_time']),
            'departure_time' => $record['departure_time'],
            'stop_completions' => [],
            ...$this->reviewAfterStopChange($id, $addedBy),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function insertStop(string $id, int $afterIndex, array $stop, User $addedBy): array
    {
        $record = $this->storedOrFail($id);
        $stops = $this->stopsOrImplicitStop($record);
        $position = max(0, min(count($stops), $afterIndex + 1));

        array_splice($stops, $position, 0, [[
            'detail' => $stop['detail'],
            'time' => $stop['time'] ?: null,
            'passengers' => max(1, (int) $stop['passengers']),
            'place' => $stop['place'],
            'added_by' => $addedBy->name,
        ]]);

        return $this->modify($id, [
            ...$this->stopSummary($stops, $record['departure_time']),
            'departure_time' => $record['departure_time'],
            'stop_completions' => [],
            ...$this->reviewAfterStopChange($id, $addedBy),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function updateStop(string $id, int $index, array $stop, User $changedBy): array
    {
        $record = $this->storedOrFail($id);
        $stops = $this->stopsOrImplicitStop($record);

        if (! array_key_exists($index, $stops)) {
            throw new InvalidArgumentException("Trip [{$id}] has no stop {$index}.");
        }

        $stops[$index] = [
            ...$stops[$index],
            'detail' => $stop['detail'],
            'time' => $stop['time'] ?: null,
            'passengers' => max(1, (int) $stop['passengers']),
            'place' => $stop['place'],
        ];

        return $this->modify($id, [
            ...$this->stopSummary($stops, $record['departure_time']),
            'departure_time' => $record['departure_time'],
            ...$this->reviewAfterStopChange($id, $changedBy),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function changeTravelDate(string $id, string $travelDate, User $changedBy): array
    {
        $record = $this->storedOrFail($id);

        if ($record['status'] !== BookingStatus::Approved->value || ! in_array($record['trip_progress'], [null, TripProgress::Assigned->value], true)) {
            throw new InvalidArgumentException("Trip [{$id}] can no longer change its date.");
        }

        return $this->modify($id, [
            'travel_date' => $travelDate,
            'trip_log' => $this->appendLog($id, 'note', null, null, __('Travel date moved from :from to :to', ['from' => $record['travel_date'], 'to' => $travelDate]), $changedBy->name),
            ...$this->reviewAfterStopChange($id, $changedBy),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function removeStop(string $id, int $index, User $removedBy): array
    {
        $record = $this->storedOrFail($id);
        $stops = $this->stopsOrImplicitStop($record);

        if (count($stops) < 2 || ! array_key_exists($index, $stops)) {
            throw new InvalidArgumentException("Trip [{$id}] cannot lose stop {$index}.");
        }

        $removed = $stops[$index];
        unset($stops[$index]);
        $stops = array_values($stops);

        $trip = $this->modify($id, [
            ...$this->stopSummary($stops, $record['departure_time']),
            'departure_time' => $record['departure_time'],
            'stop_completions' => [],
            ...$this->reviewAfterStopChange($id, $removedBy),
        ]);

        if (filled($removed['added_by'] ?? null)) {
            return $trip;
        }

        $records = $this->records();
        $partId = $this->nextPartIdentifier($record['parent_id'] ?? $record['id']);
        $now = Date::now()->toIso8601String();

        $records[$partId] = [
            ...$records[$id],
            ...$this->stopSummary([$removed], $record['departure_time']),
            'id' => $partId,
            'parent_id' => $record['parent_id'] ?? $record['id'],
            'vehicle' => null,
            'driver' => null,
            'stop_completions' => [],
            'trip_progress' => null,
            'trip_log' => [],
            'schedule_review' => null,
            'review_log' => [],
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->persist($records);

        return $trip;
    }

    /**
     * {@inheritDoc}
     */
    public function unassign(string $id, User $removedBy): array
    {
        $record = $this->storedOrFail($id);

        if ($record['status'] !== BookingStatus::Approved->value) {
            throw new InvalidArgumentException("Booking request [{$id}] is not an approved trip.");
        }

        return $this->modify($id, [
            'vehicle' => null,
            'driver' => null,
            'trip_progress' => null,
            'stop_completions' => [],
            'schedule_review' => null,
            'trip_log' => $this->appendLog($id, 'note', null, null, __('Taken off the vehicle schedule: :vehicle', ['vehicle' => (string) $record['vehicle']]), $removedBy->name),
        ]);
    }

    /**
     * The stored stops, or the single destination of a request without mission rows as one stop.
     *
     * @param  StoredBookingRequest  $record
     * @return list<StoredBookingStop>
     */
    protected function stopsOrImplicitStop(array $record): array
    {
        return ($record['stops'] ?? []) !== []
            ? $record['stops']
            : [['detail' => $record['purpose'], 'time' => $record['departure_time'], 'passengers' => $record['passengers'], 'place' => $record['destination']]];
    }

    /**
     * A schedule already sent for review or approved goes back to draft when its stops change.
     *
     * @return array{schedule_review?: string, review_log?: list<StoredReviewLogEntry>}
     */
    protected function reviewAfterStopChange(string $id, User $changedBy): array
    {
        $review = ScheduleReviewStatus::tryFrom((string) $this->storedOrFail($id)['schedule_review']);

        if (! in_array($review, [ScheduleReviewStatus::PendingReview, ScheduleReviewStatus::Approved], true)) {
            return [];
        }

        return [
            'schedule_review' => ScheduleReviewStatus::Draft->value,
            'review_log' => $this->appendReviewLog($id, ScheduleReviewStatus::Draft, __('The stops changed. Send the schedule for review again.'), $changedBy->name),
        ];
    }

    /**
     * The stops of a request (or part) with the single-trip fields mirrored from them:
     * the first stop's place and detail, the largest head count, and the first stop's time.
     *
     * @param  list<StoredBookingStop>  $stops
     * @return array{stops: list<StoredBookingStop>, destination: string, purpose: string, passengers: int, departure_time: string}
     */
    protected function stopSummary(array $stops, string $fallbackDepartureTime): array
    {
        if ($stops === []) {
            throw new InvalidArgumentException('A request or part needs at least one stop.');
        }

        return [
            'stops' => $stops,
            'destination' => $stops[0]['place'],
            'purpose' => $stops[0]['detail'],
            'passengers' => max(array_column($stops, 'passengers')),
            'departure_time' => $stops[0]['time'] ?? $fallbackDepartureTime,
        ];
    }

    /**
     * The next free part reference of a request, e.g. BK-0005-2.
     */
    protected function nextPartIdentifier(string $rootId): string
    {
        $records = $this->records();
        $number = 2;

        while (isset($records["{$rootId}-{$number}"])) {
            $number++;
        }

        return "{$rootId}-{$number}";
    }

    /**
     * The completion time of every destination (one entry per stop; a trip without stops has one),
     * with the destination at $index set to $doneAt.
     *
     * @param  StoredBookingRequest  $record
     * @return list<?string>
     */
    protected function stopCompletionsWith(array $record, int $index, ?string $doneAt): array
    {
        $stopCount = max(1, count($record['stops'] ?? []));

        if ($index < 0 || $index >= $stopCount) {
            throw new InvalidArgumentException("Trip [{$record['id']}] has no destination {$index}.");
        }

        $current = array_slice(array_pad($record['stop_completions'] ?? [], $stopCount, null), 0, $stopCount);

        return array_map(
            fn (?string $time, int $position): ?string => $position === $index ? $doneAt : $time,
            $current,
            array_keys($current),
        );
    }

    /**
     * @param  StoredBookingRequest  $record
     */
    protected function stopPlaceOf(array $record, int $index): string
    {
        return $record['stops'][$index]['place'] ?? $record['destination'];
    }

    /**
     * {@inheritDoc}
     */
    public function addTripNote(string $id, ?TripIssue $issue, string $note, string $by): array
    {
        return $this->modify($id, [
            'trip_log' => $this->appendLog($id, $issue === null ? 'note' : 'issue', null, $issue, $note, $by),
        ]);
    }

    /**
     * Reset the trip to "waiting for driver" when the driver changes (or is first assigned).
     *
     * @return array{trip_progress?: string, trip_log?: list<StoredTripLogEntry>}
     */
    protected function assignmentProgress(string $id, string $driver, string $vehicle, User $assignedBy): array
    {
        $current = $this->storedOrFail($id);

        if ($current['driver'] === $driver && $current['trip_progress'] !== null) {
            return [];
        }

        return [
            'trip_progress' => TripProgress::Assigned->value,
            'trip_log' => $this->appendLog($id, 'progress', TripProgress::Assigned, null, $driver.' · '.$vehicle, $assignedBy->name),
        ];
    }

    /**
     * The schedule review state after a vehicle, driver or times are (re)assigned.
     *
     * A first assignment starts as a draft. Changing a schedule that is waiting
     * for review or already approved sends it back to draft so it must be
     * reviewed again; a schedule returned for changes stays returned until resent.
     *
     * @return array{schedule_review?: string, review_log?: list<StoredReviewLogEntry>}
     */
    protected function assignmentReview(string $id, string $vehicle, string $driver, string $departureTime, ?string $returnTime, User $assignedBy): array
    {
        $current = $this->storedOrFail($id);
        $review = ScheduleReviewStatus::tryFrom((string) $current['schedule_review']);

        if ($review === null) {
            return ['schedule_review' => ScheduleReviewStatus::Draft->value];
        }

        $hasChanged = [$current['vehicle'], $current['driver'], $current['departure_time'], $current['return_time']]
            !== [$vehicle, $driver, $departureTime, $returnTime];

        if (! $hasChanged || ! in_array($review, [ScheduleReviewStatus::PendingReview, ScheduleReviewStatus::Approved], true)) {
            return [];
        }

        return [
            'schedule_review' => ScheduleReviewStatus::Draft->value,
            'review_log' => $this->appendReviewLog($id, ScheduleReviewStatus::Draft, __('The vehicle, driver or times changed. Send the schedule for review again.'), $assignedBy->name),
        ];
    }

    /**
     * Move a schedule to a new review status and log who did it.
     *
     * @return BookingRequest
     */
    protected function changeScheduleReview(string $id, ScheduleReviewStatus $status, ?string $note, string $by): array
    {
        return $this->modify($id, [
            'schedule_review' => $status->value,
            'review_log' => $this->appendReviewLog($id, $status, $note, $by),
        ]);
    }

    /**
     * Return the record's schedule review log with one more entry.
     *
     * @return list<StoredReviewLogEntry>
     */
    protected function appendReviewLog(string $id, ScheduleReviewStatus $status, ?string $note, ?string $by): array
    {
        return [...$this->storedOrFail($id)['review_log'], [
            'at' => Date::now()->toIso8601String(),
            'status' => $status->value,
            'note' => filled($note) ? $note : null,
            'by' => $by,
        ]];
    }

    /**
     * Return the record's trip log with one more entry.
     *
     * @param  'progress'|'issue'|'note'  $kind
     * @return list<StoredTripLogEntry>
     */
    protected function appendLog(string $id, string $kind, ?TripProgress $progress, ?TripIssue $issue, ?string $note, ?string $by): array
    {
        return [...$this->storedOrFail($id)['trip_log'], [
            'at' => Date::now()->toIso8601String(),
            'kind' => $kind,
            'progress' => $progress?->value,
            'issue' => $issue?->value,
            'note' => filled($note) ? $note : null,
            'by' => $by,
        ]];
    }

    /**
     * Merge changes into a stored record and save it.
     *
     * @param  StoredBookingRequestChanges  $changes
     * @return BookingRequest
     */
    protected function modify(string $id, array $changes): array
    {
        $records = $this->records();

        $record = [
            ...$this->storedOrFail($id),
            ...$changes,
            'updated_at' => Date::now()->toIso8601String(),
        ];

        $records[$id] = $record;

        $this->persist($records);

        return $this->hydrate($record);
    }

    /**
     * @return StoredBookingRequest
     */
    protected function storedOrFail(string $id): array
    {
        return $this->records()[$id] ?? throw new InvalidArgumentException("Booking request [{$id}] does not exist.");
    }

    /**
     * Get the raw records from the session, seeding sample data on first use.
     *
     * @return array<string, StoredBookingRequest>
     */
    protected function records(): array
    {
        if (! $this->session->has(self::SESSION_KEY)) {
            $samples = $this->sampleRecords();

            $this->persist($samples);
            $this->session->put(self::SEQUENCE_KEY, count($samples));
        }

        return $this->session->get(self::SESSION_KEY, []);
    }

    /**
     * Save the raw records to the session.
     *
     * @param  array<string, StoredBookingRequest>  $records
     */
    protected function persist(array $records): void
    {
        $this->session->put(self::SESSION_KEY, $records);
    }

    /**
     * Generate the next booking reference, e.g. BK-0009.
     */
    protected function nextIdentifier(): string
    {
        $sequence = (int) $this->session->get(self::SEQUENCE_KEY, 0) + 1;

        $this->session->put(self::SEQUENCE_KEY, $sequence);

        return sprintf('BK-%04d', $sequence);
    }

    /**
     * Keep only the fields the booker is allowed to set.
     *
     * @param  BookingRequestAttributes  $attributes
     * @return BookingRequestAttributes
     */
    protected function onlyTripDetails(array $attributes): array
    {
        return [
            'travel_date' => $attributes['travel_date'],
            'departure_time' => $attributes['departure_time'],
            'return_time' => $attributes['return_time'] ?: null,
            'origin' => $attributes['origin'],
            'destination' => $attributes['destination'],
            'passengers' => (int) $attributes['passengers'],
            'purpose' => $attributes['purpose'],
            'notes' => $attributes['notes'] ?: null,
            ...(array_key_exists('stops', $attributes) ? ['stops' => $this->onlyStops($attributes['stops'])] : []),
        ];
    }

    /**
     * The distinct related departments, leaving out the requester's own department.
     *
     * @param  list<string>  $departments
     * @return list<string>
     */
    protected function onlyRelatedDepartments(array $departments, ?string $requesterDepartment): array
    {
        return array_values(array_unique(array_filter(
            array_map(trim(...), $departments),
            fn (string $department): bool => $department !== '' && $department !== $requesterDepartment,
        )));
    }

    /**
     * Keep only the mission row fields.
     *
     * @param  list<BookingStop>  $stops
     * @return list<BookingStop>
     */
    protected function onlyStops(array $stops): array
    {
        return array_map(fn (array $stop): array => [
            'detail' => $stop['detail'],
            'time' => $stop['time'] ?: null,
            'passengers' => (int) $stop['passengers'],
            'place' => $stop['place'],
        ], $stops);
    }

    /**
     * Convert a raw session record into a booking request.
     *
     * @param  StoredBookingRequest  $record
     * @return BookingRequest
     */
    protected function hydrate(array $record): array
    {
        return [
            'id' => $record['id'],
            'parent_id' => $record['parent_id'] ?? null,
            'requester_id' => $record['requester_id'],
            'requester_name' => $record['requester_name'],
            'requester_department' => $record['requester_department'],
            'related_departments' => $record['related_departments'] ?? [],
            'requester_phone' => $record['requester_phone'] ?? null,
            'preferred_driver' => $record['preferred_driver'] ?? null,
            'booking_date' => $record['booking_date'] ?? null,
            'travel_date' => $record['travel_date'],
            'departure_time' => $record['departure_time'],
            'return_time' => $record['return_time'],
            'origin' => $record['origin'],
            'destination' => $record['destination'],
            'passengers' => $record['passengers'],
            'purpose' => $record['purpose'],
            'notes' => $record['notes'],
            'stops' => $record['stops'] ?? [],
            'stop_completions' => $record['stop_completions'] ?? [],
            'status' => BookingStatus::from($record['status']),
            'vehicle' => $record['vehicle'],
            'driver' => $record['driver'],
            'status_note' => $record['status_note'],
            'approver_name' => $record['approver_name'],
            'decided_at' => $record['decided_at'],
            'trip_progress' => $record['trip_progress'] === null ? null : TripProgress::from($record['trip_progress']),
            'trip_log' => array_map(fn (array $entry): array => [
                'at' => $entry['at'],
                'kind' => $entry['kind'],
                'progress' => $entry['progress'] === null ? null : TripProgress::from($entry['progress']),
                'issue' => $entry['issue'] === null ? null : TripIssue::from($entry['issue']),
                'note' => $entry['note'],
                'by' => $entry['by'],
            ], $record['trip_log']),
            'schedule_review' => $record['schedule_review'] === null ? null : ScheduleReviewStatus::from($record['schedule_review']),
            'review_log' => array_map(fn (array $entry): array => [
                'at' => $entry['at'],
                'status' => ScheduleReviewStatus::from($entry['status']),
                'note' => $entry['note'],
                'by' => $entry['by'],
            ], $record['review_log']),
            'created_at' => $record['created_at'],
            'updated_at' => $record['updated_at'],
        ];
    }

    /**
     * Sample requests so every page shows each status on first visit.
     *
     * @return array<string, StoredBookingRequest>
     */
    protected function sampleRecords(): array
    {
        $today = Date::today();
        $user = $this->auth->user();
        $myDepartment = $user instanceof User ? app(StaffDirectory::class)->departmentOf($user) : null;
        $mine = [
            'id' => $user instanceof User ? $user->id : null,
            'name' => $user instanceof User ? $user->name : 'ผู้ใช้ตัวอย่าง',
            'department' => $myDepartment,
        ];
        $somying = ['id' => null, 'name' => 'สมหญิง รักงาน', 'department' => 'ฝ่ายขาย'];
        $wichai = ['id' => null, 'name' => 'วิชัย มั่นคง', 'department' => 'ฝ่ายวิศวกรรม'];
        $napa = ['id' => null, 'name' => 'นภา ศรีสุข', 'department' => 'ฝ่ายบุคคล'];
        $piya = ['id' => null, 'name' => 'ปิยะ ทองคำ', 'department' => 'ฝ่ายจัดซื้อ'];
        $manager = 'มานพ ผู้จัดการ';
        $approved = ScheduleReviewStatus::Approved;

        $samples = [
            $this->sampleRecord('BK-0001', $mine, $today->subDays(6), '08:30', '16:00', 'ท่าอากาศยานสุวรรณภูมิ', 3, 'รับคู่ค้าที่มาเยี่ยมชมบริษัท', null, BookingStatus::Completed, 9, 'Toyota Fortuner · กข 1234', 'ประเสริฐ วงศ์ดี', $manager, progress: TripProgress::Delivered, review: $approved),
            $this->sampleRecord('BK-0002', $mine, $today->addDays(2), '09:00', '12:30', 'สาขาบางนา', 2, 'ตรวจสอบสาขาประจำไตรมาส', 'ขอนำโปรเจกเตอร์ไปด้วย', BookingStatus::Approved, 3, 'Honda City · ขค 5678', 'สมชาย ใจดี', $manager, progress: TripProgress::Accepted, review: $approved),
            $this->sampleRecord('BK-0003', $mine, $today->addDays(4), '13:00', null, 'โรงงานชลบุรี', 5, 'ตรวจหน้างานร่วมกับฝ่ายวิศวกรรม', null, BookingStatus::Rejected, 2, approverName: $manager, statusNote: 'ไม่มีรถตู้ว่างในวันดังกล่าว', relatedDepartments: ['ฝ่ายวิศวกรรม']),
            $this->sampleRecord('BK-0004', $mine, $today->addDays(7), '07:15', '18:00', 'คลังสินค้าอยุธยา', 4, 'ตรวจนับสต็อกสินค้า', 'ออกเดินทางเช้าเพื่อเลี่ยงรถติด', BookingStatus::Pending, 1),
            $this->sampleRecord('BK-0005', $somying, $today->addDay(), '10:00', '15:30', 'ศูนย์ประชุมสิริกิติ์', 6, 'ออกบูธงานแสดงสินค้า', 'มีอุปกรณ์บูธ 3 กล่อง', BookingStatus::Pending, 1, stops: [
                ['detail' => 'ออกบูธงานแสดงสินค้า', 'time' => '10:00', 'passengers' => 6, 'place' => 'ศูนย์ประชุมสิริกิติ์'],
                ['detail' => 'รับอุปกรณ์บูธเพิ่มเติม', 'time' => '13:30', 'passengers' => 2, 'place' => 'บจก. ไทยเอ็กซ์โป (บางนา)'],
            ]),
            $this->sampleRecord('BK-0006', $wichai, $today->addDays(3), '06:00', '19:00', 'โรงงานระยอง', 3, 'ซ่อมบำรุงเครื่องจักร', null, BookingStatus::Pending, 0, relatedDepartments: $myDepartment === null ? [] : [$myDepartment]),
            $this->sampleRecord('BK-0007', $napa, $today->subDays(3), '13:30', '16:30', 'มหาวิทยาลัยเกษตรศาสตร์', 2, 'งานรับสมัครนักศึกษาฝึกงาน', null, BookingStatus::Completed, 8, 'Honda City · ขค 5678', 'สมชาย ใจดี', $manager, progress: TripProgress::Delivered, review: $approved),
            $this->sampleRecord('BK-0008', $somying, $today, '13:00', '16:00', 'บจก. สยามพาณิชย์ (สีลม)', 3, 'นำเสนอสินค้าให้ลูกค้า', 'รับที่ล็อบบี้ชั้น 1', BookingStatus::Approved, 1, 'Toyota Fortuner · กข 1234', 'สมชาย ใจดี', $manager, progress: TripProgress::Assigned, review: $approved),
            $this->sampleRecord('BK-0009', $napa, $today->addDay(), '08:00', '12:00', 'โรงแรมเซ็นทารา แกรนด์ (ลาดพร้าว)', 8, 'อบรมพนักงานใหม่นอกสถานที่', null, BookingStatus::Approved, 2, 'Toyota Commuter · ฮข 4821', 'อนุชา แก้วมณี', $manager, progress: TripProgress::Assigned, review: ScheduleReviewStatus::PendingReview),
            $this->sampleRecord('BK-0010', $piya, $today->addDays(5), '09:30', '15:00', 'นิคมอุตสาหกรรมอมตะนคร', 7, 'ตรวจรับวัตถุดิบจากซัพพลายเออร์', null, BookingStatus::Approved, 2, 'Hyundai H-1 · งจ 9012', 'ประเสริฐ วงศ์ดี', $manager, progress: TripProgress::Assigned, review: ScheduleReviewStatus::ChangesRequested),
        ];

        return array_column($samples, null, 'id');
    }

    /**
     * Build one sample record. Every sample starts from head office.
     *
     * @param  array{id: ?int, name: string, department: ?string}  $requester
     * @param  list<string>  $relatedDepartments
     * @param  list<StoredBookingStop>  $stops
     * @return StoredBookingRequest
     */
    protected function sampleRecord(
        string $id,
        array $requester,
        CarbonInterface $travelDate,
        string $departureTime,
        ?string $returnTime,
        string $destination,
        int $passengers,
        string $purpose,
        ?string $notes,
        BookingStatus $status,
        int $createdDaysAgo,
        ?string $vehicle = null,
        ?string $driver = null,
        ?string $approverName = null,
        ?string $statusNote = null,
        ?TripProgress $progress = null,
        ?ScheduleReviewStatus $review = null,
        array $relatedDepartments = [],
        array $stops = [],
    ): array {
        $createdAt = Date::now()->subDays($createdDaysAgo)->toIso8601String();

        return [
            'id' => $id,
            'requester_id' => $requester['id'],
            'requester_name' => $requester['name'],
            'requester_department' => $requester['department'],
            'related_departments' => $this->onlyRelatedDepartments($relatedDepartments, $requester['department']),
            'travel_date' => $travelDate->toDateString(),
            'departure_time' => $departureTime,
            'return_time' => $returnTime,
            'origin' => 'สำนักงานใหญ่',
            'destination' => $destination,
            'passengers' => $passengers,
            'purpose' => $purpose,
            'notes' => $notes,
            'stops' => $stops,
            'status' => $status->value,
            'vehicle' => $vehicle,
            'driver' => $driver,
            'status_note' => $statusNote,
            'approver_name' => $approverName,
            'decided_at' => $approverName === null ? null : $createdAt,
            'trip_progress' => $progress?->value,
            'trip_log' => $progress === null ? [] : $this->sampleTripLog($progress, $createdAt, $approverName, $driver),
            'schedule_review' => $review?->value,
            'review_log' => $review === null ? [] : $this->sampleReviewLog($review, $createdAt),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ];
    }

    /**
     * A believable log of every step up to the sample's current progress.
     *
     * @return list<StoredTripLogEntry>
     */
    protected function sampleTripLog(TripProgress $progress, string $assignedAt, ?string $approverName, ?string $driver): array
    {
        $log = [];
        $step = TripProgress::Assigned;

        while ($step !== null) {
            $log[] = [
                'at' => $assignedAt,
                'kind' => 'progress',
                'progress' => $step->value,
                'issue' => null,
                'note' => null,
                'by' => $step === TripProgress::Assigned ? $approverName : $driver,
            ];

            $step = $step === $progress ? null : $step->next();
        }

        return $log;
    }

    /**
     * A believable schedule review history that ends in the sample's review status.
     *
     * The names match the sample admin officer and Head of Admin in config('booking.staff').
     *
     * @return list<StoredReviewLogEntry>
     */
    protected function sampleReviewLog(ScheduleReviewStatus $review, string $at): array
    {
        $entry = fn (ScheduleReviewStatus $status, string $by, ?string $note = null): array => [
            'at' => $at,
            'status' => $status->value,
            'note' => $note,
            'by' => $by,
        ];

        $submitted = $entry(ScheduleReviewStatus::PendingReview, 'อรทัย จัดรถ');

        return match ($review) {
            ScheduleReviewStatus::Draft => [],
            ScheduleReviewStatus::PendingReview => [$submitted],
            ScheduleReviewStatus::ChangesRequested => [$submitted, $entry($review, 'ศิริพร หัวหน้าแอดมิน', 'รถ Hyundai H-1 มีนัดเข้าศูนย์บริการวันนั้น กรุณาเปลี่ยนเป็น Toyota Commuter และยืนยันเวลากลับกับผู้ขออีกครั้ง')],
            ScheduleReviewStatus::Approved => [$submitted, $entry($review, 'ศิริพร หัวหน้าแอดมิน')],
        };
    }
}
