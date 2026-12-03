<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Livewire\BookingDispatchList;
use App\Services\ApproverScope;
use App\Services\BookingAssignmentChecker;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;

/**
 * Approver Portal: decide pending vehicle requests (approve without a vehicle, or reject
 * with a reason) and look back at the requests already decided. A department head sees
 * and decides only the requests made for their own department.
 *
 * The admin team assigns the vehicle and driver afterwards on the vehicle schedule page.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 *
 * @property-read list<BookingRequest> $pendingRequests
 * @property-read list<BookingRequest> $decidedRequests
 * @property-read list<array{date: string, vehicle_count: int, approver: ?string, confirmed_at: ?string, note: ?string}> $approvedScheduleDays
 * @property-read list<BookingRequest> $viewedScheduleTrips
 * @property-read array<string, array{id: string, plate: string}> $vehiclesByLabel
 * @property-read list<array{date: string, trips: list<BookingRequest>, submitted_by: ?string, submitted_at: ?string, round: int}> $daysAwaitingReview
 * @property-read array<string, array<'vehicle'|'driver', string>> $reviewProblems
 * @property-read string|null $approverDepartment
 */
new #[Title('Approve requests')] class extends BookingDispatchList {
    /**
     * Which tab of the portal is open: vehicle "schedules" awaiting confirmation (Head of Admin only),
     * "pending" requests, or the decided "history".
     */
    #[Url(as: 'tab', except: 'pending')]
    public string $tab = 'pending';

    /**
     * The approved day open in the "view schedule" modal (Y-m-d).
     */
    public ?string $viewedScheduleDate = null;

    /**
     * The day whose schedule is being approved or returned (Y-m-d).
     */
    public ?string $reviewDate = null;

    /**
     * The trips (id => updated_at) shown when the decision started, to catch changes made meanwhile.
     *
     * @var array<string, string>
     */
    public array $reviewSnapshot = [];

    public string $reviewNote = '';

    public string $changeComment = '';

    public string $rejectionReason = '';

    /**
     * The portal has no search or filters, so ignore any left in an old link.
     */
    public function mount(): void
    {
        $this->reset('search', 'statusFilter', 'dateFrom', 'dateTo');

        if (! in_array($this->tab, $this->availableTabs(), true)) {
            $this->tab = 'pending';
        }
    }

    /**
     * The tabs the signed-in user may open; the schedule tab keeps its Head of Admin permission.
     *
     * @return list<string>
     */
    protected function availableTabs(): array
    {
        return Gate::allows('review-vehicle-schedules')
            ? ['schedules', 'pending', 'history']
            : ['pending', 'history'];
    }

    /**
     * Only the requests made for the approver's own department; none for people who are not approvers.
     *
     * @return list<BookingRequest>
     */
    protected function loadBookingRequests(): array
    {
        return app(ApproverScope::class)->requestsFor(auth()->user());
    }

    /**
     * The department whose requests the signed-in approver decides (null when they decide none).
     */
    #[Computed]
    public function approverDepartment(): ?string
    {
        return app(ApproverScope::class)->departmentOf(auth()->user());
    }

    /**
     * Open a request only when it belongs to the approver's department.
     *
     * @return BookingRequest
     */
    protected function selectBookingRequestOrFail(string $id): array
    {
        $bookingRequest = parent::selectBookingRequestOrFail($id);

        abort_unless(app(ApproverScope::class)->canDecide(auth()->user(), $bookingRequest), 404);

        return $bookingRequest;
    }

    /**
     * The open request, as long as it still belongs to the approver's department.
     *
     * @return BookingRequest
     */
    protected function selectedBookingRequestOrFail(): array
    {
        $bookingRequest = parent::selectedBookingRequestOrFail();

        abort_unless(app(ApproverScope::class)->canDecide(auth()->user(), $bookingRequest), 404);

        return $bookingRequest;
    }

    /**
     * Requests waiting for a decision, soonest trip first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function pendingRequests(): array
    {
        $pending = array_values(array_filter(
            $this->bookingRequests,
            fn (array $bookingRequest): bool => $bookingRequest['status'] === BookingStatus::Pending,
        ));

        usort($pending, fn (array $first, array $second): int => [$first['travel_date'], $first['departure_time']] <=> [$second['travel_date'], $second['departure_time']]);

        return $pending;
    }

    /**
     * Requests that have been approved or rejected, latest decision first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function decidedRequests(): array
    {
        $decided = array_values(array_filter(
            $this->bookingRequests,
            fn (array $bookingRequest): bool => $bookingRequest['status'] !== BookingStatus::Pending && $bookingRequest['approver_name'] !== null,
        ));

        usort($decided, fn (array $first, array $second): int => strcmp((string) $second['decided_at'], (string) $first['decided_at']));

        return $decided;
    }

    /**
     * Days whose vehicle schedule the Head of Admin approved (sent to the drivers), latest day first.
     *
     * @return list<array{date: string, vehicle_count: int, approver: ?string, confirmed_at: ?string, note: ?string}>
     */
    #[Computed]
    public function approvedScheduleDays(): array
    {
        $days = [];

        foreach ($this->approvedScheduleTrips() as $trip) {
            $approval = collect($trip['review_log'])->last(fn (array $entry): bool => $entry['status'] === ScheduleReviewStatus::Approved);
            $day = $days[$trip['travel_date']] ?? ['date' => $trip['travel_date'], 'vehicles' => [], 'approver' => null, 'confirmed_at' => null, 'note' => null];

            $day['vehicles'][$trip['vehicle']] = true;

            if ($approval !== null && ($day['confirmed_at'] === null || $approval['at'] > $day['confirmed_at'])) {
                $day['approver'] = $approval['by'];
                $day['confirmed_at'] = $approval['at'];
                $day['note'] = $approval['note'];
            }

            $days[$trip['travel_date']] = $day;
        }

        krsort($days);

        return array_values(array_map(fn (array $day): array => [
            'date' => $day['date'],
            'vehicle_count' => count($day['vehicles']),
            'approver' => $day['approver'],
            'confirmed_at' => $day['confirmed_at'],
            'note' => $day['note'],
        ], $days));
    }

    /**
     * The approved trips of the day open in the "view schedule" modal, earliest first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function viewedScheduleTrips(): array
    {
        $trips = array_values(array_filter(
            $this->approvedScheduleTrips(),
            fn (array $trip): bool => $trip['travel_date'] === $this->viewedScheduleDate,
        ));

        usort($trips, fn (array $first, array $second): int => strcmp($first['departure_time'], $second['departure_time']));

        return $trips;
    }

    /**
     * Fleet vehicles keyed by the label saved on trips ("model · plate").
     *
     * @return array<string, array{id: string, plate: string}>
     */
    #[Computed]
    public function vehiclesByLabel(): array
    {
        return collect(app(VehicleStore::class)->all())
            ->mapWithKeys(fn (array $vehicle): array => [$vehicle['label'] => ['id' => $vehicle['id'], 'plate' => $vehicle['plate']]])
            ->all();
    }

    /**
     * Open one approved day's vehicle schedule.
     */
    public function showScheduleDay(string $date): void
    {
        abort_unless(in_array($date, array_column($this->approvedScheduleDays, 'date'), true), 404);

        $this->viewedScheduleDate = $date;
        unset($this->viewedScheduleTrips);

        Flux::modal('approved-schedule-day')->show();
    }

    /**
     * Dispatched or completed trips whose schedule has been approved.
     *
     * @return list<BookingRequest>
     */
    protected function approvedScheduleTrips(): array
    {
        return array_values(array_filter(
            app(BookingRequestStore::class)->forScheduleReview(),
            fn (array $trip): bool => $trip['schedule_review'] === ScheduleReviewStatus::Approved
                && in_array($trip['status'], [BookingStatus::Approved, BookingStatus::Completed], true),
        ));
    }

    /**
     * Days whose vehicle schedule the admin team sent for review, soonest first.
     *
     * @return list<array{date: string, trips: list<BookingRequest>, submitted_by: ?string, submitted_at: ?string, round: int}>
     */
    #[Computed]
    public function daysAwaitingReview(): array
    {
        $days = [];

        foreach (app(BookingRequestStore::class)->activeSchedules(ScheduleReviewStatus::PendingReview) as $trip) {
            $days[$trip['travel_date']][] = $trip;
        }

        ksort($days);

        return array_values(array_map(function (array $trips, string $date): array {
            $submissions = collect($trips)
                ->flatMap(fn (array $trip): array => $trip['review_log'])
                ->filter(fn (array $entry): bool => $entry['status'] === ScheduleReviewStatus::PendingReview)
                ->sortBy('at');

            return [
                'date' => $date,
                'trips' => $trips,
                'submitted_by' => $submissions->last()['by'] ?? null,
                'submitted_at' => $submissions->last()['at'] ?? null,
                'round' => collect($trips)->map(fn (array $trip): int => count(array_filter($trip['review_log'], fn (array $entry): bool => $entry['status'] === ScheduleReviewStatus::PendingReview)))->max() ?? 1,
            ];
        }, $days, array_keys($days)));
    }

    /**
     * Problems (unavailable or double-booked vehicle / driver) with trips waiting for review, keyed by request id.
     *
     * @return array<string, array<'vehicle'|'driver', string>>
     */
    #[Computed]
    public function reviewProblems(): array
    {
        $problems = [];

        foreach ($this->daysAwaitingReview as $day) {
            foreach ($day['trips'] as $trip) {
                $found = app(BookingAssignmentChecker::class)->problems($trip, (string) $trip['vehicle'], (string) $trip['driver'], $trip['departure_time'], $trip['return_time']);

                if ($found !== []) {
                    $problems[$trip['id']] = $found;
                }
            }
        }

        return $problems;
    }

    /**
     * Ask for confirmation before approving every trip of a day's schedule.
     */
    public function startDayApproval(string $date): void
    {
        $this->startDayReview($date);
        $this->reviewNote = '';

        Flux::modal('confirm-day-approval')->show();
    }

    /**
     * Approve the day's schedule and release its trips to their drivers.
     */
    public function approveDay(): void
    {
        $trips = $this->tripsUnderReview('reviewNote');

        if ($trips === null) {
            return;
        }

        if (array_intersect_key($this->reviewProblems, array_flip(array_column($trips, 'id'))) !== []) {
            $this->addError('reviewNote', __('Fix the problems with this schedule first, or ask the admin team to change it.'));

            return;
        }

        $this->validate(['reviewNote' => ['nullable', 'string', 'max:255']], attributes: ['reviewNote' => __('note')]);

        foreach ($trips as $trip) {
            app(BookingRequestStore::class)->approveSchedule($trip['id'], auth()->user(), filled($this->reviewNote) ? trim($this->reviewNote) : null);
        }

        $this->finishDayReview('confirm-day-approval');

        Flux::toast(variant: 'success', text: __('The vehicle schedule for :date is approved and sent to the drivers.', ['date' => $this->thaiShortDate((string) $this->reviewDate)]));
    }

    /**
     * Ask for the comment before returning a day's schedule to the admin team.
     */
    public function startDayChangeRequest(string $date): void
    {
        $this->startDayReview($date);
        $this->changeComment = '';

        Flux::modal('request-day-changes')->show();
    }

    /**
     * Return every trip of the day's schedule to the admin team with the comment.
     */
    public function requestDayChanges(): void
    {
        $trips = $this->tripsUnderReview('changeComment');

        if ($trips === null) {
            return;
        }

        $this->validate(['changeComment' => ['required', 'string', 'max:500']], attributes: ['changeComment' => __('reason for changes')]);

        foreach ($trips as $trip) {
            app(BookingRequestStore::class)->requestScheduleChanges($trip['id'], auth()->user(), trim($this->changeComment));
        }

        $this->finishDayReview('request-day-changes');

        Flux::toast(variant: 'warning', text: __('The vehicle schedule for :date was returned to the admin team for changes.', ['date' => $this->thaiShortDate((string) $this->reviewDate)]));
    }

    /**
     * Remember which trips (and which version of them) the reviewer is deciding on.
     */
    protected function startDayReview(string $date): void
    {
        Gate::authorize('review-vehicle-schedules');

        $day = collect($this->daysAwaitingReview)->firstWhere('date', $date);

        abort_if($day === null, 403);

        $this->reviewDate = $date;
        $this->reviewSnapshot = array_column($day['trips'], 'updated_at', 'id');
        $this->resetErrorBag();
    }

    /**
     * The trips being decided, or null (with an error) when the schedule changed in the meantime.
     *
     * @return list<BookingRequest>|null
     */
    protected function tripsUnderReview(string $errorField): ?array
    {
        Gate::authorize('review-vehicle-schedules');

        abort_if($this->reviewDate === null, 403);

        unset($this->daysAwaitingReview, $this->reviewProblems);

        $trips = collect($this->daysAwaitingReview)->firstWhere('date', $this->reviewDate)['trips'] ?? [];

        if ($trips === [] || array_column($trips, 'updated_at', 'id') != $this->reviewSnapshot) {
            $this->addError($errorField, __('This schedule changed in the meantime. Please check it again.'));

            return null;
        }

        return $trips;
    }

    /**
     * Close the decision modal and forget the day under review.
     */
    protected function finishDayReview(string $modal): void
    {
        $this->refreshBookingRequests();

        Flux::modal($modal)->close();

        $this->reviewSnapshot = [];
    }

    protected function thaiShortDate(string $date): string
    {
        $day = Date::parse($date);

        return $day->translatedFormat('j M').' '.($day->year + 543);
    }

    /**
     * Approve a pending request. The admin team assigns the vehicle and driver later.
     */
    public function approveRequest(string $id): void
    {
        Gate::authorize('approve-booking-requests');

        $bookingRequest = $this->selectBookingRequestOrFail($id);

        abort_unless($bookingRequest['status'] === BookingStatus::Pending, 403);

        app(BookingRequestStore::class)->approveRequest($bookingRequest['id'], auth()->user());

        $this->refreshBookingRequests();

        Flux::modal('booking-request-detail')->close();
        Flux::toast(variant: 'success', text: __('Request :id approved. The admin team will assign a vehicle and driver.', ['id' => $bookingRequest['id']]));
    }

    /**
     * Open the rejection modal for a pending request; only an approver may reject.
     */
    public function startRejection(string $id): void
    {
        Gate::authorize('approve-booking-requests');

        $bookingRequest = $this->selectBookingRequestOrFail($id);

        abort_unless($bookingRequest['status'] === BookingStatus::Pending, 403);

        $this->rejectionReason = '';
        $this->resetErrorBag();

        Flux::modal('confirm-rejection')->show();
    }

    /**
     * Reject the open pending request; the reason is required and shown to the booker.
     */
    public function rejectBookingRequest(): void
    {
        Gate::authorize('approve-booking-requests');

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
     * Forget cached lists after a decision.
     */
    protected function refreshBookingRequests(): void
    {
        parent::refreshBookingRequests();

        unset($this->pendingRequests, $this->decidedRequests, $this->daysAwaitingReview, $this->reviewProblems, $this->approvedScheduleDays);
    }
}; ?>

@php
    $missionRows = function (array $bookingRequest): array {
        if ($bookingRequest['stops'] !== []) {
            return $bookingRequest['stops'];
        }

        return [[
            'detail' => $bookingRequest['purpose'],
            'time' => $bookingRequest['departure_time'],
            'passengers' => $bookingRequest['passengers'],
            'place' => $bookingRequest['destination'],
        ]];
    };

    $longThaiDate = fn (string $date): string => \Illuminate\Support\Facades\Date::parse($date)->translatedFormat('j F').' '.__('B.E.').' '.(\Illuminate\Support\Facades\Date::parse($date)->year + 543);

    $statusPill = function (array $bookingRequest): array {
        $status = $bookingRequest['status'];

        if ($status === BookingStatus::Approved) {
            return $bookingRequest['vehicle'] === null
                ? ['label' => __('Approved (awaiting vehicle assignment)'), 'class' => 'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300']
                : ['label' => __('Vehicle assigned (dispatch schedule)'), 'class' => 'border-green-200 bg-green-50 text-green-700 dark:border-green-500/30 dark:bg-green-500/10 dark:text-green-300'];
        }

        return match ($status) {
            BookingStatus::Rejected => ['label' => $status->label(), 'class' => 'border-red-200 bg-red-50 text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300'],
            BookingStatus::Completed => ['label' => $status->label(), 'class' => 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300'],
            default => ['label' => $status->label(), 'class' => 'border-zinc-200 bg-zinc-50 text-zinc-600 dark:border-zinc-600 dark:bg-zinc-500/10 dark:text-zinc-300'],
        };
    };

    $driverLine = fn (array $bookingRequest): string => $bookingRequest['driver']
        ?? __(':name (requested)', ['name' => $bookingRequest['preferred_driver'] ?? __('Company driver requested')]);
@endphp

<section class="approver-theme flex w-full flex-col gap-6">
    <x-approver.portal-header :current-tab="$tab" />

    @if ($tab !== 'schedules')
        {{-- Whose requests the approver decides: their own department only --}}
        @if ($this->approverDepartment)
            <flux:callout class="mx-auto w-full max-w-5xl" variant="secondary" icon="building-office" data-test="approver-department"
                :heading="__('You approve the requests of :department only.', ['department' => $this->approverDepartment])" />
        @else
            <flux:callout class="mx-auto w-full max-w-5xl" variant="warning" icon="exclamation-triangle" data-test="not-an-approver"
                :heading="__('Your account cannot approve requests. Only an active department head (approver) with a department can approve that department\'s requests.')" />
        @endif
    @endif

    @if ($tab === 'schedules')
        {{-- Vehicle schedules awaiting confirmation, one card per day --}}
        @if ($this->daysAwaitingReview === [])
            <div class="mx-auto flex w-full max-w-xl flex-col items-center gap-3 rounded-2xl border border-zinc-200 bg-white px-8 py-12 text-center shadow-xs dark:border-zinc-700 dark:bg-zinc-900" data-test="schedules-tab">
                <span class="text-5xl" aria-hidden="true">📊</span>
                <flux:heading size="lg">{{ __('No vehicle schedules are waiting for confirmation') }}</flux:heading>
                <flux:text>{{ __('Every vehicle schedule has been confirmed, or the admin team has not sent one yet. When they send a schedule for review, it appears here for you to check and confirm before it goes to the drivers.') }}</flux:text>
            </div>
        @else
            @php
                $fleet = app(VehicleStore::class)->all();
                $plateColors = ['sedan' => 'bg-yellow-100 dark:bg-yellow-500/20', 'suv' => 'bg-yellow-100 dark:bg-yellow-500/20', 'van' => 'bg-green-100 dark:bg-green-500/20', 'pickup' => 'bg-sky-100 dark:bg-sky-500/20'];
            @endphp
            <div class="space-y-6" data-test="schedules-tab">
                @foreach ($this->daysAwaitingReview as $day)
                    @php
                        $dayTrips = array_values(array_filter(
                            app(BookingRequestStore::class)->forScheduleReview(),
                            fn (array $trip): bool => $trip['travel_date'] === $day['date'] && in_array($trip['status'], [BookingStatus::Approved, BookingStatus::Completed], true),
                        ));
                        usort($dayTrips, fn (array $first, array $second): int => strcmp($first['departure_time'], $second['departure_time']));
                        $notes = app(\App\Contracts\ScheduleSheetStore::class)->forDate($day['date']);
                        $rows = [];
                        foreach ($fleet as $vehicle) {
                            $vehicleTrips = array_values(array_filter($dayTrips, fn (array $trip): bool => $trip['vehicle'] === $vehicle['label']));
                            foreach ($vehicleTrips ?: [null] as $trip) {
                                $rows[] = ['vehicle' => $vehicle, 'trip' => $trip];
                            }
                        }
                        $usedVehicles = count(array_unique(array_column($dayTrips, 'vehicle')));
                        $submittedAt = $day['submitted_at'] ? \Illuminate\Support\Facades\Date::parse($day['submitted_at']) : null;
                        $dayHasProblems = array_intersect_key($this->reviewProblems, array_flip(array_column($day['trips'], 'id'))) !== [];
                        $clock = fn (?string $time): string => $time ? str_replace(':', '.', $time) : '';
                    @endphp
                    <article wire:key="review-day-{{ $day['date'] }}" class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs sm:p-6 dark:border-zinc-700 dark:bg-zinc-900" data-test="review-day-{{ $day['date'] }}">
                        <header class="mb-4 flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 class="flex flex-wrap items-center gap-2 text-lg font-bold text-zinc-900 dark:text-white">
                                    <span aria-hidden="true">📋</span>
                                    {{ __('Vehicle schedule for :date', ['date' => $longThaiDate($day['date'])]) }}
                                    <span class="rounded-full border border-amber-300 bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-800 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-300">
                                        ⏳ {{ __('Sent by the admin team for review and confirmation') }}
                                    </span>
                                    @if ($day['round'] > 1)
                                        <flux:badge size="sm" color="zinc">{{ __('Round :round', ['round' => $day['round']]) }}</flux:badge>
                                    @endif
                                </h2>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('Sent by:') }} <strong class="text-zinc-800 dark:text-white">{{ $day['submitted_by'] ?? '-' }}</strong>
                                    | {{ __('Sent at:') }} <strong class="text-zinc-800 dark:text-white">{{ $submittedAt ? __(':time hrs.', ['time' => $submittedAt->format('H:i')]) : '-' }}</strong>
                                    | {{ __('Vehicles in the schedule: :count', ['count' => $usedVehicles]) }}
                                </p>
                            </div>
                            <span class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 text-xs font-semibold text-blue-800 dark:border-blue-500/40 dark:bg-blue-500/10 dark:text-blue-300">
                                ⚠️ {{ __('Drivers will not see these jobs until you confirm below') }}
                            </span>
                        </header>

                        <div class="overflow-x-auto rounded-lg border border-zinc-300 dark:border-zinc-700">
                            <table class="w-full min-w-200 border-collapse text-sm">
                                <thead class="bg-zinc-200 text-xs font-bold text-zinc-800 dark:bg-zinc-800 dark:text-zinc-200">
                                    <tr>
                                        <th scope="col" class="border border-zinc-300 px-3 py-2.5 dark:border-zinc-700">{{ __('No.') }}</th>
                                        <th scope="col" class="border border-zinc-300 px-3 py-2.5 dark:border-zinc-700">{{ __('Licence plate') }}</th>
                                        <th scope="col" class="border border-zinc-300 px-3 py-2.5 dark:border-zinc-700">{{ __('Code') }}</th>
                                        <th scope="col" class="border border-zinc-300 px-3 py-2.5 dark:border-zinc-700">{{ __('Vehicle driver') }}</th>
                                        <th scope="col" class="border border-zinc-300 px-3 py-2.5 dark:border-zinc-700">{{ __('Time') }}</th>
                                        <th scope="col" class="border border-zinc-300 px-3 py-2.5 dark:border-zinc-700">{{ __('Department/Section') }}</th>
                                        <th scope="col" class="border border-zinc-300 px-3 py-2.5 dark:border-zinc-700">{{ __('Booker') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $row)
                                        @php
                                            $vehicle = $row['vehicle'];
                                            $trip = $row['trip'];
                                            $problems = $trip ? ($this->reviewProblems[$trip['id']] ?? []) : [];
                                            $comment = $notes[$vehicle['id']]['comment'] ?? null;
                                            $isLastRowOfVehicle = ($rows[$loop->index + 1]['vehicle']['id'] ?? null) !== $vehicle['id'];
                                        @endphp
                                        <tr wire:key="review-{{ $day['date'] }}-{{ $vehicle['id'] }}-{{ $trip['id'] ?? 'empty' }}" class="text-center">
                                            <td class="border border-zinc-300 px-3 py-2.5 font-semibold dark:border-zinc-700">{{ $loop->iteration }}</td>
                                            <td class="border border-zinc-300 px-3 py-2.5 font-bold text-zinc-900 dark:border-zinc-700 dark:text-white {{ $plateColors[$vehicle['type']->value] ?? '' }}">{{ $vehicle['plate'] }}</td>
                                            <td class="border border-zinc-300 px-3 py-2.5 font-mono text-xs dark:border-zinc-700">{{ $trip ? $vehicle['id'] : '#N/A' }}</td>
                                            @if ($trip)
                                                <td class="border border-zinc-300 px-3 py-2.5 text-start font-semibold dark:border-zinc-700">
                                                    {{ $trip['driver'] }}
                                                    @foreach ($problems as $problem)
                                                        <div class="mt-0.5 text-xs font-normal text-red-600 dark:text-red-400">⚠️ {{ $problem }}</div>
                                                    @endforeach
                                                </td>
                                                <td class="border border-zinc-300 px-3 py-2.5 font-semibold dark:border-zinc-700">{{ $clock($trip['departure_time']) }}{{ $trip['return_time'] ? ' / '.$clock($trip['return_time']) : '' }}</td>
                                                <td class="border border-zinc-300 px-3 py-2.5 text-xs dark:border-zinc-700">{{ $trip['requester_department'] ?? '-' }}</td>
                                                <td class="border border-zinc-300 px-3 py-2.5 font-semibold text-blue-800 dark:border-zinc-700 dark:text-blue-400">
                                                    K.{{ $trip['requester_name'] }}
                                                    <div class="font-mono text-[11px] font-normal text-zinc-400">{{ $trip['id'] }}</div>
                                                </td>
                                            @else
                                                <td class="border border-zinc-300 px-3 py-2.5 text-zinc-400 dark:border-zinc-700">-</td>
                                                <td class="border border-zinc-300 px-3 py-2.5 text-zinc-400 dark:border-zinc-700">-</td>
                                                <td class="border border-zinc-300 px-3 py-2.5 text-zinc-400 dark:border-zinc-700">-</td>
                                                <td class="border border-zinc-300 px-3 py-2.5 text-zinc-400 dark:border-zinc-700">-</td>
                                            @endif
                                        </tr>
                                        @if ($trip)
                                            <tr wire:key="review-{{ $day['date'] }}-{{ $trip['id'] }}-plan">
                                                <td colspan="7" class="border border-zinc-300 bg-slate-50 px-3 py-2 text-xs text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-300">
                                                    <span class="font-semibold"><span aria-hidden="true">📍</span> {{ __('Route and mission plan:') }}</span>
                                                    {{ collect($missionRows($trip))->map(fn (array $line): string => $line['place'].' ('.$line['detail'].($line['time'] ? ' '.__(':time hrs.', ['time' => $line['time']]) : '').' / '.__(':count people', ['count' => $line['passengers']]).')')->join(' / ') }}
                                                </td>
                                            </tr>
                                        @endif
                                        @if ($isLastRowOfVehicle && ($comment || $vehicle['notes']))
                                            <tr wire:key="review-{{ $day['date'] }}-{{ $vehicle['id'] }}-comment">
                                                <td colspan="7" class="border border-zinc-300 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-zinc-700 dark:bg-amber-500/10 dark:text-amber-300">
                                                    <span aria-hidden="true">💬</span> <span class="font-semibold">{{ __('Note / comment:') }}</span>
                                                    {{ collect([$comment, $vehicle['notes']])->filter()->join(' · ') }}
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-5 rounded-xl border border-zinc-200 bg-slate-50 p-4 dark:border-zinc-700 dark:bg-zinc-800/60">
                            <h3 class="flex items-center gap-2 text-sm font-bold text-zinc-900 dark:text-white">
                                <span aria-hidden="true">✍️</span> {{ __('Signature to review and confirm the vehicle schedule (:date)', ['date' => $this->thaiShortDate($day['date'])]) }}
                            </h3>
                            <div class="mt-3 max-w-sm space-y-1.5">
                                <label for="schedule-signature-{{ $day['date'] }}" class="text-xs font-semibold text-zinc-600 dark:text-zinc-300">{{ __('Approver full name / position:') }}</label>
                                <flux:input id="schedule-signature-{{ $day['date'] }}" :value="auth()->user()->name" readonly size="sm" />
                            </div>
                            @if ($dayHasProblems)
                                <p class="mt-3 text-sm font-semibold text-red-600 dark:text-red-400">⚠️ {{ __('Some trips clash with another trip or use an unavailable vehicle or driver. Send the schedule back to the admin team to fix them.') }}</p>
                            @endif
                            <div class="mt-4 flex flex-wrap justify-end gap-3">
                                <flux:button
                                    class="border-red-300! text-red-600! hover:bg-red-50! dark:border-red-500/50! dark:text-red-400!"
                                    wire:click="startDayChangeRequest('{{ $day['date'] }}')"
                                    data-test="return-day-{{ $day['date'] }}"
                                >
                                    <span aria-hidden="true">💬</span> {{ __('Send back to the admin team') }}
                                </flux:button>
                                <flux:button
                                    variant="primary"
                                    class="[--color-accent:var(--color-emerald-600)]"
                                    wire:click="startDayApproval('{{ $day['date'] }}')"
                                    data-test="approve-day-{{ $day['date'] }}"
                                >
                                    ✓ {{ __('Confirm and approve the vehicle schedule (send to drivers now)') }}
                                </flux:button>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    @elseif ($tab === 'pending')
        {{-- Requests awaiting approval --}}
        @if ($this->pendingRequests === [])
            <div class="mx-auto flex w-full max-w-xl flex-col items-center gap-3 rounded-2xl border border-zinc-200 bg-white px-8 py-12 text-center shadow-xs dark:border-zinc-700 dark:bg-zinc-900" data-test="pending-empty">
                <span class="text-5xl" aria-hidden="true">⏳</span>
                <flux:heading size="lg">{{ __('No requests are waiting for approval') }}</flux:heading>
                <flux:text>{{ __('New vehicle requests from bookers will appear here for you to approve or reject.') }}</flux:text>
            </div>
        @else
            <div class="mx-auto grid w-full max-w-5xl gap-6 lg:grid-cols-2" data-test="pending-requests">
                @foreach ($this->pendingRequests as $bookingRequest)
                    @php
                        $submittedAt = \Illuminate\Support\Facades\Date::parse($bookingRequest['created_at']);
                        $rows = $missionRows($bookingRequest);
                    @endphp
                    <article wire:key="pending-{{ $bookingRequest['id'] }}" class="flex flex-col rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs sm:p-6 dark:border-zinc-700 dark:bg-zinc-900">
                        {{-- Card header --}}
                        <header class="flex items-start justify-between gap-3 border-b border-zinc-200 pb-4 dark:border-zinc-700">
                            <div>
                                <h2 class="text-lg font-bold text-blue-800 dark:text-blue-400">{{ $bookingRequest['id'] }}</h2>
                                <p class="text-sm text-zinc-500">
                                    {{ __('Form submitted:') }}
                                    <span class="font-semibold text-zinc-800 dark:text-white">{{ __(':time hrs.', ['time' => $submittedAt->format('H:i')]) }}</span>
                                    (<x-booker.thai-date :date="$bookingRequest['created_at']" />)
                                </p>
                            </div>
                            <flux:button
                                size="xs"
                                icon="document-text"
                                class="border-blue-200! bg-blue-50! text-blue-700! hover:bg-blue-100! dark:border-blue-500/40! dark:bg-blue-500/10! dark:text-blue-300!"
                                wire:click="showBookingRequest('{{ $bookingRequest['id'] }}')"
                                :aria-label="__('View :id', ['id' => $bookingRequest['id']])"
                            >
                                {{ __('Form') }}
                            </flux:button>
                        </header>

                        {{-- Request details --}}
                        <dl class="divide-y divide-zinc-100 py-3 text-sm dark:divide-zinc-800">
                            <div class="flex justify-between gap-4 py-2">
                                <dt class="shrink-0 text-zinc-500">{{ __('Vehicle requester') }}:</dt>
                                <dd class="text-end font-semibold text-zinc-900 dark:text-white">
                                    {{ $bookingRequest['requester_name'] }}{{ $bookingRequest['requester_department'] ? ' ('.$bookingRequest['requester_department'].')' : '' }}
                                </dd>
                            </div>
                            <div class="flex justify-between gap-4 py-2">
                                <dt class="shrink-0 text-zinc-500">{{ __('Contact phone number') }}:</dt>
                                <dd class="text-end font-semibold text-zinc-900 dark:text-white">{{ $bookingRequest['requester_phone'] ?? '-' }}</dd>
                            </div>
                            <div class="flex justify-between gap-4 py-2">
                                <dt class="shrink-0 text-zinc-500">{{ __('Date of use') }}:</dt>
                                <dd class="text-end font-semibold text-blue-800 dark:text-blue-400">{{ $longThaiDate($bookingRequest['travel_date']) }}</dd>
                            </div>
                            <div class="flex justify-between gap-4 py-2">
                                <dt class="shrink-0 text-zinc-500">{{ __('Time range') }}:</dt>
                                <dd class="text-end font-semibold text-zinc-900 dark:text-white">
                                    {{ $bookingRequest['departure_time'] }}{{ $bookingRequest['return_time'] ? ' - '.$bookingRequest['return_time'] : '' }} {{ __('hrs.') }}
                                </dd>
                            </div>
                            <div class="flex justify-between gap-4 py-2">
                                <dt class="shrink-0 text-zinc-500">{{ __('Vehicle driver') }}:</dt>
                                <dd class="text-end font-semibold text-green-700 dark:text-green-400"><span aria-hidden="true">👤</span> {{ $driverLine($bookingRequest) }}</dd>
                            </div>
                        </dl>

                        {{-- Mission rows --}}
                        <div class="rounded-xl border border-zinc-200 bg-slate-50 p-3 dark:border-zinc-700 dark:bg-zinc-800/60">
                            <div class="mb-2 flex items-center justify-between gap-2">
                                <h3 class="text-sm font-bold text-zinc-800 dark:text-white">{{ __('Mission and destination table (rows 1 - 6)') }}</h3>
                                <span class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-semibold text-blue-700 dark:bg-blue-500/20 dark:text-blue-300">
                                    {{ __(':count items', ['count' => count($rows)]) }}
                                </span>
                            </div>
                            <div class="max-h-32 overflow-auto rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                                <table class="w-full min-w-120 text-xs">
                                    <thead class="sticky top-0 bg-slate-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">
                                        <tr>
                                            <th scope="col" class="px-2 py-2 text-center font-semibold">{{ __('No.') }}</th>
                                            <th scope="col" class="px-2 py-2 text-start font-semibold">{{ __('Mission / purpose') }}</th>
                                            <th scope="col" class="px-2 py-2 text-center font-semibold">{{ __('Time / passengers') }}</th>
                                            <th scope="col" class="px-2 py-2 text-start font-semibold">{{ __('Destination') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                        @foreach ($rows as $row)
                                            <tr wire:key="pending-{{ $bookingRequest['id'] }}-row-{{ $loop->index }}">
                                                <td class="px-2 py-2 text-center font-semibold text-blue-700 dark:text-blue-400">{{ $loop->iteration }})</td>
                                                <td class="px-2 py-2 font-medium text-zinc-800 dark:text-white">{{ $row['detail'] }}</td>
                                                <td class="px-2 py-2 text-center">
                                                    @if ($row['time'])
                                                        <span class="rounded-md bg-slate-100 px-1.5 py-0.5 font-medium whitespace-nowrap text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                                                            {{ __(':time hrs. / :count people', ['time' => $row['time'], 'count' => $row['passengers']]) }}
                                                        </span>
                                                    @else
                                                        <span class="rounded-md bg-slate-100 px-1.5 py-0.5 text-zinc-500 dark:bg-zinc-800">-</span>
                                                    @endif
                                                </td>
                                                <td class="px-2 py-2 text-zinc-800 dark:text-white"><span aria-hidden="true">📍</span> {{ $row['place'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <p class="mt-2 border-t border-dashed border-zinc-300 pt-2 text-xs text-zinc-600 dark:border-zinc-600 dark:text-zinc-300">
                                <span class="font-semibold">{{ __('Notes / fellow passengers:') }}</span> {{ $bookingRequest['notes'] ?? '-' }}
                            </p>
                        </div>

                        {{-- Signature & decision --}}
                        <div class="mt-4 space-y-2">
                            <label for="approver-signature-{{ $bookingRequest['id'] }}" class="text-sm font-semibold text-zinc-800 dark:text-white">{{ __('Approver signature (full name / position):') }}</label>
                            <flux:input id="approver-signature-{{ $bookingRequest['id'] }}" :value="auth()->user()->name" readonly />
                        </div>

                        <div class="mt-5 flex gap-3">
                            <flux:button
                                variant="primary"
                                class="flex-1 [--color-accent:var(--color-emerald-600)]"
                                wire:click="approveRequest('{{ $bookingRequest['id'] }}')"
                                wire:loading.attr="disabled"
                                wire:target="approveRequest('{{ $bookingRequest['id'] }}')"
                                data-test="approve-{{ $bookingRequest['id'] }}"
                            >
                                ✓ {{ __('Approve request') }}
                            </flux:button>
                            <flux:button
                                class="border-red-300! text-red-600! hover:bg-red-50! dark:border-red-500/50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="startRejection('{{ $bookingRequest['id'] }}')"
                                data-test="reject-{{ $bookingRequest['id'] }}"
                            >
                                ✕ {{ __('Reject') }}
                            </flux:button>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    @else
        {{-- Vehicle schedules already approved and sent to the drivers --}}
        <div class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs sm:p-7 dark:border-zinc-700 dark:bg-zinc-900" data-test="approved-schedule-days">
            <div class="mb-5 flex flex-wrap items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-lg font-bold text-zinc-900 dark:text-white">
                    <span aria-hidden="true">✅</span>
                    {{ __('Vehicle schedules approved and confirmed (:count days)', ['count' => count($this->approvedScheduleDays)]) }}
                </h2>
                <p class="text-xs font-semibold text-green-700 dark:text-green-400">* {{ __('These jobs have been sent to the drivers, who can now see and accept them.') }}</p>
            </div>

            @if ($this->approvedScheduleDays === [])
                <flux:text>{{ __('No vehicle schedule has been approved yet.') }}</flux:text>
            @else
                <div class="overflow-hidden rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <flux:table class="[&_thead]:bg-slate-100/80 dark:[&_thead]:bg-zinc-900 [&_th]:px-4! [&_th]:py-3.5! [&_th]:text-xs! [&_th]:font-semibold! [&_th]:text-zinc-700! dark:[&_th]:text-zinc-300! [&_td]:px-4! [&_td]:py-4!">
                        <flux:table.columns>
                            <flux:table.column>{{ __('Schedule date') }}</flux:table.column>
                            <flux:table.column>{{ __('Approved and confirmed by') }}</flux:table.column>
                            <flux:table.column>{{ __('Confirmed at') }}</flux:table.column>
                            <flux:table.column>{{ __('Comment / note') }}</flux:table.column>
                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                            <flux:table.column align="center">{{ __('Vehicle schedule') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($this->approvedScheduleDays as $day)
                                @php
                                    $confirmedAt = $day['confirmed_at'] ? \Illuminate\Support\Facades\Date::parse($day['confirmed_at']) : null;
                                @endphp
                                <flux:table.row :key="'approved-day-'.$day['date']">
                                    <flux:table.cell class="align-top">
                                        <div class="font-bold text-zinc-900 dark:text-white">{{ $longThaiDate($day['date']) }}</div>
                                        <div class="text-xs text-zinc-500">{{ __('Vehicles: :count', ['count' => $day['vehicle_count']]) }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell class="align-top font-semibold text-zinc-900 dark:text-white">{{ $day['approver'] ?? '-' }}</flux:table.cell>
                                    <flux:table.cell class="align-top text-zinc-700 dark:text-zinc-300">
                                        @if ($confirmedAt)
                                            {{ $confirmedAt->format('d/m/').substr((string) ($confirmedAt->year + 543), -2) }} {{ __(':time hrs.', ['time' => $confirmedAt->format('H:i')]) }}
                                        @else
                                            -
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell class="max-w-64 align-top text-zinc-700 dark:text-zinc-300">{{ $day['note'] ?? '-' }}</flux:table.cell>
                                    <flux:table.cell class="align-top">
                                        <span class="inline-flex rounded-md border border-green-300 bg-green-50 px-2.5 py-1 text-xs font-semibold whitespace-nowrap text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300">
                                            ✓ {{ __('Confirmed (sent to drivers)') }}
                                        </span>
                                    </flux:table.cell>
                                    <flux:table.cell align="center" class="align-top">
                                        <flux:button
                                            size="xs"
                                            class="border-blue-200! bg-blue-50! text-blue-700! hover:bg-blue-100! dark:border-blue-500/40! dark:bg-blue-500/10! dark:text-blue-300!"
                                            wire:click="showScheduleDay('{{ $day['date'] }}')"
                                            data-test="view-schedule-{{ $day['date'] }}"
                                        >
                                            <span aria-hidden="true">👁️</span> {{ __('View schedule') }}
                                        </flux:button>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
        </div>

        {{-- Requests already decided --}}
        <div class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs sm:p-7 dark:border-zinc-700 dark:bg-zinc-900" data-test="decided-requests">
            <h2 class="mb-5 text-lg font-bold text-zinc-900 dark:text-white">{{ __('Vehicle requests already reviewed (:count)', ['count' => count($this->decidedRequests)]) }}</h2>

            @if ($this->decidedRequests === [])
                <flux:text>{{ __('No requests have been reviewed yet.') }}</flux:text>
            @else
                <div class="overflow-hidden rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <flux:table class="[&_thead]:bg-slate-100/80 dark:[&_thead]:bg-zinc-900 [&_th]:px-4! [&_th]:py-3.5! [&_th]:text-xs! [&_th]:font-semibold! [&_th]:text-zinc-700! dark:[&_th]:text-zinc-300! [&_td]:px-4! [&_td]:py-4!">
                        <flux:table.columns>
                            <flux:table.column>{{ __('Request ID') }}</flux:table.column>
                            <flux:table.column>{{ __('Date of use') }}</flux:table.column>
                            <flux:table.column>{{ __('Requester & department') }}</flux:table.column>
                            <flux:table.column>{{ __('Approver') }}</flux:table.column>
                            <flux:table.column>{{ __('Status / comment') }}</flux:table.column>
                            <flux:table.column align="center">{{ __('View form') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($this->decidedRequests as $bookingRequest)
                                @php
                                    $pill = $statusPill($bookingRequest);
                                @endphp
                                <flux:table.row :key="'decided-'.$bookingRequest['id']">
                                    <flux:table.cell class="w-32 align-top">
                                        <div class="font-bold text-blue-800 dark:text-blue-400">{{ $bookingRequest['id'] }}</div>
                                        <div class="text-xs text-zinc-600 dark:text-zinc-300">{{ __('Form submitted:') }} <span class="font-semibold">{{ __(':time hrs.', ['time' => \Illuminate\Support\Facades\Date::parse($bookingRequest['created_at'])->format('H:i')]) }}</span></div>
                                        <div class="text-xs text-zinc-400"><x-booker.thai-date :date="$bookingRequest['created_at']" /></div>
                                    </flux:table.cell>
                                    <flux:table.cell class="align-top">
                                        <x-booker.thai-date :date="$bookingRequest['travel_date']" />
                                        ({{ $bookingRequest['departure_time'] }}{{ $bookingRequest['return_time'] ? ' - '.$bookingRequest['return_time'] : '' }} {{ __('hrs.') }})
                                    </flux:table.cell>
                                    <flux:table.cell class="min-w-44 align-top">
                                        <div class="text-zinc-800 dark:text-white">{{ $bookingRequest['requester_name'] }}</div>
                                        <div class="text-xs text-zinc-400">{{ $bookingRequest['requester_department'] ?? '-' }}</div>
                                        <div class="mt-0.5 text-xs text-green-700 dark:text-green-400"><span aria-hidden="true">👤</span> {{ $driverLine($bookingRequest) }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell class="align-top text-zinc-800 dark:text-white">{{ $bookingRequest['approver_name'] }}</flux:table.cell>
                                    <flux:table.cell class="max-w-64 align-top">
                                        <span class="inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold whitespace-nowrap {{ $pill['class'] }}">{{ $pill['label'] }}</span>
                                        @if ($bookingRequest['status_note'])
                                            <div class="mt-1 text-xs text-zinc-500"><span class="font-semibold">{{ __('Comment:') }}</span> {{ $bookingRequest['status_note'] }}</div>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell align="center" class="align-top">
                                        <flux:button
                                            size="xs"
                                            icon="document-text"
                                            class="border-blue-200! bg-blue-50! text-blue-700! hover:bg-blue-100! dark:border-blue-500/40! dark:bg-blue-500/10! dark:text-blue-300!"
                                            wire:click="showBookingRequest('{{ $bookingRequest['id'] }}')"
                                            :aria-label="__('View :id', ['id' => $bookingRequest['id']])"
                                        >
                                            {{ __('Form') }}
                                        </flux:button>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
        </div>
    @endif

    {{-- The request as the official FM form --}}
    <flux:modal name="booking-request-detail" wire:close="closeBookingRequest" :closable="false" class="w-full max-w-5xl overflow-hidden p-0!">
        @if ($selectedRequest = $this->selectedBookingRequest)
            <div
                class="flex max-h-[calc(100dvh-2rem)] flex-col"
                x-data="{
                    printForm() {
                        document.getElementById('fm-print-root')?.remove();

                        const printRoot = document.createElement('div');
                        printRoot.id = 'fm-print-root';
                        printRoot.appendChild(this.$refs.sheet.cloneNode(true));
                        document.body.appendChild(printRoot);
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
                <header class="flex shrink-0 flex-wrap items-center justify-between gap-3 bg-slate-900 px-5 py-3 text-white">
                    <div class="flex min-w-0 items-center gap-3">
                        <flux:icon.document-text class="size-6 shrink-0 text-slate-300" />
                        <div class="min-w-0">
                            <h2 class="text-base font-semibold">{{ __('Official request form') }}</h2>
                            <p class="truncate text-xs text-slate-300">
                                {{ __('Request ID: :id', ['id' => $selectedRequest['id']]) }}
                                ({{ $statusPill($selectedRequest)['label'] }})
                                • {{ __('Form submitted: :time', ['time' => __(':time hrs.', ['time' => \Illuminate\Support\Facades\Date::parse($selectedRequest['created_at'])->format('H:i')])]) }}
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <flux:button size="sm" variant="primary" icon="printer" x-on:click="printForm()">{{ __('Print document (A4)') }}</flux:button>
                        <flux:modal.close>
                            <flux:button size="sm" variant="ghost" icon="x-mark" class="border border-white/30 text-white! hover:bg-white/15!" :aria-label="__('Close')" />
                        </flux:modal.close>
                    </div>
                </header>

                <div class="min-h-0 flex-1 overflow-y-auto bg-zinc-100 p-3 sm:p-6 dark:bg-zinc-900">
                    @if ($selectedRequest['status_note'])
                        <flux:callout
                            class="mx-auto mb-4 max-w-[210mm]"
                            :variant="$selectedRequest['status'] === BookingStatus::Rejected ? 'danger' : 'secondary'"
                            icon="information-circle"
                            :heading="$selectedRequest['status_note']"
                        />
                    @endif
                    <div x-ref="sheet" wire:key="approver-fm-{{ $selectedRequest['id'] }}-{{ $selectedRequest['updated_at'] }}">
                        <x-booker.fm-document :booking-request="$selectedRequest" />
                    </div>
                </div>

                <footer class="flex shrink-0 flex-wrap justify-end gap-3 border-t border-zinc-200 bg-white px-5 py-4 dark:border-zinc-700 dark:bg-zinc-800">
                    @if ($selectedRequest['status'] === BookingStatus::Pending)
                        <flux:button
                            class="border-red-300! text-red-600! hover:bg-red-50! dark:border-red-500/50! dark:text-red-400!"
                            wire:click="startRejection('{{ $selectedRequest['id'] }}')"
                        >
                            ✕ {{ __('Reject') }}
                        </flux:button>
                        <flux:button
                            variant="primary"
                            class="[--color-accent:var(--color-emerald-600)]"
                            wire:click="approveRequest('{{ $selectedRequest['id'] }}')"
                            wire:loading.attr="disabled"
                            wire:target="approveRequest"
                        >
                            ✓ {{ __('Approve request') }}
                        </flux:button>
                    @else
                        <flux:modal.close>
                            <flux:button class="min-w-24">{{ __('Close') }}</flux:button>
                        </flux:modal.close>
                    @endif
                </footer>
            </div>
        @endif
    </flux:modal>

    {{-- Approve a day's schedule --}}
    <flux:modal name="confirm-day-approval" class="w-full max-w-md">
        <form wire:submit="approveDay" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Approve the vehicle schedule for :date?', ['date' => $reviewDate ? $this->thaiShortDate($reviewDate) : '']) }}</flux:heading>
                <flux:text class="mt-1">{{ __('Every trip of that day is sent to its driver right away so they can accept it.') }}</flux:text>
            </div>
            <flux:textarea wire:model="reviewNote" :label="__('Comment (optional)')" rows="2" :placeholder="__('e.g. Vehicle schedule approved')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" class="[--color-accent:var(--color-emerald-600)]" data-test="confirm-day-approval">✓ {{ __('Approve and send to drivers') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Return a day's schedule for changes --}}
    <flux:modal name="request-day-changes" class="w-full max-w-md">
        <form wire:submit="requestDayChanges" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Send the schedule for :date back to the admin team?', ['date' => $reviewDate ? $this->thaiShortDate($reviewDate) : '']) }}</flux:heading>
                <flux:text class="mt-1">{{ __('Tell them what needs to change. The drivers will not see these jobs yet.') }}</flux:text>
            </div>
            <flux:textarea wire:model="changeComment" :label="__('What needs to change')" rows="3" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" data-test="confirm-day-changes">{{ __('Send back') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- One approved day's vehicle schedule (read only) --}}
    <flux:modal name="approved-schedule-day" class="w-full max-w-5xl">
        @if ($viewedScheduleDate)
            <div class="space-y-5">
                <div class="pe-8">
                    <flux:heading size="lg" class="flex items-center gap-2">
                        <span aria-hidden="true">📋</span>
                        {{ __('Vehicle schedule for :date', ['date' => $longThaiDate($viewedScheduleDate)]) }}
                    </flux:heading>
                    <flux:text class="mt-1">✓ {{ __('Confirmed (sent to drivers)') }}</flux:text>
                </div>

                <div class="overflow-x-auto rounded-xl border border-zinc-300 dark:border-zinc-700">
                    <table class="w-full min-w-200 text-sm">
                        <thead class="bg-zinc-100 text-xs font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                            <tr>
                                <th scope="col" class="border-b border-zinc-300 px-3 py-2.5 text-center dark:border-zinc-700">{{ __('No.') }}</th>
                                <th scope="col" class="border-b border-zinc-300 px-3 py-2.5 text-center dark:border-zinc-700">{{ __('Licence plate') }}</th>
                                <th scope="col" class="border-b border-zinc-300 px-3 py-2.5 text-center dark:border-zinc-700">{{ __('Code') }}</th>
                                <th scope="col" class="border-b border-zinc-300 px-3 py-2.5 text-start dark:border-zinc-700">{{ __('Vehicle driver') }}</th>
                                <th scope="col" class="border-b border-zinc-300 px-3 py-2.5 text-center dark:border-zinc-700">{{ __('Time') }}</th>
                                <th scope="col" class="border-b border-zinc-300 px-3 py-2.5 text-start dark:border-zinc-700">{{ __('Department/Section') }}</th>
                                <th scope="col" class="border-b border-zinc-300 px-3 py-2.5 text-center dark:border-zinc-700">{{ __('Booker') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->viewedScheduleTrips as $trip)
                                @php
                                    $fleetVehicle = $this->vehiclesByLabel[$trip['vehicle']] ?? null;
                                    $plan = collect($missionRows($trip))->map(fn (array $row): string => $row['place'].' ('.$row['detail'].($row['time'] ? ' '.__(':time hrs.', ['time' => $row['time']]) : '').' / '.__(':count people', ['count' => $row['passengers']]).')')->join(' / ');
                                @endphp
                                <tr wire:key="approved-trip-{{ $trip['id'] }}" class="border-b border-zinc-200 dark:border-zinc-700">
                                    <td class="px-3 py-2.5 text-center">{{ $loop->iteration }}</td>
                                    <td class="bg-yellow-100 px-3 py-2.5 text-center font-semibold text-zinc-900 dark:bg-yellow-500/20 dark:text-white">{{ $fleetVehicle['plate'] ?? $trip['vehicle'] }}</td>
                                    <td class="px-3 py-2.5 text-center font-mono text-xs">{{ $fleetVehicle['id'] ?? '-' }}</td>
                                    <td class="px-3 py-2.5 font-semibold">{{ $trip['driver'] }}</td>
                                    <td class="px-3 py-2.5 text-center font-semibold">{{ $trip['departure_time'] }}</td>
                                    <td class="px-3 py-2.5 text-xs">{{ $trip['requester_department'] ?? '-' }}</td>
                                    <td class="px-3 py-2.5 text-center font-semibold text-blue-700 dark:text-blue-400">{{ $trip['requester_name'] }}</td>
                                </tr>
                                <tr wire:key="approved-trip-{{ $trip['id'] }}-plan" class="border-b border-zinc-300 bg-slate-50 dark:border-zinc-700 dark:bg-zinc-800/60">
                                    <td colspan="7" class="px-3 py-2 text-xs text-zinc-700 dark:text-zinc-300">
                                        <span class="font-semibold"><span aria-hidden="true">📍</span> {{ __('Route and mission plan:') }}</span>
                                        {{ $plan }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button>{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Reject with a reason (stacks above the form) --}}
    <flux:modal name="confirm-rejection" class="w-full max-w-md">
        @if ($selectedRequest = $this->selectedBookingRequest)
            <form wire:submit="rejectBookingRequest" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Reject request :id?', ['id' => $selectedRequest['id']]) }}</flux:heading>
                    <flux:text class="mt-1">{{ __('The booker will see your reason on their booking page.') }}</flux:text>
                </div>

                <flux:textarea wire:model="rejectionReason" :label="__('Reason')" rows="3" :placeholder="__('e.g. No vehicle available on that date')" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger" data-test="confirm-reject-button">{{ __('Reject') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</section>
