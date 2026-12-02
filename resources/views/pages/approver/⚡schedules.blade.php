<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\BookingSettingsStore;
use App\Contracts\DriverStore;
use App\Contracts\ScheduleSheetStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Enums\TripProgress;
use App\Livewire\ScheduleDispatchList;
use App\Services\BookingAssignmentChecker;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;

/**
 * Head of Admin: the daily vehicle schedule as a spreadsheet. One row per fleet vehicle;
 * picking a vehicle or driver on a row dispatches the booking request on it (same rules as
 * the admin dispatch), and the day is sent for review from here. Reviewing and confirming
 * the day happens on the approver portal (/approver, tab 1).
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 * @phpstan-import-type Vehicle from VehicleStore
 * @phpstan-import-type ScheduleSheetRow from ScheduleSheetStore
 *
 * @property-read list<array{vehicle: Vehicle, trip: BookingRequest|null}> $sheetRows
 * @property-read list<BookingRequest> $dayTrips
 * @property-read array<string, ScheduleSheetRow> $sheetNotes
 * @property-read string $dayStatus
 * @property-read list<BookingRequest> $waitingRequests
 * @property-read array<string, string> $driverCodes
 * @property-read list<array{id: string, request: BookingRequest, parts: list<BookingRequest>, lines: list<array{part_id: string, index: int, stop: array{detail: string, time: ?string, passengers: int, place: string}, vehicle: ?string, driver: ?string}>, status: string}> $bookingGroups
 * @property-read list<array{id: string, request: BookingRequest, parts: list<BookingRequest>, lines: list<array{part_id: string, index: int, stop: array{detail: string, time: ?string, passengers: int, place: string}, vehicle: ?string, driver: ?string}>, status: string}> $listedBookingGroups
 * @property-read array<string, int> $requestTabCounts
 * @property-read list<array{vehicle: Vehicle, state: string, trip_count: int, note: ?string}> $assignableVehicleStates
 * @property-read BookingRequest|null $formRequest
 * @property-read array<string, string> $vehicleDayStates
 * @property-read list<array{id: string, vehicle: Vehicle|null}> $extraRows
 * @property-read list<array{date: string, note: ?string, by: ?string}> $returnedDays
 * @property-read int $requestsNeedingAction
 * @property-read list<BookingRequest> $pickableRequests
 * @property-read array{waiting: int, day: int, all: int} $pickTabCounts
 */
new #[Title('Vehicle schedule spreadsheet')] class extends ScheduleDispatchList {
    /**
     * The day being scheduled (Y-m-d).
     */
    #[Url(as: 'date', except: '')]
    public string $scheduleDate = '';

    /**
     * "sheet" (the spreadsheet) or "requests" (requests waiting for a vehicle).
     */
    #[Url(as: 'view', except: 'sheet')]
    public string $view = 'sheet';

    /**
     * Trips whose job lines are hidden (every trip shows its job lines under its row by default).
     *
     * @var list<string>
     */
    public array $closedMissionRows = [];

    /**
     * The trip a new job line is being typed for (null: none).
     */
    public ?string $addingStopTo = null;

    /**
     * The job line being typed.
     *
     * @var array{place: string, detail: string, time: ?string, passengers: int|string|null}
     */
    public array $newStop = ['place' => '', 'detail' => '', 'time' => null, 'passengers' => 1];

    /**
     * The fleet vehicle a booker request is being placed on (null: choose in the dispatch form).
     */
    public ?string $targetVehicle = null;

    /**
     * The blank row ("Add vehicle / new row") a booker job is being pulled onto, if any.
     */
    public ?string $targetExtraRow = null;

    /**
     * Request list: status tab ("all", "waiting", "dispatched", "completed", "rejected"), travel date and search.
     */
    public string $requestTab = 'all';

    public string $requestDate = '';

    public string $requestSearch = '';

    /**
     * The request (root id) open in the "put on a vehicle" window, and the dispatched part being moved, if any.
     */
    public ?string $assigningRequestId = null;

    public ?string $movingTripId = null;

    /**
     * The trip highlighted on the sheet after "view on the schedule".
     */
    public ?string $highlightTrip = null;

    /**
     * The request (root id) open in the official form window.
     */
    public ?string $formRequestId = null;

    /**
     * The open tab of the booker request picker: "waiting", "day" or "all".
     */
    public string $pickTab = 'waiting';

    /**
     * Stops ticked in the picker, as "request id:stop index" (all from one request).
     *
     * @var list<string>
     */
    public array $pickedStops = [];

    public ?string $commentVehicleId = null;

    public string $commentText = '';

    /**
     * Only the Head of Admin may use the schedule spreadsheet.
     */
    public function boot(): void
    {
        Gate::authorize('review-vehicle-schedules');
    }

    /**
     * Open on today's schedule; ignore the old review filters (?review=...).
     */
    public function mount(): void
    {
        $this->reset('search', 'statusFilter', 'dateFrom', 'dateTo');

        if ($this->validDateOrNull($this->scheduleDate) === null) {
            $this->scheduleDate = Date::today()->toDateString();
        }

        if (! in_array($this->view, ['sheet', 'requests'], true)) {
            $this->view = 'sheet';
        }
    }

    public function showPreviousDay(): void
    {
        $this->scheduleDate = Date::parse($this->scheduleDate)->subDay()->toDateString();
        $this->forgetDay();
    }

    public function showNextDay(): void
    {
        $this->scheduleDate = Date::parse($this->scheduleDate)->addDay()->toDateString();
        $this->forgetDay();
    }

    public function showToday(): void
    {
        $this->scheduleDate = Date::today()->toDateString();
        $this->forgetDay();
    }

    /**
     * A new date was typed or picked.
     */
    public function updatedScheduleDate(): void
    {
        if ($this->validDateOrNull($this->scheduleDate) === null) {
            $this->scheduleDate = Date::today()->toDateString();
        }

        $this->forgetDay();
    }

    /**
     * Dispatched (or completed) trips on the chosen day, earliest first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function dayTrips(): array
    {
        $trips = array_values(array_filter(
            $this->bookingRequests,
            fn (array $trip): bool => $trip['travel_date'] === $this->scheduleDate
                && $trip['vehicle'] !== null
                && in_array($trip['status'], [BookingStatus::Approved, BookingStatus::Completed], true),
        ));

        usort($trips, fn (array $first, array $second): int => strcmp($first['departure_time'], $second['departure_time']));

        return $trips;
    }

    /**
     * One row per fleet vehicle; a vehicle with several trips that day gets a row per trip.
     *
     * @return list<array{vehicle: Vehicle, trip: BookingRequest|null}>
     */
    #[Computed]
    public function sheetRows(): array
    {
        $rows = [];

        foreach (app(VehicleStore::class)->all() as $vehicle) {
            $trips = array_values(array_filter($this->dayTrips, fn (array $trip): bool => $trip['vehicle'] === $vehicle['label']));

            if ($trips === []) {
                $rows[] = ['vehicle' => $vehicle, 'trip' => null];

                continue;
            }

            foreach ($trips as $trip) {
                $rows[] = ['vehicle' => $vehicle, 'trip' => $trip];
            }
        }

        return $rows;
    }

    /**
     * Blank rows added with "Add vehicle / new row" at the end of the day's sheet, with their chosen vehicle.
     *
     * @return list<array{id: string, vehicle: Vehicle|null}>
     */
    #[Computed]
    public function extraRows(): array
    {
        $fleet = collect(app(VehicleStore::class)->all())->keyBy('label');

        return array_map(fn (array $row): array => [
            'id' => $row['id'],
            'vehicle' => $row['vehicle'] === null ? null : $fleet->get($row['vehicle']),
        ], app(ScheduleSheetStore::class)->extraRows($this->scheduleDate));
    }

    /**
     * Every day whose schedule the approver returned for changes, soonest first, with their latest comment.
     *
     * @return list<array{date: string, note: ?string, by: ?string}>
     */
    #[Computed]
    public function returnedDays(): array
    {
        return collect(app(BookingRequestStore::class)->activeSchedules(ScheduleReviewStatus::ChangesRequested))
            ->groupBy('travel_date')
            ->sortKeys()
            ->map(function ($trips, string $date): array {
                $latest = $trips->flatMap(fn (array $trip): array => $trip['review_log'])
                    ->filter(fn (array $entry): bool => $entry['status'] === ScheduleReviewStatus::ChangesRequested)
                    ->sortBy('at')
                    ->last();

                return ['date' => $date, 'note' => $latest['note'] ?? null, 'by' => $latest['by'] ?? null];
            })
            ->values()
            ->all();
    }

    /**
     * Requests the admin team still has to act on: waiting for the department head, or approved without a vehicle.
     */
    #[Computed]
    public function requestsNeedingAction(): int
    {
        return count(array_filter($this->bookingRequests, fn (array $request): bool => $request['status'] === BookingStatus::Pending))
            + count($this->waitingRequests);
    }

    /**
     * Jump to a returned day's sheet to fix it.
     */
    public function openReturnedDay(string $date): void
    {
        abort_unless(in_array($date, array_column($this->returnedDays, 'date'), true), 404);

        $this->scheduleDate = $date;
        $this->view = 'sheet';
        $this->forgetDay();
    }

    /**
     * Add a blank row at the end of the sheet; numbering follows on automatically.
     */
    public function addRow(): void
    {
        app(ScheduleSheetStore::class)->addExtraRow($this->scheduleDate);

        $this->view = 'sheet';
        unset($this->extraRows);
    }

    /**
     * Choose the vehicle of a blank row.
     */
    public function setExtraRowVehicle(string $rowId, string $vehicleLabel): void
    {
        $this->extraRowOrFail($rowId);

        abort_if($vehicleLabel !== '' && ! in_array($vehicleLabel, array_column($this->assignableVehicles, 'label'), true), 404);

        app(ScheduleSheetStore::class)->setExtraRowVehicle($this->scheduleDate, $rowId, $vehicleLabel === '' ? null : $vehicleLabel);

        unset($this->extraRows);
    }

    /**
     * Remove a blank row.
     */
    public function removeExtraRow(string $rowId): void
    {
        $this->extraRowOrFail($rowId);

        app(ScheduleSheetStore::class)->removeExtraRow($this->scheduleDate, $rowId);

        unset($this->extraRows);
    }

    /**
     * Pull booker jobs onto a blank row's vehicle; the row is used up once the job is dispatched.
     */
    public function pickRequestForExtraRow(string $rowId): void
    {
        $row = $this->extraRowOrFail($rowId);

        abort_if($row['vehicle'] === null, 403);

        $this->pickRequestFor($row['vehicle']['label']);
        $this->targetExtraRow = $rowId;
    }

    /**
     * Save the vehicle, driver and times; a blank row the job was pulled onto is then used up.
     */
    public function dispatchBookingRequest(bool $sendForReview = false): void
    {
        parent::dispatchBookingRequest($sendForReview);

        if ($this->targetExtraRow !== null && $this->getErrorBag()->isEmpty()) {
            app(ScheduleSheetStore::class)->removeExtraRow($this->scheduleDate, $this->targetExtraRow);
            $this->targetExtraRow = null;
            unset($this->extraRows);
        }
    }

    /**
     * Every change on the sheet is saved as it is made; this confirms the day is kept as a draft.
     */
    public function saveSchedule(): void
    {
        Flux::toast(variant: 'success', text: __('The schedule for :date is saved as a draft.', ['date' => Date::parse($this->scheduleDate)->translatedFormat('j M').' '.(Date::parse($this->scheduleDate)->year + 543)]));
    }

    /**
     * @return array{id: string, vehicle: Vehicle|null}
     */
    protected function extraRowOrFail(string $rowId): array
    {
        return collect($this->extraRows)->firstWhere('id', $rowId) ?? abort(404);
    }

    /**
     * Every booker request as one entry, with the parts it was split into (e.g. BK-0005 and BK-0005-2)
     * folded back in: each job line knows which part holds it and its vehicle and driver.
     *
     * The admin status is "waiting" (approved, no job on a vehicle yet), "partial" (some jobs on a
     * vehicle), "pending" (waiting for the department head), "dispatched" (every job on a vehicle),
     * "completed", "rejected" or "cancelled".
     *
     * @return list<array{id: string, request: BookingRequest, parts: list<BookingRequest>, lines: list<array{part_id: string, index: int, stop: array{detail: string, time: ?string, passengers: int, place: string}, vehicle: ?string, driver: ?string}>, status: string}>
     */
    #[Computed]
    public function bookingGroups(): array
    {
        $groups = [];

        foreach (collect($this->bookingRequests)->groupBy(fn (array $request): string => $request['parent_id'] ?? $request['id']) as $rootId => $records) {
            $parts = $records->sortBy('id')->values()->all();
            $root = collect($parts)->firstWhere('id', $rootId) ?? $parts[0];
            $lines = [];

            foreach ($parts as $part) {
                foreach ($this->stopsOfRequest($part) as $index => $stop) {
                    $lines[] = ['part_id' => $part['id'], 'index' => $index, 'stop' => $stop, 'vehicle' => $part['vehicle'], 'driver' => $part['driver']];
                }
            }

            usort($lines, fn (array $first, array $second): int => [$first['stop']['time'] ?? '99:99', $first['part_id'], $first['index']] <=> [$second['stop']['time'] ?? '99:99', $second['part_id'], $second['index']]);

            $onVehicle = count(array_filter($parts, fn (array $part): bool => $part['vehicle'] !== null));

            $status = match (true) {
                $root['status'] === BookingStatus::Pending => 'pending',
                $root['status'] === BookingStatus::Rejected => 'rejected',
                $root['status'] === BookingStatus::Cancelled => 'cancelled',
                array_filter($parts, fn (array $part): bool => $part['status'] !== BookingStatus::Completed) === [] => 'completed',
                $onVehicle === count($parts) => 'dispatched',
                $onVehicle > 0 => 'partial',
                default => 'waiting',
            };

            $groups[] = ['id' => (string) $rootId, 'request' => $root, 'parts' => $parts, 'lines' => $lines, 'status' => $status];
        }

        return $groups;
    }

    /**
     * The requests on the open status tab, date and search, most urgent first: waiting, partly
     * dispatched, pending, dispatched, completed, then rejected / cancelled; then by date, time and id.
     *
     * @return list<array{id: string, request: BookingRequest, parts: list<BookingRequest>, lines: list<array{part_id: string, index: int, stop: array{detail: string, time: ?string, passengers: int, place: string}, vehicle: ?string, driver: ?string}>, status: string}>
     */
    #[Computed]
    public function listedBookingGroups(): array
    {
        $search = Str::lower(trim($this->requestSearch));
        $priority = ['waiting' => 1, 'partial' => 2, 'pending' => 3, 'dispatched' => 4, 'completed' => 5, 'rejected' => 6, 'cancelled' => 6];

        $groups = array_values(array_filter($this->bookingGroups, function (array $group) use ($search): bool {
            if (! in_array($group['status'], $this->requestTabStatuses()[$this->requestTab] ?? [], true)) {
                return false;
            }

            if ($this->requestDate !== '' && $group['request']['travel_date'] !== $this->requestDate) {
                return false;
            }

            if ($search === '') {
                return true;
            }

            $request = $group['request'];
            $haystack = Str::lower(implode(' ', [
                $group['id'], $request['requester_name'], $request['requester_department'] ?? '', $request['requester_phone'] ?? '',
                ...array_map(fn (array $line): string => implode(' ', [$line['stop']['place'], $line['stop']['detail'], $line['vehicle'] ?? '', $line['driver'] ?? '']), $group['lines']),
            ]));

            return str_contains($haystack, $search);
        }));

        usort($groups, fn (array $first, array $second): int => [$priority[$first['status']], $first['request']['travel_date'], $first['request']['departure_time'], $first['id']]
            <=> [$priority[$second['status']], $second['request']['travel_date'], $second['request']['departure_time'], $second['id']]);

        return $groups;
    }

    /**
     * The admin statuses listed on each status tab (a partly dispatched request is both waiting and dispatched).
     *
     * @return array<string, list<string>>
     */
    public function requestTabStatuses(): array
    {
        return [
            'all' => ['waiting', 'partial', 'pending', 'dispatched', 'completed', 'rejected', 'cancelled'],
            'waiting' => ['waiting', 'partial'],
            'dispatched' => ['partial', 'dispatched'],
            'completed' => ['completed'],
            'rejected' => ['rejected', 'cancelled'],
        ];
    }

    /**
     * How many requests each status tab lists.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function requestTabCounts(): array
    {
        return array_map(
            fn (array $statuses): int => count(array_filter($this->bookingGroups, fn (array $group): bool => in_array($group['status'], $statuses, true))),
            $this->requestTabStatuses(),
        );
    }

    /**
     * Pick a status tab of the request list.
     */
    public function updatedRequestTab(): void
    {
        if (! array_key_exists($this->requestTab, $this->requestTabStatuses())) {
            $this->requestTab = 'all';
        }
    }

    /**
     * Filter the request list to today, tomorrow or every day.
     */
    public function setRequestDay(string $day): void
    {
        $this->requestDate = match ($day) {
            'today' => Date::today()->toDateString(),
            'tomorrow' => Date::tomorrow()->toDateString(),
            default => '',
        };
    }

    /**
     * Open the "put on a vehicle" window for a request: tick its jobs not yet on a vehicle, then click a vehicle.
     */
    public function startAssigningRequest(string $rootId): void
    {
        $group = $this->bookingGroupOrFail($rootId);

        abort_unless(in_array($group['status'], ['waiting', 'partial'], true), 403);

        $this->assigningRequestId = $rootId;
        $this->movingTripId = null;
        $this->targetExtraRow = null;
        $this->pickedStops = [];

        Flux::modal('assign-to-vehicle')->show();
    }

    /**
     * Open the same window to move a dispatched part of a request to another vehicle.
     */
    public function startMovingTrip(string $tripId): void
    {
        $trip = $this->selectBookingRequestOrFail($tripId);

        abort_unless($this->isDispatchable($trip) && $trip['vehicle'] !== null, 403);

        $this->assigningRequestId = $trip['parent_id'] ?? $trip['id'];
        $this->movingTripId = $tripId;
        $this->pickedStops = [];

        Flux::modal('assign-to-vehicle')->show();
    }

    /**
     * The vehicle was clicked in the "put on a vehicle" window: pull the ticked jobs onto it (or move
     * the part), then the dispatch form opens with that vehicle to choose the driver and times.
     */
    public function assignToVehicle(string $vehicleLabel): void
    {
        abort_unless(in_array($vehicleLabel, array_column($this->assignableVehicles, 'label'), true), 404);

        if ($this->movingTripId === null && $this->pickedStops === []) {
            Flux::toast(variant: 'warning', text: __('Choose at least one stop first.'));

            return;
        }

        Flux::modal('assign-to-vehicle')->close();

        if ($this->movingTripId !== null) {
            $this->startDispatch($this->movingTripId);
            $this->vehicle = $vehicleLabel;
            $this->movingTripId = null;

            return;
        }

        $this->targetVehicle = $vehicleLabel;
        $this->pullPickedStops();
    }

    /**
     * Each fleet vehicle on the request's travel day with whether it can take the job:
     * "free", "busy" (a trip at an overlapping time), "finished" (every trip done) or "unavailable".
     *
     * @return list<array{vehicle: Vehicle, state: string, trip_count: int, note: ?string}>
     */
    #[Computed]
    public function assignableVehicleStates(): array
    {
        $group = $this->assigningRequestId === null ? null : collect($this->bookingGroups)->firstWhere('id', $this->assigningRequestId);

        if ($group === null) {
            return [];
        }

        $probe = $this->movingTripId !== null
            ? collect($group['parts'])->firstWhere('id', $this->movingTripId)
            : (collect($group['parts'])->firstWhere('id', $this->pickedStops === [] ? null : Str::beforeLast($this->pickedStops[0], ':'))
                ?? collect($group['parts'])->firstWhere('vehicle', null)
                ?? $group['request']);
        $dayTrips = array_filter($this->bookingRequests, fn (array $trip): bool => $trip['travel_date'] === $probe['travel_date']
            && $trip['vehicle'] !== null
            && in_array($trip['status'], [BookingStatus::Approved, BookingStatus::Completed], true));

        $sheetNotes = app(ScheduleSheetStore::class)->forDate($probe['travel_date']);

        return array_map(function (array $vehicle) use ($probe, $dayTrips, $sheetNotes): array {
            $trips = array_filter($dayTrips, fn (array $trip): bool => $trip['vehicle'] === $vehicle['label']);
            $problem = app(BookingAssignmentChecker::class)->problems($probe, $vehicle['label'], '', $probe['departure_time'], $probe['return_time'])['vehicle']
                ?? (($sheetNotes[$vehicle['id']]['busy'] ?? false) ? __('Marked busy on the vehicle schedule.') : null);

            $state = match (true) {
                ! $vehicle['status']->isAssignable() => 'unavailable',
                $problem !== null => 'busy',
                $trips !== [] && array_filter($trips, fn (array $trip): bool => $trip['status'] !== BookingStatus::Completed) === [] => 'finished',
                default => 'free',
            };

            return ['vehicle' => $vehicle, 'state' => $state, 'trip_count' => count($trips), 'note' => $problem];
        }, app(VehicleStore::class)->all());
    }

    /**
     * Jump to the vehicle schedule of a dispatched trip's day and highlight its row.
     */
    public function showTripOnSheet(string $tripId): void
    {
        $trip = $this->selectBookingRequestOrFail($tripId);

        abort_if($trip['vehicle'] === null, 404);

        $this->scheduleDate = $trip['travel_date'];
        $this->view = 'sheet';
        $this->highlightTrip = $tripId;
        $this->closedMissionRows = array_values(array_diff($this->closedMissionRows, [$tripId]));
        $this->forgetDay();
    }

    /**
     * Open the official request form of a request (all its parts together).
     */
    public function showRequestForm(string $rootId): void
    {
        $this->bookingGroupOrFail($rootId);

        $this->formRequestId = $rootId;

        Flux::modal('request-form')->show();
    }

    /**
     * The request open in the form window, with every part's jobs, vehicles and drivers.
     *
     * @return BookingRequest|null
     */
    #[Computed]
    public function formRequest(): ?array
    {
        $group = $this->formRequestId === null ? null : collect($this->bookingGroups)->firstWhere('id', $this->formRequestId);

        if ($group === null) {
            return null;
        }

        $vehicles = array_values(array_unique(array_filter(array_column($group['parts'], 'vehicle'))));
        $drivers = array_values(array_unique(array_filter(array_column($group['parts'], 'driver'))));

        return [
            ...$group['request'],
            'stops' => array_map(fn (array $line): array => $line['stop'], $group['lines']),
            'vehicle' => $vehicles === [] ? null : implode(', ', $vehicles),
            'driver' => $drivers === [] ? null : implode(', ', $drivers),
        ];
    }

    /**
     * @return array{id: string, request: BookingRequest, parts: list<BookingRequest>, lines: list<array{part_id: string, index: int, stop: array{detail: string, time: ?string, passengers: int, place: string}, vehicle: ?string, driver: ?string}>, status: string}
     */
    protected function bookingGroupOrFail(string $rootId): array
    {
        return collect($this->bookingGroups)->firstWhere('id', $rootId) ?? abort(404);
    }

    /**
     * Comments and row colours for the chosen day, keyed by vehicle id.
     *
     * @return array<string, ScheduleSheetRow>
     */
    #[Computed]
    public function sheetNotes(): array
    {
        return app(ScheduleSheetStore::class)->forDate($this->scheduleDate);
    }

    /**
     * Where the day's schedule stands: empty, draft, returned (changes requested), pending (sent for review) or approved.
     */
    #[Computed]
    public function dayStatus(): string
    {
        $reviews = array_map(fn (array $trip): ?ScheduleReviewStatus => $trip['schedule_review'], $this->dayTrips);

        return match (true) {
            $reviews === [] => 'empty',
            in_array(ScheduleReviewStatus::ChangesRequested, $reviews, true) => 'returned',
            in_array(ScheduleReviewStatus::Draft, $reviews, true) => 'draft',
            in_array(ScheduleReviewStatus::PendingReview, $reviews, true) => 'pending',
            default => 'approved',
        };
    }

    /**
     * Requests waiting for a vehicle: the ones the department head approved that have no vehicle yet. Soonest first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function waitingRequests(): array
    {
        $waiting = array_values(array_filter(
            $this->bookingRequests,
            fn (array $request): bool => $request['status'] === BookingStatus::Approved && $request['vehicle'] === null,
        ));

        usort($waiting, fn (array $first, array $second): int => [$first['travel_date'], $first['departure_time']] <=> [$second['travel_date'], $second['departure_time']]);

        return $waiting;
    }

    /**
     * Driver codes (their id in the system), keyed by name.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function driverCodes(): array
    {
        return collect(app(DriverStore::class)->all())->pluck('id', 'name')->all();
    }

    /**
     * Only the chosen day's draft trips are sent for review from this page.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function draftSchedules(): array
    {
        return array_values(array_filter(
            parent::draftSchedules(),
            fn (array $trip): bool => $trip['travel_date'] === $this->scheduleDate,
        ));
    }

    /**
     * Change a trip's vehicle or driver straight from its row, with the same checks as the dispatch form.
     */
    public function changeTrip(string $id, string $field, string $value): void
    {
        abort_unless(in_array($field, ['vehicle', 'driver'], true), 400);

        $trip = $this->selectBookingRequestOrFail($id);

        abort_unless($trip['status'] === BookingStatus::Approved && $trip['vehicle'] !== null, 403);

        $this->vehicle = $field === 'vehicle' ? $value : (string) $trip['vehicle'];
        $this->driver = $field === 'driver' ? $value : (string) $trip['driver'];
        $this->approvalNote = '';

        try {
            $isValid = $this->assignmentIsValid($trip, $trip['departure_time'], $trip['return_time']);
        } catch (ValidationException $exception) {
            $isValid = false;
            $this->setErrorBag($exception->validator->errors());
        }

        if (! $isValid) {
            Flux::toast(variant: 'danger', text: (string) $this->getErrorBag()->first());
            $this->resetErrorBag();
            unset($this->sheetRows, $this->dayTrips);

            return;
        }

        app(BookingRequestStore::class)->assign($trip['id'], auth()->user(), $this->vehicle, $this->driver, $trip['departure_time'], $trip['return_time'], $trip['status_note']);

        $this->refreshBookingRequests();

        Flux::toast(variant: 'success', text: __('Request :id updated. Send the schedule for review when it is ready.', ['id' => $trip['id']]));
    }

    /**
     * Choose a booker request (or some of its stops) to place on a vehicle's row (or on any vehicle when none is given).
     */
    public function pickRequestFor(?string $vehicleLabel = null): void
    {
        abort_if($vehicleLabel !== null && ! in_array($vehicleLabel, array_column(app(VehicleStore::class)->all(), 'label'), true), 404);

        $this->targetVehicle = $vehicleLabel;
        $this->targetExtraRow = null;
        $this->pickedStops = [];
        $this->pickTab = array_filter($this->waitingRequests, fn (array $request): bool => $request['travel_date'] === $this->scheduleDate) !== [] ? 'day' : 'waiting';

        Flux::modal('pick-booker-request')->show();
    }

    /**
     * The requests listed on the open picker tab: every request still waiting for a vehicle ("waiting"),
     * the waiting ones travelling on the schedule day ("day"), or every approved request ("all"),
     * where those already on the schedule are shown without stops to choose. Schedule-day trips first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function pickableRequests(): array
    {
        $requests = match ($this->pickTab) {
            'day' => array_filter($this->waitingRequests, fn (array $request): bool => $request['travel_date'] === $this->scheduleDate),
            'all' => array_filter($this->bookingRequests, fn (array $request): bool => $request['status'] === BookingStatus::Approved),
            default => $this->waitingRequests,
        };

        $requests = array_values($requests);

        usort($requests, fn (array $first, array $second): int => [$first['travel_date'] !== $this->scheduleDate, $first['travel_date'], $first['departure_time'], $first['id']]
            <=> [$second['travel_date'] !== $this->scheduleDate, $second['travel_date'], $second['departure_time'], $second['id']]);

        return $requests;
    }

    /**
     * How many requests each picker tab lists.
     *
     * @return array{waiting: int, day: int, all: int}
     */
    #[Computed]
    public function pickTabCounts(): array
    {
        return [
            'waiting' => count($this->waitingRequests),
            'day' => count(array_filter($this->waitingRequests, fn (array $request): bool => $request['travel_date'] === $this->scheduleDate)),
            'all' => count(array_filter($this->bookingRequests, fn (array $request): bool => $request['status'] === BookingStatus::Approved)),
        ];
    }

    /**
     * Stops can only be pulled from one request at a time: ticking a stop of another
     * request starts a new selection with that request.
     */
    public function updatedPickedStops(): void
    {
        $this->pickedStops = array_values(array_unique(array_map(strval(...), $this->pickedStops)));
        $latest = end($this->pickedStops);

        if ($latest === false) {
            return;
        }

        $requestId = Str::beforeLast($latest, ':');

        $this->pickedStops = array_values(array_filter($this->pickedStops, fn (string $value): bool => Str::beforeLast($value, ':') === $requestId));
    }

    /**
     * Tick every stop of one waiting request (and only that request).
     */
    public function pickAllStops(string $id): void
    {
        $request = collect($this->waitingRequests)->firstWhere('id', $id) ?? abort(404);

        $this->pickedStops = array_map(fn (int $index): string => "{$id}:{$index}", array_keys($this->stopsOfRequest($request)));
    }

    /**
     * Untick the stops of one request.
     */
    public function clearPickedStops(string $id): void
    {
        $this->pickedStops = array_values(array_filter($this->pickedStops, fn (string $value): bool => Str::beforeLast($value, ':') !== $id));
    }

    /**
     * Put the chosen stops on the target vehicle: they are split off into their own part when only
     * some are chosen, then the dispatch form opens with the vehicle filled in to choose the driver and times.
     */
    public function pullPickedStops(): void
    {
        if ($this->pickedStops === []) {
            Flux::toast(variant: 'warning', text: __('Choose at least one stop first.'));

            return;
        }

        $requestId = Str::beforeLast($this->pickedStops[0], ':');
        $request = collect($this->waitingRequests)->firstWhere('id', $requestId) ?? abort(404);
        $indexes = array_map(fn (string $value): int => (int) Str::afterLast($value, ':'), $this->pickedStops);

        abort_if(array_diff($indexes, array_keys($this->stopsOfRequest($request))) !== [], 404);

        $part = app(BookingRequestStore::class)->splitStops($request['id'], $indexes);

        $this->pickedStops = [];
        $this->refreshBookingRequests();
        $this->dispatchRequest($part['id']);
    }

    /**
     * The stops of a request: its mission rows, or the single destination of older requests.
     *
     * @param  BookingRequest  $request
     * @return list<array{detail: string, time: ?string, passengers: int, place: string}>
     */
    public function stopsOfRequest(array $request): array
    {
        return $request['stops'] !== []
            ? $request['stops']
            : [['detail' => $request['purpose'], 'time' => $request['departure_time'], 'passengers' => $request['passengers'], 'place' => $request['destination']]];
    }

    /**
     * Open the dispatch form for a waiting request, with the chosen row's vehicle filled in.
     */
    public function dispatchRequest(string $id): void
    {
        $this->startDispatch($id);

        if ($this->targetVehicle !== null) {
            $this->vehicle = $this->targetVehicle;
        }

        $this->targetVehicle = null;

        Flux::modal('pick-booker-request')->close();
    }

    /**
     * Hide or show again a trip's job lines.
     */
    public function toggleMissions(string $id): void
    {
        $this->closedMissionRows = in_array($id, $this->closedMissionRows, true)
            ? array_values(array_diff($this->closedMissionRows, [$id]))
            : [...$this->closedMissionRows, $id];
    }

    /**
     * Determine whether the admin team may still change a trip's jobs or take it off its vehicle:
     * an approved trip the driver has not accepted yet.
     *
     * @param  BookingRequest  $trip
     */
    public function isTripEditable(array $trip): bool
    {
        return $trip['status'] === BookingStatus::Approved
            && $trip['vehicle'] !== null
            && in_array($trip['trip_progress'], [null, TripProgress::Assigned], true);
    }

    /**
     * Open the new job line under a trip.
     */
    public function startAddingStop(string $id): void
    {
        abort_unless($this->isTripEditable($this->selectBookingRequestOrFail($id)), 403);

        $this->addingStopTo = $id;
        $this->newStop = ['place' => '', 'detail' => '', 'time' => null, 'passengers' => 1];
        $this->resetErrorBag();
    }

    /**
     * Add the typed job line to the trip and open the next empty line (Enter adds the next job).
     */
    public function saveNewStop(): void
    {
        abort_if($this->addingStopTo === null, 404);

        $trip = $this->selectBookingRequestOrFail($this->addingStopTo);

        abort_unless($this->isTripEditable($trip), 403);

        $settings = app(BookingSettingsStore::class)->get();
        $validated = $this->validate([
            'newStop.place' => ['required', 'string', 'max:255'],
            'newStop.detail' => ['required', 'string', 'max:255'],
            'newStop.time' => ['nullable', 'date_format:H:i'],
            'newStop.passengers' => ['required', 'integer', 'min:1', "max:{$settings['max_passengers']}"],
        ], attributes: [
            'newStop.place' => __('place'),
            'newStop.detail' => __('mission details'),
            'newStop.time' => __('time'),
            'newStop.passengers' => __('number of people'),
        ])['newStop'];

        app(BookingRequestStore::class)->addStop($trip['id'], [
            'place' => trim($validated['place']),
            'detail' => trim($validated['detail']),
            'time' => filled($validated['time'] ?? null) ? $validated['time'] : null,
            'passengers' => (int) $validated['passengers'],
        ], auth()->user());

        $this->newStop = ['place' => '', 'detail' => '', 'time' => null, 'passengers' => 1];
        $this->refreshBookingRequests();
    }

    /**
     * Close the new job line.
     */
    public function cancelAddingStop(): void
    {
        $this->addingStopTo = null;
        $this->resetErrorBag();
    }

    /**
     * Take one job line off a trip. A job from the booker's request goes back to the requests waiting
     * for a vehicle, where it can be picked again with "Booker jobs". Removing the last job takes the
     * whole trip off the vehicle the same way.
     */
    public function removeTripStop(string $id, int $index): void
    {
        $trip = $this->selectBookingRequestOrFail($id);
        $stops = $trip['stops'];

        abort_unless($this->isTripEditable($trip) && $index >= 0 && $index < max(1, count($stops)), 403);

        if (count($stops) <= 1) {
            $this->unassignTrip($trip['id']);

            return;
        }

        app(BookingRequestStore::class)->removeStop($trip['id'], $index, auth()->user());

        $this->refreshBookingRequests();

        Flux::toast(variant: 'success', text: filled($stops[$index]['added_by'] ?? null)
            ? __('Job ":place" removed.', ['place' => $stops[$index]['place']])
            : __('Job ":place" went back to the requests waiting for a vehicle.', ['place' => $stops[$index]['place']]));
    }

    /**
     * Take a trip off its vehicle; it waits for a vehicle again.
     */
    public function unassignTrip(string $id): void
    {
        $trip = $this->selectBookingRequestOrFail($id);

        abort_unless($this->isTripEditable($trip), 403);

        app(BookingRequestStore::class)->unassign($trip['id'], auth()->user());

        $this->refreshBookingRequests();

        Flux::toast(variant: 'warning', text: __(':id went back to the requests waiting for a vehicle. Add it again with "Booker jobs".', ['id' => $trip['id']]));
    }

    /**
     * Open the comment form for a vehicle's row.
     */
    public function startComment(string $vehicleId): void
    {
        abort_if(app(VehicleStore::class)->find($vehicleId) === null, 404);

        $this->commentVehicleId = $vehicleId;
        $this->commentText = $this->sheetNotes[$vehicleId]['comment'] ?? '';
        $this->resetErrorBag('commentText');

        Flux::modal('row-comment')->show();
    }

    /**
     * Save the comment of the vehicle's row for the day.
     */
    public function saveComment(): void
    {
        abort_if($this->commentVehicleId === null, 404);

        $validated = Validator::make(
            ['commentText' => trim($this->commentText)],
            ['commentText' => ['nullable', 'string', 'max:255']],
            attributes: ['commentText' => __('comment')],
        )->validate();

        app(ScheduleSheetStore::class)->setComment($this->scheduleDate, $this->commentVehicleId, $validated['commentText']);

        $this->commentVehicleId = null;
        unset($this->sheetNotes);

        Flux::modal('row-comment')->close();
    }

    /**
     * Save a comment typed straight into its row (an empty comment removes it).
     */
    public function saveCommentInline(string $vehicleId, string $comment): void
    {
        abort_if(app(VehicleStore::class)->find($vehicleId) === null, 404);

        $comment = trim($comment);

        abort_if(mb_strlen($comment) > 255, 422);

        app(ScheduleSheetStore::class)->setComment($this->scheduleDate, $vehicleId, $comment === '' ? null : $comment);

        unset($this->sheetNotes);
    }

    /**
     * Remove a vehicle's comment for the day.
     */
    public function clearComment(string $vehicleId): void
    {
        app(ScheduleSheetStore::class)->setComment($this->scheduleDate, $vehicleId, null);

        unset($this->sheetNotes);
    }

    /**
     * Highlight a vehicle's row for the day, or clear it (null).
     */
    public function setRowColor(string $vehicleId, ?string $color = null): void
    {
        abort_if(app(VehicleStore::class)->find($vehicleId) === null, 404);
        abort_unless($color === null || in_array($color, ScheduleSheetStore::COLORS, true), 400);

        app(ScheduleSheetStore::class)->setColor($this->scheduleDate, $vehicleId, $color);

        unset($this->sheetNotes);
    }

    /**
     * Cycle the licence plate cell's background: type colour → yellow → green → white → yellow ...
     */
    public function cyclePlateColor(string $vehicleId): void
    {
        abort_if(app(VehicleStore::class)->find($vehicleId) === null, 404);

        $current = $this->sheetNotes[$vehicleId]['plate_color'] ?? null;
        $colors = ScheduleSheetStore::PLATE_COLORS;
        $next = $current === null ? $colors[0] : $colors[(array_search($current, $colors, true) + 1) % count($colors)];

        app(ScheduleSheetStore::class)->setPlateColor($this->scheduleDate, $vehicleId, $next);

        unset($this->sheetNotes);
    }

    /**
     * Switch the pink highlight of a vehicle's time cell on or off.
     */
    public function toggleTimeHighlight(string $vehicleId): void
    {
        abort_if(app(VehicleStore::class)->find($vehicleId) === null, 404);

        app(ScheduleSheetStore::class)->setTimeHighlight($this->scheduleDate, $vehicleId, ! ($this->sheetNotes[$vehicleId]['time_pink'] ?? false));

        unset($this->sheetNotes);
    }

    /**
     * Mark a vehicle busy (not free for more jobs today) or free again.
     */
    public function toggleVehicleBusy(string $vehicleId): void
    {
        abort_if(app(VehicleStore::class)->find($vehicleId) === null, 404);

        $isBusy = ! ($this->sheetNotes[$vehicleId]['busy'] ?? false);

        app(ScheduleSheetStore::class)->setBusy($this->scheduleDate, $vehicleId, $isBusy);

        unset($this->sheetNotes, $this->vehicleDayStates, $this->assignableVehicleStates);

        Flux::toast(variant: $isBusy ? 'warning' : 'success', text: $isBusy ? __('Vehicle marked busy for this day.') : __('Vehicle marked free for this day.'));
    }

    /**
     * Each fleet vehicle's state on the schedule day, keyed by label: "unavailable" (not in service),
     * "busy" (marked busy, or a trip still open), "finished" (every trip done) or "free".
     *
     * @return array<string, string>
     */
    #[Computed]
    public function vehicleDayStates(): array
    {
        $states = [];

        foreach (app(VehicleStore::class)->all() as $vehicle) {
            $trips = array_filter($this->dayTrips, fn (array $trip): bool => $trip['vehicle'] === $vehicle['label']);

            $states[$vehicle['label']] = match (true) {
                ! $vehicle['status']->isAssignable() => 'unavailable',
                ($this->sheetNotes[$vehicle['id']]['busy'] ?? false) => 'busy',
                $trips !== [] && array_filter($trips, fn (array $trip): bool => $trip['status'] !== BookingStatus::Completed) === [] => 'finished',
                $trips !== [] => 'busy',
                default => 'free',
            };
        }

        return $states;
    }

    /**
     * Forget cached lists after a change.
     */
    protected function refreshBookingRequests(): void
    {
        parent::refreshBookingRequests();

        $this->forgetDay();
    }

    /**
     * Forget everything computed for the chosen day.
     */
    protected function forgetDay(): void
    {
        unset($this->dayTrips, $this->sheetRows, $this->sheetNotes, $this->dayStatus, $this->waitingRequests, $this->draftSchedules, $this->pickableRequests, $this->pickTabCounts, $this->extraRows, $this->returnedDays, $this->requestsNeedingAction, $this->bookingGroups, $this->listedBookingGroups, $this->requestTabCounts, $this->assignableVehicleStates, $this->formRequest, $this->vehicleDayStates);
    }
}; ?>

@php
    $scheduleDay = \Illuminate\Support\Facades\Date::parse($scheduleDate);
    $today = \Illuminate\Support\Facades\Date::today();
    $thaiLongDate = fn ($date): string => $date->translatedFormat('j F').' '.($date->year + 543);
    $thaiShortDate = fn ($date): string => $date->translatedFormat('j M').' '.($date->year + 543);
    $clock = fn (?string $time): string => $time ? str_replace(':', '.', $time) : '';

    $plateColors = [
        'sedan' => 'bg-yellow-100 dark:bg-yellow-500/20',
        'suv' => 'bg-yellow-100 dark:bg-yellow-500/20',
        'van' => 'bg-green-100 dark:bg-green-500/20',
        'pickup' => 'bg-sky-100 dark:bg-sky-500/20',
    ];
    $rowColors = [
        'yellow' => 'bg-yellow-50 dark:bg-yellow-500/10',
        'green' => 'bg-green-50 dark:bg-green-500/10',
        'pink' => 'bg-pink-100 dark:bg-pink-500/15',
        'blue' => 'bg-blue-50 dark:bg-blue-500/10',
    ];
    $rowColorNames = ['yellow' => __('Yellow'), 'green' => __('Green'), 'pink' => __('Pink'), 'blue' => __('Blue')];

    $statusPills = [
        'empty' => ['label' => __('No trips yet'), 'class' => 'border-zinc-200 bg-zinc-100 text-zinc-600'],
        'draft' => ['label' => '⚪ '.__('Draft (not sent for review)'), 'class' => 'border-zinc-300 bg-zinc-100 text-zinc-700'],
        'returned' => ['label' => '⚠️ '.__('Returned by the approver for changes (some rows need fixing)'), 'class' => 'border-red-200 bg-red-50 text-red-700'],
        'pending' => ['label' => '⏳ '.__('Sent to the approver for review (waiting for confirmation)'), 'class' => 'border-amber-200 bg-amber-50 text-amber-800'],
        'approved' => ['label' => '✅ '.__('Confirmed by the approver (sent to the drivers)'), 'class' => 'border-green-200 bg-green-50 text-green-700'],
    ];
    $dayPill = $statusPills[$this->dayStatus];

    $fleetForSelect = app(VehicleStore::class)->all();
    $vehicleStateNames = ['free' => __('Free'), 'finished' => __('Finished'), 'busy' => __('Busy'), 'unavailable' => __('Not available')];

    /*
     * The row's status chip: the driver's progress (with jobs done / total) once the schedule is approved.
     */
    $tripChip = function (array $trip): array {
        $stopTotal = max(1, count($trip['stops']));
        $stopsDone = count(array_filter($trip['stop_completions'], fn (?string $doneAt): bool => $doneAt !== null));

        if ($trip['status'] === BookingStatus::Completed) {
            return ['label' => '✅ '.__('Finished (:done/:total)', ['done' => $stopTotal, 'total' => $stopTotal]), 'class' => 'border-green-300 bg-green-50 text-green-700'];
        }

        return match ($trip['schedule_review']) {
            \App\Enums\ScheduleReviewStatus::PendingReview => ['label' => '⏳ '.__('Waiting for the approver'), 'class' => 'border-amber-200 bg-amber-50 text-amber-800'],
            \App\Enums\ScheduleReviewStatus::ChangesRequested => ['label' => '↩ '.__('Returned for changes'), 'class' => 'border-red-200 bg-red-50 text-red-700'],
            \App\Enums\ScheduleReviewStatus::Approved => match ($trip['trip_progress']) {
                null, \App\Enums\TripProgress::Assigned => ['label' => '⏳ '.__('Waiting for the driver to accept'), 'class' => 'border-zinc-200 bg-zinc-100 text-zinc-600'],
                \App\Enums\TripProgress::Accepted => ['label' => '👍 '.__('Driver accepted'), 'class' => 'border-sky-200 bg-sky-50 text-sky-700'],
                default => ['label' => '🚐 '.__('On the road (:done/:total)', ['done' => $stopsDone, 'total' => $stopTotal]), 'class' => 'border-blue-200 bg-blue-50 text-blue-700'],
            },
            default => ['label' => __('Draft'), 'class' => 'border-zinc-200 bg-zinc-50 text-zinc-500'],
        };
    };

    $missionLines = fn (array $trip): array => $trip['stops'] !== []
        ? $trip['stops']
        : [['detail' => $trip['purpose'], 'time' => $trip['departure_time'], 'passengers' => $trip['passengers'], 'place' => $trip['destination']]];

    $latestReturnComment = collect($this->dayTrips)
        ->flatMap(fn (array $trip): array => $trip['review_log'])
        ->filter(fn (array $entry): bool => $entry['status'] === \App\Enums\ScheduleReviewStatus::ChangesRequested)
        ->sortBy('at')
        ->last();

    $assignableVehicleLabels = array_column($this->assignableVehicles, 'label');
    $assignableDriverNames = array_column($this->assignableDrivers, 'name');
    $waitingOnDay = array_values(array_filter($this->waitingRequests, fn (array $request): bool => $request['travel_date'] === $scheduleDate));
@endphp

<section
    class="approver-theme flex w-full flex-col gap-5"
    x-data="{
        {{-- Print the sheet on one A4 portrait page: switch back to the sheet first, then shrink it to fit. --}}
        async printSchedule() {
            if ($wire.view !== 'sheet') {
                await $wire.set('view', 'sheet');
                await this.$nextTick();
            }

            document.getElementById('fm-print-root')?.remove();

            const printRoot = document.createElement('div');
            printRoot.id = 'fm-print-root';
            printRoot.className = 'fm-print-schedule';
            printRoot.appendChild(this.$refs.sheet.cloneNode(true));
            printRoot.querySelectorAll('select').forEach((select, index) => {
                select.value = this.$refs.sheet.querySelectorAll('select')[index]?.value ?? select.value;
            });
            document.body.appendChild(printRoot);

            {{-- A4 portrait less 4 mm / 6 mm margins, in CSS pixels (96 per inch). --}}
            const mm = 96 / 25.4;
            const pageWidth = (210 - 12) * mm;
            const pageHeight = (297 - 8) * mm;

            printRoot.style.cssText = `display: block; position: absolute; left: -10000px; top: 0; width: ${pageWidth}px;`;
            const scale = Math.min(1, pageHeight / printRoot.scrollHeight, pageWidth / printRoot.scrollWidth);
            printRoot.style.cssText = `zoom: ${scale.toFixed(3)};`;

            document.documentElement.classList.add('fm-printing');

            const cleanUp = () => {
                printRoot.remove();
                document.documentElement.classList.remove('fm-printing');
                window.removeEventListener('afterprint', cleanUp);
            };

            window.addEventListener('afterprint', cleanUp);
            window.print();
        },
    }"
>
    {{-- Every day the approver returned for changes --}}
    @if ($this->returnedDays !== [])
        <div class="rounded-2xl border border-red-300 bg-linear-to-r from-pink-50 to-red-50 px-5 py-4 shadow-xs print:hidden dark:border-red-900 dark:from-red-950/40 dark:to-pink-950/30" role="alert" data-test="returned-days">
            <p class="flex items-center gap-2 font-bold text-red-800 dark:text-red-300">
                <span aria-hidden="true">⚠️</span> {{ __('The approver returned :count vehicle schedules for changes', ['count' => count($this->returnedDays)]) }}
            </p>
            <ul class="mt-2 space-y-2">
                @foreach ($this->returnedDays as $returned)
                    <li wire:key="returned-{{ $returned['date'] }}" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-red-200 bg-white/80 px-4 py-2.5 text-sm dark:border-red-900 dark:bg-zinc-900/60">
                        <span>
                            <strong class="text-red-700 dark:text-red-300">{{ $thaiLongDate(\Illuminate\Support\Facades\Date::parse($returned['date'])) }}</strong>
                            — {{ __('Approver\'s comment:') }} <span class="font-semibold text-zinc-800 dark:text-white">{{ $returned['note'] ?? '-' }}</span>
                            @if ($returned['by'])
                                <span class="text-xs text-zinc-500">({{ $returned['by'] }})</span>
                            @endif
                        </span>
                        <flux:button size="sm" variant="danger" wire:click="openReturnedDay('{{ $returned['date'] }}')" data-test="open-returned-{{ $returned['date'] }}">
                            🔍 {{ __('Open the schedule for :date to fix it', ['date' => $thaiShortDate(\Illuminate\Support\Facades\Date::parse($returned['date']))]) }}
                        </flux:button>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Toolbar --}}
    <div class="space-y-4 rounded-2xl border border-zinc-200 bg-white p-4 shadow-xs sm:p-5 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="flex items-center gap-2 text-lg font-bold text-zinc-900 dark:text-white">
                <span aria-hidden="true">🚗</span> {{ __('Vehicle dispatch & fleet management') }}
            </h1>
            <nav class="flex flex-wrap gap-1 rounded-xl border border-zinc-200 bg-slate-100 p-1 dark:border-zinc-700 dark:bg-zinc-800" aria-label="{{ __('Vehicle schedule') }}">
                <button
                    type="button"
                    wire:click="$set('view', 'sheet')"
                    @if ($view === 'sheet') aria-current="page" @endif
                    @class([
                        'inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-semibold transition',
                        'bg-slate-900 text-white shadow-sm dark:bg-blue-600' => $view === 'sheet',
                        'text-zinc-600 hover:bg-white dark:text-zinc-300 dark:hover:bg-zinc-700' => $view !== 'sheet',
                    ])
                    data-test="view-sheet"
                >
                    <span aria-hidden="true">📊</span> {{ __('Vehicle schedule (Spreadsheet)') }}
                </button>
                <button
                    type="button"
                    wire:click="$set('view', 'requests')"
                    @if ($view === 'requests') aria-current="page" @endif
                    @class([
                        'inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-semibold transition',
                        'bg-slate-900 text-white shadow-sm dark:bg-blue-600' => $view === 'requests',
                        'text-zinc-600 hover:bg-white dark:text-zinc-300 dark:hover:bg-zinc-700' => $view !== 'requests',
                    ])
                    data-test="view-requests"
                >
                    <span aria-hidden="true">📋</span> {{ __('Requests from bookers (:count)', ['count' => count($this->bookingRequests)]) }}
                    @if ($this->requestsNeedingAction > 0)
                        <span class="inline-flex min-w-5 items-center justify-center rounded-full bg-red-500 px-1.5 text-xs font-bold text-white" title="{{ __('Waiting for approval or for a vehicle') }}" data-test="requests-needing-action">{{ $this->requestsNeedingAction }}</span>
                    @endif
                </button>
            </nav>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center rounded-lg border px-3 py-1.5 text-xs font-semibold {{ $dayPill['class'] }}" data-test="day-status">{{ $dayPill['label'] }}</span>
            <flux:button size="sm" variant="primary" class="[--color-accent:var(--color-sky-600)]" wire:click="addRow" data-test="add-row">
                <span aria-hidden="true">➕</span> {{ __('Add vehicle / new row') }}
            </flux:button>
            <flux:button size="sm" class="bg-slate-900! text-white! hover:bg-slate-800! dark:bg-zinc-700!" wire:click="saveSchedule" :title="__('Every change on the sheet is saved straight away.')" data-test="save-schedule">
                <span aria-hidden="true">💾</span> {{ __('Save schedule') }}
            </flux:button>
            <flux:button
                size="sm"
                variant="primary"
                class="[--color-accent:var(--color-emerald-600)]"
                wire:click="startScheduleSubmission"
                :disabled="$this->draftSchedules === []"
                data-test="send-for-review"
            >
                <span aria-hidden="true">📤</span> {{ $this->dayStatus === 'returned' ? __('Fixed — send to the approver again') : __('Send to the approver for review') }}
            </flux:button>
            <flux:button size="sm" class="border-blue-200! text-blue-800! hover:bg-blue-50! dark:border-blue-500/40! dark:text-blue-300!" x-on:click="printSchedule()" data-test="print-schedule">
                <span aria-hidden="true">🖨️</span> {{ __('Print vehicle schedule') }}
            </flux:button>
        </div>
    </div>

    {{-- Day status --}}
    <div @class([
        'flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-dashed px-4 py-3 sm:px-5',
        'border-zinc-300 bg-slate-50 dark:border-zinc-600 dark:bg-zinc-900/60' => in_array($this->dayStatus, ['draft', 'empty'], true),
        'border-red-300 bg-red-50 dark:border-red-900 dark:bg-red-950/40' => $this->dayStatus === 'returned',
        'border-amber-300 bg-amber-50 dark:border-amber-900 dark:bg-amber-950/30' => $this->dayStatus === 'pending',
        'border-green-300 bg-green-50 dark:border-green-900 dark:bg-green-950/30' => $this->dayStatus === 'approved',
    ]) data-test="day-banner">
        <div class="flex items-start gap-3">
            <span class="text-xl" aria-hidden="true">{{ ['empty' => '🗓️', 'draft' => '📝', 'returned' => '↩️', 'pending' => '⏳', 'approved' => '✅'][$this->dayStatus] }}</span>
            <div class="text-sm">
                <p class="font-bold text-zinc-900 dark:text-white">
                    @switch ($this->dayStatus)
                        @case ('empty') {{ __('No trips are scheduled on :date yet', ['date' => $thaiShortDate($scheduleDay)]) }} @break
                        @case ('returned') {{ __('The schedule for :date was returned for changes', ['date' => $thaiShortDate($scheduleDay)]) }} @break
                        @case ('pending') {{ __('The schedule for :date is waiting for the approver', ['date' => $thaiShortDate($scheduleDay)]) }} @break
                        @case ('approved') {{ __('The schedule for :date is approved and sent to the drivers', ['date' => $thaiShortDate($scheduleDay)]) }} @break
                        @default {{ __('The schedule for :date is still a draft', ['date' => $thaiShortDate($scheduleDay)]) }}
                    @endswitch
                </p>
                <p class="mt-0.5 text-xs text-zinc-600 dark:text-zinc-300">
                    @switch ($this->dayStatus)
                        @case ('empty') {{ __('Use "Bookers\' request" on a vehicle row, or "Add vehicle / new row", to put a request on the schedule.') }} @break
                        @case ('returned') {{ __('Approver\'s comment:') }} <strong>{{ $latestReturnComment['note'] ?? '-' }}</strong> — {{ __('Fix the rows, then send to the approver again.') }} @break
                        @case ('pending') {{ __('The drivers will see their jobs once the approver confirms the schedule on the approver portal.') }} @break
                        @case ('approved') {{ __('Drivers can now see and accept their jobs. Changing a row returns it to draft.') }} @break
                        @default {{ __('When the schedule is ready, press "Send to the approver" above so it can be checked and confirmed before it goes to the drivers.') }}
                    @endswitch
                </p>
            </div>
        </div>
        <span class="rounded-full border px-3 py-1 text-xs font-semibold {{ $dayPill['class'] }}">{{ $dayPill['label'] }}</span>
    </div>

    {{-- Day picker --}}
    <div class="flex flex-wrap items-center gap-3 rounded-2xl border border-zinc-200 bg-white px-4 py-3 shadow-xs sm:px-5 dark:border-zinc-700 dark:bg-zinc-900">
        <label for="schedule-date" class="text-sm font-bold text-zinc-900 dark:text-white">{{ __('Choose schedule date:') }}</label>
        <flux:button size="sm" wire:click="showPreviousDay" data-test="previous-day">◀ {{ __('Previous day') }}</flux:button>
        <input
            id="schedule-date"
            type="date"
            wire:model.live="scheduleDate"
            class="h-9 rounded-lg border border-zinc-300 bg-white px-3 text-sm font-semibold text-zinc-800 shadow-xs focus:border-blue-500 focus:ring-2 focus:ring-blue-500/30 focus:outline-none dark:border-zinc-600 dark:bg-zinc-800 dark:text-white dark:scheme-dark"
            data-test="schedule-date"
        />
        <flux:button size="sm" wire:click="showNextDay" data-test="next-day">{{ __('Next day') }} ▶</flux:button>
        <button type="button" wire:click="showToday" class="text-sm font-semibold text-blue-700 hover:underline dark:text-blue-400">
            {{ __('Today') }} ({{ $thaiShortDate($today) }})
        </button>
        <p class="ms-auto text-xs text-zinc-500 dark:text-zinc-400">
            <strong>{{ __('Tip:') }}</strong> {{ __('pick the vehicle or driver right in the table / place bookers\' requests on a vehicle / add a comment to any vehicle') }}
        </p>
    </div>

    @if ($view === 'sheet')
        {{-- The spreadsheet --}}
        <div x-ref="sheet" class="rounded-2xl border border-zinc-200 bg-white p-4 shadow-xs sm:p-6 dark:border-zinc-700 dark:bg-zinc-900" data-test="schedule-sheet">
            <h2 class="text-center text-3xl font-bold text-blue-950 dark:text-white">{{ __('Vehicle schedule') }}</h2>
            <p class="mt-4 mb-4 text-lg font-bold text-blue-950 dark:text-white">{{ __('For :date', ['date' => $thaiLongDate($scheduleDay)]) }}</p>

            {{-- Drivers' progress once the day's schedule is approved: refreshes itself (finished vehicles can take more work) --}}
            @if ($this->dayStatus === 'approved')
                <livewire:admin.vehicle-status-panel :date="$scheduleDate" wire:key="vehicle-status-{{ $scheduleDate }}" />
            @endif

            <div class="overflow-x-auto">
                <table class="w-full min-w-260 border-collapse text-sm">
                    <thead>
                        <tr class="bg-zinc-200 text-zinc-900 dark:bg-zinc-800 dark:text-white">
                            <th scope="col" class="w-16 border border-zinc-800 px-2 py-3 font-bold dark:border-zinc-600">{{ __('No.') }}</th>
                            <th scope="col" class="w-48 border border-zinc-800 px-2 py-3 font-bold dark:border-zinc-600">{{ __('Licence plate') }}</th>
                            <th scope="col" class="w-24 border border-zinc-800 px-2 py-3 font-bold dark:border-zinc-600">{{ __('Code') }}</th>
                            <th scope="col" class="w-44 border border-zinc-800 px-2 py-3 font-bold dark:border-zinc-600">{{ __('Vehicle driver') }}</th>
                            <th scope="col" class="w-28 border border-zinc-800 px-2 py-3 font-bold dark:border-zinc-600">{{ __('Time') }}</th>
                            <th scope="col" class="w-36 border border-zinc-800 px-2 py-3 font-bold dark:border-zinc-600">{{ __('Department/Section') }}</th>
                            <th scope="col" class="w-44 border border-zinc-800 px-2 py-3 font-bold dark:border-zinc-600">{{ __('Booker') }}</th>
                            <th scope="col" class="w-40 border border-zinc-800 bg-slate-300 px-2 py-3 font-bold print:hidden dark:border-zinc-600 dark:bg-zinc-700">{{ __('Dispatch tools') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->sheetRows as $row)
                            @php
                                $vehicle = $row['vehicle'];
                                $trip = $row['trip'];
                                $note = $this->sheetNotes[$vehicle['id']] ?? ScheduleSheetStore::EMPTY_ROW;
                                $rowColor = $note['color'] ? $rowColors[$note['color']] : '';
                                $isLastRowOfVehicle = ($this->sheetRows[$loop->index + 1]['vehicle']['id'] ?? null) !== $vehicle['id'];
                                $rowKey = $vehicle['id'].'-'.($trip['id'] ?? 'empty');
                                $isApprovedTrip = $trip !== null && $trip['status'] === BookingStatus::Approved;
                                $isEditableTrip = $trip !== null && $this->isTripEditable($trip);
                                $plateWithType = fn (array $fleetVehicle): string => $fleetVehicle['plate'].' ('.$fleetVehicle['type']->label().')';
                                $plateBackground = match ($note['plate_color'] ?? null) {
                                    'yellow' => 'bg-[#ffff99] dark:bg-yellow-500/30',
                                    'green' => 'bg-[#bbf7d0] dark:bg-green-500/30',
                                    'white' => 'bg-white dark:bg-zinc-900',
                                    default => $plateColors[$vehicle['type']->value] ?? '',
                                };
                                $vehicleState = $this->vehicleDayStates[$vehicle['label']] ?? 'free';
                                $isMarkedBusy = (bool) ($note['busy'] ?? false);
                            @endphp
                            @php
                                $isHighlighted = $trip !== null && $highlightTrip === $trip['id'];
                            @endphp
                            <tr
                                wire:key="sheet-row-{{ $rowKey }}"
                                @class(['text-center', 'outline-4 -outline-offset-2 outline-amber-400' => $isHighlighted])
                                @if ($isHighlighted) x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'center' })" data-highlighted="{{ $trip['id'] }}" @endif
                                data-test="sheet-row"
                            >
                                <td class="border border-zinc-800 px-2 py-4 font-bold dark:border-zinc-600 {{ $rowColor }}">{{ $loop->iteration }}</td>

                                {{-- Plate (type) --}}
                                <td class="border border-zinc-800 px-2 py-2 font-bold text-zinc-900 dark:border-zinc-600 dark:text-white {{ $plateBackground }}" title="{{ $vehicle['model'] }}" data-test="plate-{{ $rowKey }}">
                                    @if ($isApprovedTrip)
                                        <select
                                            wire:change="changeTrip('{{ $trip['id'] }}', 'vehicle', $event.target.value)"
                                            class="w-full cursor-pointer rounded-md border border-transparent bg-transparent px-1 py-1 text-center font-bold hover:border-zinc-400 focus:border-blue-500 focus:outline-none print:appearance-none"
                                            aria-label="{{ __('Vehicle for :id', ['id' => $trip['id']]) }}"
                                        >
                                            @foreach ($fleetForSelect as $fleetVehicle)
                                                @if ($fleetVehicle['label'] === $vehicle['label'] || in_array($fleetVehicle['label'], $assignableVehicleLabels, true))
                                                    <option value="{{ $fleetVehicle['label'] }}" @selected($fleetVehicle['label'] === $vehicle['label'])>{{ $plateWithType($fleetVehicle) }} — {{ $vehicleStateNames[$this->vehicleDayStates[$fleetVehicle['label']] ?? 'free'] }}</option>
                                                @endif
                                            @endforeach
                                        </select>
                                    @else
                                        <span>{{ $plateWithType($vehicle) }}</span>
                                    @endif
                                    @if ($isMarkedBusy)
                                        <span class="mt-0.5 block text-[11px] font-semibold text-red-600 print:hidden" data-test="marked-busy-{{ $vehicle['id'] }}">🔴 {{ __('Busy') }}</span>
                                    @endif
                                </td>

                                @if ($trip)
                                    {{-- Driver code: picking a code picks that driver --}}
                                    <td class="border border-zinc-800 px-2 py-2 font-semibold dark:border-zinc-600 {{ $rowColor }}">
                                        @if ($isApprovedTrip)
                                            <select
                                                wire:change="changeTrip('{{ $trip['id'] }}', 'driver', $event.target.value)"
                                                class="w-full cursor-pointer rounded-md border border-transparent bg-transparent px-1 py-1 text-center font-semibold hover:border-zinc-400 focus:border-blue-500 focus:outline-none print:appearance-none"
                                                aria-label="{{ __('Driver code for :id', ['id' => $trip['id']]) }}"
                                                data-test="driver-code-{{ $trip['id'] }}"
                                            >
                                                @foreach (array_unique([$trip['driver'], ...$assignableDriverNames]) as $driverName)
                                                    <option value="{{ $driverName }}" @selected($driverName === $trip['driver'])>{{ $this->driverCodes[$driverName] ?? '#N/A' }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            {{ $this->driverCodes[$trip['driver']] ?? '#N/A' }}
                                        @endif
                                    </td>
                                    <td class="border border-zinc-800 px-2 py-2 font-semibold dark:border-zinc-600 {{ $rowColor }}">
                                        @if ($isApprovedTrip)
                                            <select
                                                wire:change="changeTrip('{{ $trip['id'] }}', 'driver', $event.target.value)"
                                                class="w-full cursor-pointer rounded-md border border-transparent bg-transparent px-1 py-1 text-center font-semibold hover:border-zinc-400 focus:border-blue-500 focus:outline-none print:appearance-none"
                                                aria-label="{{ __('Driver for :id', ['id' => $trip['id']]) }}"
                                            >
                                                @foreach (array_unique([$trip['driver'], ...$assignableDriverNames]) as $driverName)
                                                    <option value="{{ $driverName }}" @selected($driverName === $trip['driver'])>{{ $driverName }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            {{ $trip['driver'] }}
                                        @endif
                                    </td>
                                    <td @class(['border border-zinc-800 px-2 py-2 font-semibold dark:border-zinc-600', 'time-bg-pink bg-pink-200 dark:bg-pink-500/30' => $note['time_pink'] ?? false, $rowColor => ! ($note['time_pink'] ?? false)]) data-test="time-{{ $rowKey }}">
                                        @if ($isApprovedTrip)
                                            <button type="button" wire:click="startDispatch('{{ $trip['id'] }}')" class="rounded-md px-1 py-1 hover:bg-zinc-100 dark:hover:bg-zinc-800" title="{{ __('Change times') }}">
                                                {{ $clock($trip['departure_time']) }}{{ $trip['return_time'] ? ' / '.$clock($trip['return_time']) : '' }}
                                            </button>
                                        @else
                                            {{ $clock($trip['departure_time']) }}{{ $trip['return_time'] ? ' / '.$clock($trip['return_time']) : '' }}
                                        @endif
                                    </td>
                                    <td class="border border-zinc-800 px-2 py-2 dark:border-zinc-600 {{ $rowColor }}">{{ $trip['requester_department'] ?? '-' }}</td>
                                    <td class="border border-zinc-800 px-2 py-2 dark:border-zinc-600 {{ $rowColor }}">
                                        <div class="font-semibold text-zinc-900 dark:text-white">K.{{ $trip['requester_name'] }}</div>
                                        <div class="font-mono text-[11px] text-zinc-400">{{ $trip['id'] }}</div>
                                    </td>
                                @else
                                    <td class="border border-zinc-800 px-2 py-2 text-zinc-500 dark:border-zinc-600 {{ $rowColor }}">#N/A</td>
                                    <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600 {{ $rowColor }}">{{ __('Choose driver') }}</td>
                                    <td @class(['border border-zinc-800 px-2 py-2 dark:border-zinc-600', 'time-bg-pink bg-pink-200 dark:bg-pink-500/30' => $note['time_pink'] ?? false, $rowColor => ! ($note['time_pink'] ?? false)]) data-test="time-{{ $rowKey }}"></td>
                                    <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600 {{ $rowColor }}">{{ __('Department/Section') }}</td>
                                    <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600 {{ $rowColor }}">K.{{ __('name') }}1/K.{{ __('name') }}2</td>
                                @endif

                                {{-- Tools --}}
                                <td class="border border-zinc-800 bg-slate-50 px-2 py-2 print:hidden dark:border-zinc-600 dark:bg-zinc-800/60">
                                    <div class="flex flex-wrap items-center justify-center gap-1">
                                        {{-- Free / busy for more jobs today (busy: not offered for new jobs) --}}
                                        <button
                                            type="button"
                                            wire:click="toggleVehicleBusy('{{ $vehicle['id'] }}')"
                                            @class([
                                                'rounded-full border px-2 py-0.5 text-[11px] font-semibold',
                                                'border-red-200 bg-red-50 text-red-700' => $vehicleState === 'busy' || $vehicleState === 'unavailable',
                                                'border-green-200 bg-green-50 text-green-700' => $vehicleState === 'free' || $vehicleState === 'finished',
                                            ])
                                            title="{{ $isMarkedBusy ? __('Mark this vehicle free for this day') : __('Mark this vehicle busy for this day') }}"
                                            data-test="busy-toggle-{{ $rowKey }}"
                                        >{{ in_array($vehicleState, ['busy', 'unavailable'], true) ? '🔴 '.$vehicleStateNames[$vehicleState] : '🟢 '.$vehicleStateNames[$vehicleState] }}</button>
                                        @if ($trip)
                                            @php
                                                $chip = $tripChip($trip);
                                            @endphp
                                            <span class="rounded-full border px-2.5 py-0.5 text-[11px] font-semibold {{ $chip['class'] }}" data-test="trip-chip-{{ $trip['id'] }}">{{ $chip['label'] }}</span>
                                            @if (in_array($trip['id'], $closedMissionRows, true))
                                                <flux:button size="xs" wire:click="toggleMissions('{{ $trip['id'] }}')" class="text-violet-700! dark:text-violet-300!">+ {{ __('Show jobs') }}</flux:button>
                                            @endif
                                        @endif
                                        <div class="flex w-full justify-center">
                                            {{-- More jobs (or some stops of a request) can be added to any vehicle --}}
                                            <flux:button size="xs" class="border-blue-200! bg-blue-50! text-blue-700! dark:border-blue-500/40! dark:bg-blue-500/10! dark:text-blue-300!" wire:click="pickRequestFor('{{ $vehicle['label'] }}')" data-test="booker-request-{{ $rowKey }}">
                                                <span aria-hidden="true">📥</span> {{ __('Booker jobs') }}
                                            </flux:button>
                                        </div>
                                        <flux:button size="xs" class="border-orange-200! bg-orange-50! text-orange-700! dark:border-orange-500/40! dark:bg-orange-500/10! dark:text-orange-300!" wire:click="startComment('{{ $vehicle['id'] }}')">
                                            <span aria-hidden="true">💬</span> {{ $note['comment'] ? __('Edit comment') : '+ '.__('Comment') }}
                                        </flux:button>
                                        <flux:dropdown position="bottom" align="end">
                                            <flux:button size="xs" class="border-pink-200! bg-pink-50!" :aria-label="__('Row colour')"><span aria-hidden="true">🌸</span></flux:button>
                                            <flux:menu>
                                                @foreach ($rowColorNames as $colorKey => $colorName)
                                                    <flux:menu.item wire:click="setRowColor('{{ $vehicle['id'] }}', '{{ $colorKey }}')">
                                                        <span class="me-2 inline-block size-3 rounded-full border border-zinc-300 {{ $rowColors[$colorKey] }}"></span>{{ $colorName }}
                                                    </flux:menu.item>
                                                @endforeach
                                                <flux:menu.separator />
                                                <flux:menu.item icon="x-mark" wire:click="setRowColor('{{ $vehicle['id'] }}')">{{ __('No colour') }}</flux:menu.item>
                                            </flux:menu>
                                        </flux:dropdown>
                                        <flux:button size="xs" class="border-yellow-300! bg-[#ffff99]!" wire:click="cyclePlateColor('{{ $vehicle['id'] }}')" :title="__('Plate colour: yellow → green → white')" data-test="plate-color-{{ $rowKey }}"><span aria-hidden="true">🎨</span></flux:button>
                                        <flux:button size="xs" :class="($note['time_pink'] ?? false) ? 'border-pink-300! bg-pink-200!' : ''" wire:click="toggleTimeHighlight('{{ $vehicle['id'] }}')" :title="__('Highlight the time in pink')" data-test="time-pink-{{ $rowKey }}"><span aria-hidden="true">⏰</span></flux:button>
                                        @if ($isEditableTrip)
                                            <flux:button
                                                size="xs"
                                                wire:click="unassignTrip('{{ $trip['id'] }}')"
                                                wire:confirm="{{ __('Take :id off this vehicle? It goes back to the requests waiting for a vehicle.', ['id' => $trip['id']]) }}"
                                                :aria-label="__('Take :id off this vehicle', ['id' => $trip['id']])"
                                                data-test="unassign-{{ $trip['id'] }}"
                                            ><span aria-hidden="true">🗑️</span></flux:button>
                                        @endif
                                    </div>
                                </td>
                            </tr>

                            {{-- Job lines (shown unless hidden): remove with ✕, add a new line with Enter --}}
                            @if ($trip && ! in_array($trip['id'], $closedMissionRows, true))
                                @php
                                    $lines = $missionLines($trip);
                                @endphp
                                <tr wire:key="sheet-missions-{{ $rowKey }}">
                                    <td colspan="7" class="border border-zinc-800 bg-white px-3 py-3 dark:border-zinc-600 dark:bg-zinc-900">
                                        <div class="rounded-xl border border-zinc-200 bg-slate-50 p-2 dark:border-zinc-700 dark:bg-zinc-800/60">
                                            <ol class="space-y-1.5" data-test="job-lines-{{ $trip['id'] }}">
                                                @foreach ($lines as $index => $line)
                                                    <li wire:key="sheet-mission-{{ $rowKey }}-{{ $index }}" class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 bg-white px-3 py-2 text-start text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                                        <span>
                                                            <span class="me-2 font-semibold text-blue-800 dark:text-blue-400">{{ $index + 1 }}.</span>
                                                            {{ $line['place'] }} ({{ $line['detail'] }}
                                                            @if ($line['time'])
                                                                <span class="font-semibold text-red-600">{{ __(':time hrs.', ['time' => $line['time']]) }}</span>
                                                            @endif
                                                            / {{ __(':count people', ['count' => $line['passengers']]) }})
                                                        </span>
                                                        @if ($isEditableTrip)
                                                            <button
                                                                type="button"
                                                                wire:click="removeTripStop('{{ $trip['id'] }}', {{ $index }})"
                                                                @if (count($lines) === 1)
                                                                    wire:confirm="{{ __('Remove the last job of :id? The trip goes back to the requests waiting for a vehicle, so it can be added again with "Booker jobs".', ['id' => $trip['id']]) }}"
                                                                @endif
                                                                class="flex size-6 shrink-0 items-center justify-center rounded-full border border-red-200 bg-red-50 text-xs text-red-600 hover:bg-red-100 print:hidden"
                                                                aria-label="{{ __('Remove job :number', ['number' => $index + 1]) }}"
                                                                data-test="remove-stop-{{ $trip['id'] }}-{{ $index }}"
                                                            >✕</button>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ol>

                                            @if ($isEditableTrip)
                                                @if ($addingStopTo === $trip['id'])
                                                    <form wire:submit="saveNewStop" class="mt-2 grid gap-2 rounded-lg border border-dashed border-blue-300 bg-white p-2 text-start sm:grid-cols-[2fr_2fr_7rem_6rem_auto] dark:bg-zinc-900 print:hidden" data-test="new-stop-form">
                                                        <flux:input size="sm" wire:model="newStop.place" :placeholder="__('Place')" autofocus />
                                                        <flux:input size="sm" wire:model="newStop.detail" :placeholder="__('Mission details')" />
                                                        <flux:input size="sm" type="time" wire:model="newStop.time" />
                                                        <flux:input size="sm" type="number" min="1" wire:model="newStop.passengers" :placeholder="__('People')" />
                                                        <div class="flex gap-1">
                                                            <flux:button size="sm" type="submit" variant="primary">{{ __('Add') }}</flux:button>
                                                            <flux:button size="sm" type="button" variant="ghost" wire:click="cancelAddingStop">{{ __('Close') }}</flux:button>
                                                        </div>
                                                        @if ($errors->hasAny(['newStop.place', 'newStop.detail', 'newStop.time', 'newStop.passengers']))
                                                            <p class="text-xs text-red-600 sm:col-span-5">{{ $errors->first('newStop.*') }}</p>
                                                        @endif
                                                    </form>
                                                @endif
                                                <div class="mt-2 flex flex-wrap items-center justify-between gap-2 print:hidden">
                                                    <button type="button" wire:click="startAddingStop('{{ $trip['id'] }}')" class="rounded-lg border border-dashed border-blue-300 bg-blue-50/60 px-3 py-1 text-xs font-semibold text-blue-700 hover:bg-blue-100 dark:border-blue-500/40 dark:bg-blue-500/10 dark:text-blue-300" data-test="add-stop-{{ $trip['id'] }}">
                                                        + {{ __('Add a new job (or press Enter in the job line)') }}
                                                    </button>
                                                    <p class="text-xs text-zinc-500">💡 {{ __('Press Enter for the next job • press ✕ at the end of a line to remove it') }}</p>
                                                </div>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="border border-zinc-800 bg-slate-50 px-2 py-2 text-center text-xs text-zinc-500 print:hidden dark:border-zinc-600 dark:bg-zinc-800/60">
                                        <button type="button" wire:click="toggleMissions('{{ $trip['id'] }}')" class="hover:text-zinc-800">✕ {{ __('Hide') }}</button>
                                    </td>
                                </tr>
                            @endif

                            {{-- Comment --}}
                            @if ($note['comment'] && $isLastRowOfVehicle)
                                <tr wire:key="sheet-comment-{{ $vehicle['id'] }}">
                                    <td colspan="7" class="border border-zinc-800 bg-[#ffe6cc] px-4 py-2 text-start font-bold text-[#dc2626] dark:border-zinc-600 dark:bg-orange-500/15 dark:text-red-400" data-test="comment-row-{{ $vehicle['id'] }}">
                                        <div class="flex items-center justify-between gap-3">
                                            {{-- Edited right here: saved when the box loses focus or Enter is pressed --}}
                                            <input
                                                type="text"
                                                value="{{ $note['comment'] }}"
                                                maxlength="255"
                                                wire:change="saveCommentInline('{{ $vehicle['id'] }}', $event.target.value)"
                                                x-on:keydown.enter.prevent="$el.blur()"
                                                class="w-full rounded border border-transparent bg-transparent px-1 py-1 font-bold text-[#dc2626] hover:border-red-200 focus:border-red-400 focus:bg-white/60 focus:outline-none print:hidden dark:text-red-400"
                                                aria-label="{{ __('Comment for this vehicle') }}"
                                                data-test="comment-input-{{ $vehicle['id'] }}"
                                            />
                                            <span class="hidden print:inline">{{ $note['comment'] }}</span>
                                            <button type="button" wire:click="clearComment('{{ $vehicle['id'] }}')" class="text-red-500 hover:text-red-700 print:hidden" aria-label="{{ __('Remove comment') }}">✕</button>
                                        </div>
                                    </td>
                                    <td class="border border-zinc-800 bg-orange-50 px-2 py-2 text-center text-xs text-orange-700 print:hidden dark:border-zinc-600 dark:bg-orange-500/10">{{ __('Comment') }}</td>
                                </tr>
                            @endif
                        @endforeach

                        {{-- Blank rows added with "Add vehicle / new row": choose a vehicle, then pull booker jobs onto it --}}
                        @foreach ($this->extraRows as $extraRow)
                            <tr wire:key="sheet-extra-{{ $extraRow['id'] }}" class="text-center" data-test="extra-row-{{ $extraRow['id'] }}">
                                <td class="border border-zinc-800 px-2 py-4 font-bold dark:border-zinc-600">{{ count($this->sheetRows) + $loop->iteration }}</td>
                                <td class="border border-zinc-800 px-2 py-2 font-bold dark:border-zinc-600 {{ $extraRow['vehicle'] ? ($plateColors[$extraRow['vehicle']['type']->value] ?? '') : '' }}">
                                    <select
                                        wire:change="setExtraRowVehicle('{{ $extraRow['id'] }}', $event.target.value)"
                                        class="w-full cursor-pointer rounded-md border border-dashed border-zinc-400 bg-transparent px-1 py-1 text-center font-bold focus:border-blue-500 focus:outline-none print:appearance-none print:border-0"
                                        aria-label="{{ __('Vehicle for the new row') }}"
                                        data-test="extra-row-vehicle-{{ $extraRow['id'] }}"
                                    >
                                        <option value="">{{ __('Choose a vehicle') }}</option>
                                        @foreach ($fleetForSelect as $fleetVehicle)
                                            @if (in_array($fleetVehicle['label'], $assignableVehicleLabels, true))
                                                <option value="{{ $fleetVehicle['label'] }}" @selected($extraRow['vehicle'] && $fleetVehicle['label'] === $extraRow['vehicle']['label'])>{{ $fleetVehicle['plate'] }} ({{ $fleetVehicle['type']->label() }})</option>
                                            @endif
                                        @endforeach
                                    </select>
                                </td>
                                <td class="border border-zinc-800 px-2 py-2 text-zinc-500 dark:border-zinc-600">#N/A</td>
                                <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600">{{ __('Choose driver') }}</td>
                                <td class="border border-zinc-800 px-2 py-2 dark:border-zinc-600"></td>
                                <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600">{{ __('Department/Section') }}</td>
                                <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600">K.{{ __('name') }}</td>
                                <td class="border border-zinc-800 bg-slate-50 px-2 py-2 print:hidden dark:border-zinc-600 dark:bg-zinc-800/60">
                                    <div class="flex flex-wrap items-center justify-center gap-1">
                                        <flux:button
                                            size="xs"
                                            class="border-blue-200! bg-blue-50! text-blue-700! dark:border-blue-500/40! dark:bg-blue-500/10! dark:text-blue-300!"
                                            wire:click="pickRequestForExtraRow('{{ $extraRow['id'] }}')"
                                            :disabled="$extraRow['vehicle'] === null"
                                            :title="$extraRow['vehicle'] === null ? __('Choose a vehicle first') : null"
                                            data-test="extra-row-pick-{{ $extraRow['id'] }}"
                                        >
                                            <span aria-hidden="true">📥</span> {{ __('Booker jobs') }}
                                        </flux:button>
                                        <flux:button size="xs" wire:click="removeExtraRow('{{ $extraRow['id'] }}')" :aria-label="__('Remove this row')" data-test="extra-row-remove-{{ $extraRow['id'] }}">
                                            <span aria-hidden="true">🗑️</span>
                                        </flux:button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @else
        {{-- Booker requests: status tabs, date chips, search, most urgent first --}}
        @php
            $requestTabs = [
                'all' => ['emoji' => '📋', 'label' => __('All requests')],
                'waiting' => ['emoji' => '⏳', 'label' => __('Waiting for a vehicle')],
                'dispatched' => ['emoji' => '🚗', 'label' => __('Arranged')],
                'completed' => ['emoji' => '🏁', 'label' => __('Trips finished')],
                'rejected' => ['emoji' => '❌', 'label' => __('Rejected')],
            ];
            $groupStatusPills = [
                'waiting' => ['label' => __('Approved (waiting for a vehicle)'), 'class' => 'border-blue-200 bg-blue-50 text-blue-700'],
                'partial' => ['label' => __('Partly arranged'), 'class' => 'border-violet-200 bg-violet-50 text-violet-700'],
                'pending' => ['label' => __('Waiting for department head approval'), 'class' => 'border-amber-200 bg-amber-50 text-amber-800'],
                'dispatched' => ['label' => __('Arranged'), 'class' => 'border-green-200 bg-green-50 text-green-700'],
                'completed' => ['label' => __('Trips finished'), 'class' => 'border-zinc-200 bg-zinc-100 text-zinc-700'],
                'rejected' => ['label' => __('Rejected'), 'class' => 'border-red-200 bg-red-50 text-red-700'],
                'cancelled' => ['label' => __('Cancelled'), 'class' => 'border-zinc-200 bg-zinc-50 text-zinc-500'],
            ];
            $todayDate = $today->toDateString();
            $tomorrowDate = $today->addDay()->toDateString();
        @endphp
        <div class="space-y-4 rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs sm:p-6 dark:border-zinc-700 dark:bg-zinc-900" data-test="booker-requests">
            {{-- Filters --}}
            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('Status') }}">
                @foreach ($requestTabs as $tabKey => $tab)
                    <button
                        type="button"
                        wire:key="request-tab-{{ $tabKey }}"
                        wire:click="$set('requestTab', '{{ $tabKey }}')"
                        aria-pressed="{{ $requestTab === $tabKey ? 'true' : 'false' }}"
                        @class([
                            'rounded-lg border px-3 py-1.5 text-sm font-semibold transition',
                            'border-slate-900 bg-slate-900 text-white dark:border-blue-600 dark:bg-blue-600' => $requestTab === $tabKey,
                            'border-zinc-200 text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-white/5' => $requestTab !== $tabKey,
                        ])
                        data-test="request-tab-{{ $tabKey }}"
                    >
                        <span aria-hidden="true">{{ $tab['emoji'] }}</span> {{ $tab['label'] }} ({{ $this->requestTabCounts[$tabKey] }})
                    </button>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @foreach (['all' => __('Every day'), 'today' => __('Today'), 'tomorrow' => __('Tomorrow')] as $dayKey => $dayLabel)
                    @php
                        $isActiveDay = match ($dayKey) {
                            'today' => $requestDate === $todayDate,
                            'tomorrow' => $requestDate === $tomorrowDate,
                            default => $requestDate === '',
                        };
                    @endphp
                    <button type="button" wire:key="request-day-{{ $dayKey }}" wire:click="setRequestDay('{{ $dayKey }}')" @class([
                        'rounded-full border px-3 py-1 text-xs font-semibold',
                        'border-blue-600 bg-blue-600 text-white' => $isActiveDay,
                        'border-zinc-300 text-zinc-600 hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-300' => ! $isActiveDay,
                    ]) data-test="request-day-{{ $dayKey }}">{{ $dayLabel }}</button>
                @endforeach
                <input type="date" wire:model.live="requestDate" class="h-8 rounded-lg border border-zinc-300 bg-white px-2 text-xs dark:border-zinc-600 dark:bg-zinc-800 dark:text-white dark:scheme-dark" aria-label="{{ __('Date of use') }}" data-test="request-date" />
                @if ($requestDate !== '')
                    <flux:button size="xs" variant="subtle" icon="x-mark" wire:click="$set('requestDate', '')" :aria-label="__('Clear date')" />
                @endif
                <div class="ms-auto w-full sm:w-80">
                    <flux:input size="sm" icon="magnifying-glass" wire:model.live.debounce.300ms="requestSearch" :placeholder="__('Search ID, requester, department, phone, plate, driver, destination')" data-test="request-search" />
                </div>
            </div>

            {{-- List --}}
            @if ($this->listedBookingGroups === [])
                <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-10 text-center dark:border-zinc-600" data-test="requests-empty">
                    <flux:text>{{ __('No requests match these filters.') }}</flux:text>
                </div>
            @else
                <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full min-w-260 text-sm" data-test="bookings-list">
                        <thead class="bg-slate-100 text-xs font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                            <tr>
                                <th scope="col" class="px-3 py-3 text-start">{{ __('Request ID') }}</th>
                                <th scope="col" class="px-3 py-3 text-start">{{ __('Date & time of use') }}</th>
                                <th scope="col" class="px-3 py-3 text-start">{{ __('Requester & department') }}</th>
                                <th scope="col" class="px-3 py-3 text-start">{{ __('Missions & destinations') }}</th>
                                <th scope="col" class="px-3 py-3 text-start">{{ __('Vehicle & driver arranged') }}</th>
                                <th scope="col" class="px-3 py-3 text-start">{{ __('Status') }}</th>
                                <th scope="col" class="px-3 py-3 text-end">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach ($this->listedBookingGroups as $group)
                                @php
                                    $request = $group['request'];
                                    $pill = $groupStatusPills[$group['status']];
                                    $arrangedParts = array_values(array_filter($group['parts'], fn (array $part): bool => $part['vehicle'] !== null));
                                @endphp
                                <tr wire:key="booking-group-{{ $group['id'] }}" class="align-top hover:bg-slate-50 dark:hover:bg-white/5" data-test="booking-group-{{ $group['id'] }}">
                                    <td class="px-3 py-3">
                                        <div class="font-bold text-blue-800 dark:text-blue-400">{{ $group['id'] }}</div>
                                        <div class="text-xs text-zinc-500">{{ __('Form submitted:') }} {{ \Illuminate\Support\Facades\Date::parse($request['created_at'])->format('H:i') }} · <x-booker.thai-date :date="$request['created_at']" /></div>
                                    </td>
                                    <td class="px-3 py-3 whitespace-nowrap">
                                        <div class="font-semibold text-zinc-900 dark:text-white">{{ $thaiShortDate(\Illuminate\Support\Facades\Date::parse($request['travel_date'])) }}</div>
                                        <div class="text-xs text-zinc-500">{{ $request['departure_time'] }}{{ $request['return_time'] ? ' - '.$request['return_time'] : '' }} {{ __('hrs.') }}</div>
                                        @if ($request['travel_date'] === $todayDate)
                                            <span class="mt-1 inline-block rounded bg-red-100 px-1.5 py-0.5 text-[11px] font-semibold text-red-700">{{ __('Today') }}</span>
                                        @elseif ($request['travel_date'] === $tomorrowDate)
                                            <span class="mt-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-800">{{ __('Tomorrow') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3">
                                        <div class="font-semibold text-zinc-900 dark:text-white">{{ $request['requester_name'] }}</div>
                                        <div class="text-xs text-zinc-500">{{ $request['requester_department'] ?? '-' }}</div>
                                        @if ($request['requester_phone'])
                                            <div class="text-xs text-zinc-500"><span aria-hidden="true">📞</span> {{ $request['requester_phone'] }}</div>
                                        @endif
                                    </td>
                                    <td class="max-w-96 px-3 py-3">
                                        <ol class="space-y-1">
                                            @foreach ($group['lines'] as $line)
                                                <li wire:key="booking-line-{{ $group['id'] }}-{{ $line['part_id'] }}-{{ $line['index'] }}" @class(['text-xs', 'text-green-700 dark:text-green-400' => $line['vehicle'] !== null, 'text-zinc-700 dark:text-zinc-300' => $line['vehicle'] === null])>
                                                    {{ $loop->iteration }}.
                                                    @if ($line['vehicle'] !== null)
                                                        <span aria-hidden="true">✓</span>
                                                    @endif
                                                    <span class="font-semibold">{{ $line['stop']['place'] }}</span> ({{ $line['stop']['detail'] }}{{ $line['stop']['time'] ? ' '.$line['stop']['time'] : '' }})
                                                </li>
                                            @endforeach
                                        </ol>
                                        <div class="mt-1 text-[11px] text-zinc-500"><span aria-hidden="true">🧑‍✈️</span> {{ __('Driver requested:') }} {{ $request['preferred_driver'] ?? __('Company driver requested') }}</div>
                                    </td>
                                    <td class="px-3 py-3">
                                        @forelse ($arrangedParts as $part)
                                            <div wire:key="arranged-{{ $part['id'] }}" class="mb-2 rounded-lg border border-green-200 bg-green-50/60 px-2 py-1.5 text-xs dark:border-green-500/30 dark:bg-green-500/10">
                                                <div class="font-semibold text-zinc-900 dark:text-white">🚗 {{ $part['vehicle'] }}</div>
                                                <div class="text-zinc-600 dark:text-zinc-300">👤 {{ $part['driver'] ?? '-' }}{{ count($group['parts']) > 1 ? ' · '.$part['id'] : '' }}</div>
                                                <div class="mt-1 flex flex-wrap gap-1">
                                                    <flux:button size="xs" wire:click="showTripOnSheet('{{ $part['id'] }}')" data-test="show-on-sheet-{{ $part['id'] }}">📊 {{ __('View on schedule') }}</flux:button>
                                                    @if ($part['status'] === BookingStatus::Approved)
                                                        <flux:button size="xs" wire:click="startMovingTrip('{{ $part['id'] }}')" data-test="move-{{ $part['id'] }}">🔄 {{ __('Move vehicle') }}</flux:button>
                                                    @endif
                                                    @if ($this->isTripEditable($part))
                                                        <flux:button size="xs" class="text-red-600!" wire:click="unassignTrip('{{ $part['id'] }}')" wire:confirm="{{ __('Take :id off this vehicle? It goes back to the requests waiting for a vehicle.', ['id' => $part['id']]) }}" data-test="unassign-from-list-{{ $part['id'] }}">✕ {{ __('Cancel arrangement') }}</flux:button>
                                                    @endif
                                                </div>
                                            </div>
                                        @empty
                                            <span class="text-xs text-zinc-400">{{ __('Vehicle not assigned yet') }}</span>
                                        @endforelse
                                    </td>
                                    <td class="px-3 py-3">
                                        <span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold whitespace-nowrap {{ $pill['class'] }}" data-test="group-status-{{ $group['id'] }}">{{ $pill['label'] }}</span>
                                    </td>
                                    <td class="px-3 py-3 text-end">
                                        <div class="flex flex-col items-end gap-1">
                                            @if (in_array($group['status'], ['waiting', 'partial'], true))
                                                <flux:button size="xs" variant="primary" wire:click="startAssigningRequest('{{ $group['id'] }}')" data-test="assign-{{ $group['id'] }}">⚡ {{ __('Put on the schedule') }}</flux:button>
                                            @endif
                                            <flux:button size="xs" wire:click="showRequestForm('{{ $group['id'] }}')" data-test="form-{{ $group['id'] }}">📄 {{ __('Form') }}</flux:button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    {{-- Put a request's jobs on a vehicle (from the request side), or move a dispatched part --}}
    @php
        $assigningGroup = $assigningRequestId ? collect($this->bookingGroups)->firstWhere('id', $assigningRequestId) : null;
        $vehicleStateStyles = [
            'free' => ['label' => __('Free'), 'class' => 'border-green-300 bg-green-50 text-green-800'],
            'finished' => ['label' => __('Finished, free now'), 'class' => 'border-emerald-300 bg-emerald-50 text-emerald-800'],
            'busy' => ['label' => __('Busy (overlapping time)'), 'class' => 'border-red-200 bg-red-50 text-red-700'],
            'unavailable' => ['label' => __('Not available'), 'class' => 'border-zinc-200 bg-zinc-100 text-zinc-500'],
        ];
    @endphp
    <flux:modal name="assign-to-vehicle" class="w-full max-w-3xl">
        @if ($assigningGroup)
            <div class="space-y-5" data-test="assign-to-vehicle">
                <div>
                    <flux:heading size="lg">{{ $movingTripId ? __('Move :id to another vehicle', ['id' => $movingTripId]) : __('Put :id on the vehicle schedule', ['id' => $assigningGroup['id']]) }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ $assigningGroup['request']['requester_name'] }} ({{ $assigningGroup['request']['requester_department'] ?? '-' }}) ·
                        {{ __('Schedule date:') }} <strong>{{ $thaiLongDate(\Illuminate\Support\Facades\Date::parse($assigningGroup['request']['travel_date'])) }}</strong>
                    </flux:text>
                </div>

                @unless ($movingTripId)
                    <div class="rounded-xl border border-zinc-200 p-3 dark:border-zinc-700">
                        <p class="mb-2 text-sm font-bold text-zinc-900 dark:text-white">1. {{ __('Tick the jobs to arrange (from one part at a time):') }}</p>
                        <ul class="space-y-1.5">
                            @foreach ($assigningGroup['lines'] as $line)
                                @php
                                    $lineValue = $line['part_id'].':'.$line['index'];
                                @endphp
                                <li wire:key="assign-line-{{ $lineValue }}">
                                    <label @class(['flex items-center gap-2 rounded-lg border px-3 py-2 text-sm', 'cursor-pointer border-zinc-200 hover:bg-blue-50/60 dark:border-zinc-700' => $line['vehicle'] === null, 'border-green-200 bg-green-50/60 text-green-800 dark:border-green-500/30 dark:bg-green-500/10' => $line['vehicle'] !== null])>
                                        @if ($line['vehicle'] === null)
                                            <input type="checkbox" wire:model.live="pickedStops" value="{{ $lineValue }}" class="size-4 rounded border-zinc-400 text-blue-600" data-test="assign-stop-{{ $lineValue }}" />
                                        @else
                                            <span aria-hidden="true">✓</span>
                                        @endif
                                        <span class="font-semibold">{{ $line['stop']['place'] }}</span>
                                        <span class="text-zinc-500">({{ $line['stop']['detail'] }}{{ $line['stop']['time'] ? ' '.$line['stop']['time'] : '' }} / {{ __(':count people', ['count' => $line['stop']['passengers']]) }})</span>
                                        @if ($line['vehicle'] !== null)
                                            <span class="ms-auto text-xs">{{ $line['vehicle'] }}</span>
                                        @endif
                                    </label>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endunless

                <div>
                    <p class="mb-2 text-sm font-bold text-zinc-900 dark:text-white">{{ $movingTripId ? '' : '2. ' }}{{ __('Click the vehicle to put the jobs on:') }}</p>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach ($this->assignableVehicleStates as $position => $vehicleState)
                            @php
                                $style = $vehicleStateStyles[$vehicleState['state']];
                                $canPick = in_array($vehicleState['state'], ['free', 'finished'], true);
                            @endphp
                            <button
                                type="button"
                                wire:key="assign-vehicle-{{ $vehicleState['vehicle']['id'] }}"
                                @if ($canPick) wire:click="assignToVehicle('{{ $vehicleState['vehicle']['label'] }}')" @else disabled @endif
                                title="{{ $vehicleState['note'] }}"
                                class="flex items-center justify-between gap-3 rounded-xl border px-4 py-3 text-start text-sm transition enabled:hover:-translate-y-0.5 enabled:hover:shadow-md disabled:cursor-not-allowed disabled:opacity-60 {{ $style['class'] }}"
                                data-test="assign-vehicle-{{ $vehicleState['vehicle']['id'] }}"
                            >
                                <span>
                                    <span class="block font-bold">{{ __('Vehicle no. :number', ['number' => $position + 1]) }} · {{ $vehicleState['vehicle']['plate'] }} ({{ $vehicleState['vehicle']['type']->label() }})</span>
                                    <span class="block text-xs opacity-80">{{ trans_choice(':count job|:count jobs', $vehicleState['trip_count']) }}</span>
                                </span>
                                <span class="rounded-full bg-white/70 px-2 py-0.5 text-xs font-semibold">{{ $style['label'] }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Official request form (all parts of the request) --}}
    <flux:modal name="request-form" class="w-full max-w-5xl">
        @if ($formRequest = $this->formRequest)
            <div class="max-h-[calc(100dvh-6rem)] overflow-y-auto bg-zinc-100 p-3 dark:bg-zinc-900" data-test="request-form">
                <x-booker.fm-document :booking-request="$formRequest" />
            </div>
        @endif
    </flux:modal>

    {{-- Pick a booker request (or some of its stops) to put on a vehicle --}}
    @php
        $fleetLabels = array_column(app(VehicleStore::class)->all(), 'label');
        $targetFleetVehicle = $targetVehicle ? collect(app(VehicleStore::class)->all())->firstWhere('label', $targetVehicle) : null;
        $targetPosition = $targetVehicle ? array_search($targetVehicle, $fleetLabels, true) + 1 : null;
        $waitingIds = array_column($this->waitingRequests, 'id');
        $pickTabs = [
            'waiting' => ['emoji' => '🚨', 'label' => __('All waiting for a vehicle')],
            'day' => ['emoji' => '📅', 'label' => __('Requests on this day')],
            'all' => ['emoji' => '📋', 'label' => __('All requests')],
        ];
    @endphp
    <flux:modal name="pick-booker-request" class="w-full max-w-3xl overflow-hidden p-0!" :closable="false">
        <div class="flex max-h-[calc(100dvh-2rem)] flex-col" data-test="pick-booker-request">
            {{-- Header --}}
            <header class="flex shrink-0 items-start justify-between gap-3 bg-linear-to-r from-blue-950 to-blue-800 px-5 py-4 text-white">
                <div class="flex min-w-0 items-start gap-3">
                    <span class="text-2xl" aria-hidden="true">📋</span>
                    <div class="min-w-0">
                        <h2 class="text-lg font-bold">{{ $targetVehicle ? __('Choose booker request jobs to put on this vehicle') : __('Choose booker request jobs') }}</h2>
                        <p class="text-sm text-blue-100">
                            @if ($targetFleetVehicle)
                                {{ __('Target:') }} <strong class="text-white">{{ __('Vehicle no. :number (:plate (:type))', ['number' => $targetPosition, 'plate' => $targetFleetVehicle['plate'], 'type' => $targetFleetVehicle['type']->label()]) }}</strong> |
                            @endif
                            {{ __('Schedule date:') }} <strong class="text-white">{{ $thaiShortDate($scheduleDay) }}</strong>
                        </p>
                    </div>
                </div>
                <flux:modal.close>
                    <flux:button size="sm" variant="ghost" icon="x-mark" class="border! border-white/30! text-white! hover:bg-white/15!" :aria-label="__('Close')" />
                </flux:modal.close>
            </header>

            {{-- Tabs --}}
            <div class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-zinc-200 bg-slate-50 px-5 py-3 dark:border-zinc-700 dark:bg-zinc-800/60">
                <nav class="flex flex-wrap gap-1 rounded-xl border border-zinc-200 bg-white p-1 dark:border-zinc-700 dark:bg-zinc-900" aria-label="{{ __('Requests') }}">
                    @foreach ($pickTabs as $tabKey => $tab)
                        <button
                            type="button"
                            wire:key="pick-tab-{{ $tabKey }}"
                            wire:click="$set('pickTab', '{{ $tabKey }}')"
                            aria-pressed="{{ $pickTab === $tabKey ? 'true' : 'false' }}"
                            @class([
                                'rounded-lg px-3 py-1.5 text-xs font-semibold transition',
                                'bg-blue-950 text-white shadow-sm' => $pickTab === $tabKey,
                                'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-white/10' => $pickTab !== $tabKey,
                            ])
                            data-test="pick-tab-{{ $tabKey }}"
                        >
                            <span aria-hidden="true">{{ $tab['emoji'] }}</span> {{ $tab['label'] }} ({{ $this->pickTabCounts[$tabKey] }})
                        </button>
                    @endforeach
                </nav>
                <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Requests not yet arranged: :count', ['count' => count($this->waitingRequests)]) }}</p>
            </div>

            {{-- Requests --}}
            <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                @forelse ($this->pickableRequests as $request)
                    @php
                        $isWaiting = in_array($request['id'], $waitingIds, true);
                        $requestStops = $this->stopsOfRequest($request);
                        $pickedHere = array_values(array_filter($pickedStops, fn (string $value): bool => \Illuminate\Support\Str::beforeLast($value, ':') === $request['id']));
                        $travelDay = \Illuminate\Support\Facades\Date::parse($request['travel_date']);
                    @endphp
                    <article wire:key="pick-{{ $request['id'] }}" @class([
                        'rounded-xl border p-4',
                        'border-blue-300 dark:border-blue-500/50' => $isWaiting,
                        'border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800/40' => ! $isWaiting,
                    ]) data-test="pick-request-{{ $request['id'] }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-base">
                                    <span class="font-bold text-blue-800 dark:text-blue-400">{{ $request['id'] }}</span>
                                    <span class="font-bold text-zinc-900 dark:text-white">{{ $request['requester_name'] }}</span>
                                    <span class="text-sm text-zinc-500">({{ __('Department:') }} {{ $request['requester_department'] ?? '-' }})</span>
                                </p>
                                @if ($request['parent_id'])
                                    <p class="text-xs text-zinc-500">{{ __('Part of request :id', ['id' => $request['parent_id']]) }}</p>
                                @endif
                                @if ($request['travel_date'] === $scheduleDate)
                                    <span class="mt-1 inline-flex items-center gap-1 rounded-md bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800 dark:bg-green-500/15 dark:text-green-300">
                                        <span aria-hidden="true">📅</span> {{ __('Matches the schedule date (:date)', ['date' => $thaiShortDate($travelDay)]) }}
                                    </span>
                                @endif
                            </div>
                            @if ($isWaiting)
                                <span class="rounded-full border border-blue-200 bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-700 dark:border-blue-500/40 dark:bg-blue-500/10 dark:text-blue-300">{{ __('Approved (waiting for a vehicle / confirmation)') }}</span>
                            @else
                                <span class="rounded-full border border-green-200 bg-green-50 px-3 py-1 text-xs font-semibold text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300">{{ __('Already on the schedule: :vehicle', ['vehicle' => $request['vehicle']]) }}</span>
                            @endif
                        </div>

                        <dl class="mt-3 grid gap-x-4 gap-y-2 rounded-lg border border-zinc-200 bg-slate-50 px-3 py-2.5 text-sm sm:grid-cols-3 dark:border-zinc-700 dark:bg-zinc-800/60">
                            <div><dt class="inline font-semibold"><span aria-hidden="true">📅</span> {{ __('Date of use:') }}</dt> <dd class="inline">{{ $thaiShortDate($travelDay) }}</dd></div>
                            <div><dt class="inline font-semibold"><span aria-hidden="true">⏰</span> {{ __('Time:') }}</dt> <dd class="inline">{{ $request['departure_time'] }}{{ $request['return_time'] ? ' - '.$request['return_time'] : '' }} {{ __('hrs.') }}</dd></div>
                            <div><dt class="inline font-semibold"><span aria-hidden="true">🧑‍✈️</span> {{ __('Driver requested:') }}</dt> <dd class="inline">{{ $request['preferred_driver'] ?? __('Company driver requested') }}</dd></div>
                            @if ($request['requester_phone'])
                                <div><dt class="inline font-semibold"><span aria-hidden="true">📞</span> {{ __('Phone:') }}</dt> <dd class="inline">{{ $request['requester_phone'] }}</dd></div>
                            @endif
                        </dl>

                        <div class="mt-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                                <p class="text-sm font-bold text-zinc-900 dark:text-white">
                                    <span aria-hidden="true">📍</span>
                                    {{ $isWaiting ? __('Jobs not yet arranged (:count jobs):', ['count' => count($requestStops)]) : __('Jobs (:count jobs):', ['count' => count($requestStops)]) }}
                                </p>
                                @if ($isWaiting)
                                    <div class="flex gap-1">
                                        <flux:button size="xs" class="border-blue-200! bg-blue-50! text-blue-700!" wire:click="pickAllStops('{{ $request['id'] }}')" data-test="pick-all-{{ $request['id'] }}">✓ {{ __('Select all (:count)', ['count' => count($requestStops)]) }}</flux:button>
                                        <flux:button size="xs" wire:click="clearPickedStops('{{ $request['id'] }}')">✕ {{ __('Clear') }}</flux:button>
                                    </div>
                                @endif
                            </div>
                            <ul class="space-y-2">
                                @foreach ($requestStops as $index => $stop)
                                    @php
                                        $stopValue = $request['id'].':'.$index;
                                        $isPicked = in_array($stopValue, $pickedHere, true);
                                    @endphp
                                    <li wire:key="pick-{{ $request['id'] }}-stop-{{ $index }}">
                                        <label @class([
                                            'flex flex-wrap items-center gap-2 rounded-lg border px-3 py-2.5 text-sm',
                                            'cursor-pointer hover:bg-blue-50/60 dark:hover:bg-blue-500/5' => $isWaiting,
                                            'border-blue-400 bg-blue-50 dark:border-blue-500/60 dark:bg-blue-500/10' => $isPicked,
                                            'border-zinc-200 bg-slate-50 dark:border-zinc-700 dark:bg-zinc-800/60' => ! $isPicked,
                                        ])>
                                            @if ($isWaiting)
                                                <input type="checkbox" wire:model.live="pickedStops" value="{{ $stopValue }}" class="size-4 rounded border-zinc-400 text-blue-600 focus:ring-blue-500" data-test="pick-stop-{{ $request['id'] }}-{{ $index }}" />
                                            @endif
                                            <span class="rounded-md bg-blue-100 px-2 py-0.5 text-xs font-semibold text-blue-800 dark:bg-blue-500/20 dark:text-blue-300">{{ __('Job no. :number', ['number' => $index + 1]) }}</span>
                                            @if ($stop['time'])
                                                <span class="rounded-md bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-700 dark:bg-red-500/15 dark:text-red-300"><span aria-hidden="true">⏰</span> {{ __(':time hrs.', ['time' => $stop['time']]) }}</span>
                                            @endif
                                            <span class="font-bold text-zinc-900 dark:text-white">{{ $stop['place'] }}</span>
                                            <span class="text-zinc-500">({{ $stop['detail'] }})</span>
                                            <span class="text-xs text-zinc-400 italic">[{{ $stop['time'] ? __(':time hrs. / :count people', ['time' => $stop['time'], 'count' => $stop['passengers']]) : __(':count people', ['count' => $stop['passengers']]) }}]</span>
                                        </label>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    </article>
                @empty
                    <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-10 text-center dark:border-zinc-600" data-test="pick-empty">
                        <flux:text>{{ $pickTab === 'day' ? __('No requests waiting for a vehicle on this day.') : __('Every request has a vehicle.') }}</flux:text>
                    </div>
                @endforelse
            </div>

            {{-- Footer --}}
            <footer class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-t border-zinc-200 bg-white px-5 py-3 dark:border-zinc-700 dark:bg-zinc-900">
                <p class="flex items-center gap-2 text-sm text-zinc-600 dark:text-zinc-300">
                    <span class="size-2 rounded-full bg-blue-600" aria-hidden="true"></span>
                    {{ __('Jobs selected:') }} <strong class="text-lg text-blue-700 dark:text-blue-400" data-test="picked-count">{{ count($pickedStops) }}</strong> {{ __('items') }}
                </p>
                <div class="flex gap-2">
                    <flux:modal.close>
                        <flux:button>{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="pullPickedStops" :disabled="$pickedStops === []" data-test="pull-picked-stops">
                        ✓ {{ $targetPosition ? __('Put the selected jobs on vehicle no. :number', ['number' => $targetPosition]) : __('Put the selected jobs on a vehicle') }}
                    </flux:button>
                </div>
            </footer>
        </div>
    </flux:modal>

    {{-- Row comment --}}
    <flux:modal name="row-comment" class="w-full max-w-md">
        <form wire:submit="saveComment" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Comment for this vehicle') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Shown under the vehicle on :date, also to the approver.', ['date' => $thaiShortDate($scheduleDay)]) }}</flux:text>
            </div>
            <flux:textarea wire:model="commentText" rows="3" :placeholder="__('e.g. Swapped with Champ on 29/10/2569')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-admin.dispatch-modal :booking-request="$this->selectedBookingRequest" :vehicles="$this->assignableVehicles" :drivers="$this->assignableDrivers" />
    <x-admin.submit-schedule-modal :schedules="$isSubmittingAllSchedules ? $this->draftSchedules : array_filter([$this->selectedBookingRequest])" />
</section>
