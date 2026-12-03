<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\DriverStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Enums\TripIssue;
use App\Enums\TripProgress;
use App\Livewire\BookingRequestList;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;

/**
 * Driver: the trips released to me (schedule approved by the Head of Admin), by day.
 * Accept a trip, start it, then mark each destination done; the last one closes the trip.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 * @phpstan-import-type Driver from DriverStore
 *
 * @property-read Driver|null $currentDriver
 * @property-read list<BookingRequest> $releasedTrips
 * @property-read list<BookingRequest> $assignedTrips
 * @property-read BookingRequest|null $selectedTrip
 */
new #[Title('My trips')] class extends BookingRequestList {
    /**
     * Which driver's trips are shown. Accounts are not linked to drivers yet,
     * so this is chosen on the page (test mode) and defaults sensibly.
     */
    #[Url(as: 'driver', except: '')]
    public string $driverId = '';

    /**
     * "today", "next" (the next day) or "all" (every approved trip).
     */
    #[Url(as: 'tab', except: 'today')]
    public string $tab = 'today';

    public ?string $selectedId = null;

    public string $issueType = '';

    public string $issueNote = '';

    /**
     * Start on the default driver so the switcher shows who is selected; the page has no filters.
     */
    public function mount(): void
    {
        $this->reset('search', 'statusFilter', 'dateFrom', 'dateTo');
        $this->driverId = $this->currentDriver['id'] ?? '';

        if (! in_array($this->tab, ['today', 'next', 'all'], true)) {
            $this->tab = 'today';
        }
    }

    /**
     * Every driver, for the test-mode switcher.
     *
     * @return list<Driver>
     */
    #[Computed]
    public function drivers(): array
    {
        return app(DriverStore::class)->all();
    }

    /**
     * The driver whose trips are shown: the chosen one, else the driver with the
     * signed-in user's name, else the available driver with the most active trips.
     *
     * @return Driver|null
     */
    #[Computed]
    public function currentDriver(): ?array
    {
        $drivers = app(DriverStore::class);

        return $drivers->find($this->driverId)
            ?? $drivers->findByName((string) auth()->user()?->name)
            ?? $this->busiestAvailableDriver()
            ?? $this->drivers[0] ?? null;
    }

    /**
     * The available driver with the most approved (active) trips.
     *
     * @return Driver|null
     */
    protected function busiestAvailableDriver(): ?array
    {
        $store = app(BookingRequestStore::class);

        return collect($this->drivers)
            ->filter(fn (array $driver): bool => $driver['status']->isAssignable())
            ->sortByDesc(fn (array $driver): int => count(array_filter(
                $store->forDriver($driver['name']),
                fn (array $trip): bool => $trip['status'] === BookingStatus::Approved,
            )))
            ->first();
    }

    /**
     * @return list<BookingRequest>
     */
    protected function loadBookingRequests(): array
    {
        return $this->currentDriver === null ? [] : app(BookingRequestStore::class)->forDriver($this->currentDriver['name']);
    }

    /**
     * Every trip of the driver, in time order: as soon as the admin team puts them on the schedule
     * (those whose schedule is not confirmed yet are shown but cannot be accepted), plus cancelled
     * trips that had been released.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function releasedTrips(): array
    {
        $trips = collect([...$this->bookingRequests, ...$this->assignedTrips])->keyBy('id')->values()->all();

        usort($trips, fn (array $first, array $second): int => [$first['travel_date'], $first['departure_time']] <=> [$second['travel_date'], $second['departure_time']]);

        return $trips;
    }

    /**
     * Every dispatched trip of the driver, released or not yet (to tell them a day is still under review).
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function assignedTrips(): array
    {
        if ($this->currentDriver === null) {
            return [];
        }

        return array_values(array_filter(
            app(BookingRequestStore::class)->all(),
            fn (array $trip): bool => $trip['driver'] === $this->currentDriver['name']
                && in_array($trip['status'], [BookingStatus::Approved, BookingStatus::Completed], true),
        ));
    }

    /**
     * The trip the note form is open for.
     *
     * @return BookingRequest|null
     */
    #[Computed]
    public function selectedTrip(): ?array
    {
        return $this->selectedId === null ? null : $this->findOwnTrip($this->selectedId);
    }

    /**
     * Switch to another driver's trips (test mode).
     */
    public function updatedDriverId(): void
    {
        $this->selectedId = null;
        $this->refreshBookingRequests();
        unset($this->currentDriver);
    }

    /**
     * Accept a trip that is waiting for the driver.
     */
    public function acceptTrip(string $id): void
    {
        $trip = $this->selectTripOrFail($id);

        abort_unless($trip['status'] === BookingStatus::Approved && in_array($trip['trip_progress'], [null, TripProgress::Assigned], true), 403);

        $this->moveTrip($trip, TripProgress::Accepted);
    }

    /**
     * Set off on an accepted trip.
     */
    public function startTrip(string $id): void
    {
        $trip = $this->selectTripOrFail($id);

        abort_unless($trip['status'] === BookingStatus::Approved && $trip['trip_progress'] === TripProgress::Accepted, 403);

        $this->moveTrip($trip, TripProgress::EnRoute);
    }

    /**
     * Mark the trip's current destination done. After the last one the driver presses "finish job".
     */
    public function completeStop(string $id, int $index): void
    {
        $trip = $this->selectTripOrFail($id);

        abort_unless($this->isUnderway($trip) && $index === $this->currentStopIndex($trip), 403);

        $updated = app(BookingRequestStore::class)->completeStop($trip['id'], $index, $this->currentDriver['name'] ?? '');

        $this->refreshBookingRequests();

        Flux::toast(variant: 'success', text: $this->currentStopIndex($updated) === null
            ? __('Every destination of :id is done. Press "Finish job" to close the trip.', ['id' => $trip['id']])
            : __('Destination :number of :id done.', ['number' => $index + 1, 'id' => $trip['id']]));
    }

    /**
     * Close the trip once every destination is done; the booking is then completed.
     */
    public function finishTrip(string $id): void
    {
        $trip = $this->selectTripOrFail($id);

        abort_unless($this->isUnderway($trip) && $this->currentStopIndex($trip) === null, 403);

        $this->moveTrip($trip, TripProgress::Delivered);
    }

    /**
     * Undo the most recently finished destination while the trip is still open.
     */
    public function undoStop(string $id, int $index): void
    {
        $trip = $this->selectTripOrFail($id);

        abort_unless($this->isUnderway($trip) && $index === $this->lastDoneStopIndex($trip), 403);

        app(BookingRequestStore::class)->undoStop($trip['id'], $index, $this->currentDriver['name'] ?? '');

        $this->refreshBookingRequests();
    }

    /**
     * Open the note / problem report modal.
     */
    public function startNote(string $id): void
    {
        abort_unless($this->selectTripOrFail($id)['status'] === BookingStatus::Approved, 403);

        $this->issueType = '';
        $this->issueNote = '';
        $this->resetErrorBag();

        Flux::modal('trip-note')->show();
    }

    /**
     * Save a note or problem report to the trip log.
     */
    public function saveNote(): void
    {
        $trip = $this->selectedTripOrFail();

        abort_unless($trip['status'] === BookingStatus::Approved, 403);

        $this->validate([
            'issueType' => ['nullable', Rule::enum(TripIssue::class)],
            'issueNote' => ['required', 'string', 'max:500'],
        ], attributes: [
            'issueType' => __('problem type'),
            'issueNote' => __('details'),
        ]);

        $issue = TripIssue::tryFrom($this->issueType);

        app(BookingRequestStore::class)->addTripNote($trip['id'], $issue, trim($this->issueNote), $this->currentDriver['name'] ?? '');

        $this->refreshBookingRequests();

        Flux::modal('trip-note')->close();
        Flux::toast(
            variant: $issue === null ? 'success' : 'warning',
            text: $issue === null ? __('Note added to :id.', ['id' => $trip['id']]) : __('Problem reported on :id. The admin team can see it.', ['id' => $trip['id']]),
        );
    }

    /**
     * Destinations of a trip: its mission rows, or the single destination of older requests.
     *
     * @param  BookingRequest  $trip
     * @return list<array{detail: string, time: ?string, passengers: int, place: string, done_at: ?string}>
     */
    protected function stopsOf(array $trip): array
    {
        $stops = $trip['stops'] !== []
            ? $trip['stops']
            : [['detail' => $trip['purpose'], 'time' => $trip['departure_time'], 'passengers' => $trip['passengers'], 'place' => $trip['destination']]];

        return array_map(fn (array $stop, int $index): array => [...$stop, 'done_at' => $trip['stop_completions'][$index] ?? null], $stops, array_keys($stops));
    }

    /**
     * The first destination that is not done yet, or null when every one is.
     *
     * @param  BookingRequest  $trip
     */
    protected function currentStopIndex(array $trip): ?int
    {
        foreach ($this->stopsOf($trip) as $index => $stop) {
            if ($stop['done_at'] === null) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The last destination marked done, or null when none is.
     *
     * @param  BookingRequest  $trip
     */
    protected function lastDoneStopIndex(array $trip): ?int
    {
        $current = $this->currentStopIndex($trip);
        $last = $current === null ? count($this->stopsOf($trip)) - 1 : $current - 1;

        return $last >= 0 ? $last : null;
    }

    /**
     * Whether the driver has set off and the trip is still open.
     *
     * @param  BookingRequest  $trip
     */
    protected function isUnderway(array $trip): bool
    {
        return $trip['status'] === BookingStatus::Approved
            && in_array($trip['trip_progress'], [TripProgress::EnRoute, TripProgress::AtPickup], true);
    }

    /**
     * When the trip reached a progress step, from its log.
     *
     * @param  BookingRequest  $trip
     */
    protected function progressTime(array $trip, TripProgress $progress): ?string
    {
        $entry = collect($trip['trip_log'])->last(fn (array $entry): bool => $entry['progress'] === $progress);

        return $entry === null ? null : Date::parse($entry['at'])->format('H:i');
    }

    /**
     * Move the trip to a progress step, logged with the driver's name and the time.
     *
     * @param  BookingRequest  $trip
     */
    protected function moveTrip(array $trip, TripProgress $progress): void
    {
        app(BookingRequestStore::class)->advanceTrip($trip['id'], $progress, null, $this->currentDriver['name'] ?? '');

        $this->refreshBookingRequests();

        Flux::toast(variant: 'success', text: __(':id: :step', ['id' => $trip['id'], 'step' => $progress->label()]));
    }

    /**
     * Find a trip only when it is assigned to the current driver and the Head of Admin approved its schedule.
     *
     * @return BookingRequest|null
     */
    protected function findOwnTrip(string $id): ?array
    {
        $trip = app(BookingRequestStore::class)->find($id);

        $isReleasedToDriver = $trip !== null
            && $this->currentDriver !== null
            && $trip['driver'] === $this->currentDriver['name']
            && $trip['schedule_review'] === ScheduleReviewStatus::Approved;

        return $isReleasedToDriver ? $trip : null;
    }

    /**
     * @return BookingRequest
     */
    protected function selectTripOrFail(string $id): array
    {
        $trip = $this->findOwnTrip($id) ?? abort(404);

        $this->selectedId = $id;
        unset($this->selectedTrip);

        return $trip;
    }

    /**
     * @return BookingRequest
     */
    protected function selectedTripOrFail(): array
    {
        return $this->selectedTrip ?? abort(404);
    }

    /**
     * Forget cached trips after a change.
     */
    protected function refreshBookingRequests(): void
    {
        parent::refreshBookingRequests();

        unset($this->releasedTrips, $this->assignedTrips, $this->selectedTrip);
    }
}; ?>

@php
    $today = Date::today();
    $nextDay = $today->addDay();
    $thaiLong = fn ($date): string => $date->translatedFormat('j F').' '.__('B.E.').' '.($date->year + 543);
    $thaiShort = fn ($date): string => $date->translatedFormat('j M').' '.($date->year + 543);
    $driver = $this->currentDriver;

    $fleet = app(VehicleStore::class)->all();
    $fleetByLabel = collect($fleet)->keyBy('label');
    $fleetPosition = array_flip(array_column($fleet, 'label'));

    $released = $this->releasedTrips;
    $onDay = fn (string $date): array => array_values(array_filter($released, fn (array $trip): bool => $trip['travel_date'] === $date));
    $todayTrips = $onDay($today->toDateString());
    $nextDayTrips = $onDay($nextDay->toDateString());
    $nextDayWaiting = array_values(array_filter(
        $this->assignedTrips,
        fn (array $trip): bool => $trip['travel_date'] === $nextDay->toDateString() && $trip['schedule_review'] !== ScheduleReviewStatus::Approved,
    ));

    /*
     * Who approved a day's schedule, when, and their comment (latest approval among the day's trips).
     */
    $dayApproval = function (array $trips): ?array {
        $entry = collect($trips)
            ->flatMap(fn (array $trip): array => $trip['review_log'])
            ->filter(fn (array $entry): bool => $entry['status'] === ScheduleReviewStatus::Approved)
            ->sortBy('at')
            ->last();

        return $entry === null ? null : ['by' => $entry['by'], 'at' => Date::parse($entry['at'])->format('H:i'), 'note' => $entry['note']];
    };

    $reviewStates = [
        ScheduleReviewStatus::Draft->value => __('Draft (the admin team has not sent it for review yet)'),
        ScheduleReviewStatus::PendingReview->value => __('Waiting for the approver'),
        ScheduleReviewStatus::ChangesRequested->value => __('Returned to the admin team for changes'),
    ];

    $shownTrips = match ($tab) {
        'next' => $nextDayTrips,
        'all' => $released,
        default => $todayTrips,
    };
@endphp

<section wire:poll.15s.visible class="approver-theme flex w-full flex-col gap-5">
    {{-- Driver header --}}
    <div class="rounded-2xl bg-linear-to-br from-slate-900 via-slate-900 to-blue-950 p-5 text-white shadow-lg sm:p-6" data-test="driver-header">
        <div class="flex items-center gap-4">
            <span class="flex size-14 shrink-0 items-center justify-center rounded-full bg-blue-500 text-3xl shadow-md shadow-blue-500/30" aria-hidden="true">🧑‍✈️</span>
            <div class="min-w-0">
                <h1 class="text-xl font-bold">{{ $driver['name'] ?? __('No driver') }}</h1>
                @if ($driver)
                    <p class="mt-0.5 text-sm text-blue-200">
                        {{ __('Company driver') }} | {{ __('Driving licence no.:') }} {{ $driver['license_number'] }} |
                        <span aria-hidden="true">📞</span> {{ $driver['phone'] }}
                    </p>
                @endif
            </div>
        </div>
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <span class="inline-flex items-center gap-2 rounded-full border border-white/20 bg-white/10 px-4 py-1.5 text-sm font-semibold">
                <span aria-hidden="true">📅</span> {{ __('Today:') }} {{ $thaiLong($today) }}
            </span>
            <label class="sr-only" for="driver-switcher">{{ __('View as driver (test mode)') }}</label>
            <select
                id="driver-switcher"
                wire:model.live="driverId"
                class="h-9 rounded-lg border border-white/20 bg-white px-3 text-sm font-semibold text-zinc-900 shadow-sm focus:ring-2 focus:ring-blue-400 focus:outline-none"
                data-test="driver-switcher"
            >
                @foreach ($this->drivers as $option)
                    <option value="{{ $option['id'] }}">{{ __('Driver:') }} {{ $option['name'] }} ({{ $option['phone'] }})</option>
                @endforeach
            </select>
        </div>
    </div>

    {{-- Tabs --}}
    <div class="flex flex-col gap-3">
        <nav class="flex w-fit flex-wrap gap-2 rounded-2xl border border-zinc-200 bg-white p-1.5 shadow-xs dark:border-zinc-700 dark:bg-zinc-900" aria-label="{{ __('My trips') }}">
            @foreach ([
                ['key' => 'today', 'label' => __('Today\'s trips (:date)', ['date' => $thaiShort($today)]), 'count' => count($todayTrips), 'waiting' => false],
                ['key' => 'next', 'label' => __('Next day\'s trips (:date)', ['date' => $thaiShort($nextDay)]), 'count' => count($nextDayTrips), 'waiting' => $nextDayWaiting !== []],
                ['key' => 'all', 'label' => __('All trips (approved)'), 'count' => count($released), 'waiting' => false],
            ] as $tabItem)
                <button
                    type="button"
                    wire:key="driver-tab-{{ $tabItem['key'] }}"
                    wire:click="$set('tab', '{{ $tabItem['key'] }}')"
                    @if ($tab === $tabItem['key']) aria-current="page" @endif
                    @class([
                        'inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-semibold transition',
                        'bg-blue-600 text-white shadow-sm shadow-blue-600/30' => $tab === $tabItem['key'],
                        'bg-slate-50 text-zinc-700 hover:bg-slate-100 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700' => $tab !== $tabItem['key'],
                    ])
                    data-test="driver-tab-{{ $tabItem['key'] }}"
                >
                    <span aria-hidden="true">{{ $tabItem['key'] === 'all' ? '📋' : '📅' }}</span>
                    {{ $tabItem['label'] }}
                    @if ($tabItem['waiting'] && $tabItem['count'] === 0)
                        <span class="rounded-md bg-amber-400 px-1.5 py-0.5 text-[11px] font-bold text-amber-950">⏳ {{ __('Awaiting approval') }}</span>
                    @else
                        <span @class([
                            'inline-flex min-w-5 items-center justify-center rounded-md px-1.5 py-0.5 text-xs font-bold tabular-nums',
                            'bg-white/25 text-white' => $tab === $tabItem['key'],
                            'bg-zinc-200 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-200' => $tab !== $tabItem['key'],
                        ])>{{ $tabItem['count'] }}</span>
                    @endif
                </button>
            @endforeach
        </nav>
        <div>
            <flux:button size="sm" wire:click="$refresh" class="border-blue-200! text-blue-800! hover:bg-blue-50! dark:border-blue-500/40! dark:text-blue-300!" data-test="refresh">
                <span aria-hidden="true">🔄</span> {{ __('Get the latest from the admin team') }}
            </flux:button>
        </div>
    </div>

    @if ($tab === 'next' && $nextDayTrips === [] && $nextDayWaiting !== [])
        {{-- The next day's schedule is not approved yet --}}
        @php
            $waitingState = $nextDayWaiting[0]['schedule_review']?->value ?? ScheduleReviewStatus::Draft->value;
        @endphp
        <div class="flex flex-col items-center gap-4 rounded-2xl border border-amber-200 bg-amber-50 px-6 py-12 text-center dark:border-amber-900 dark:bg-amber-950/30" data-test="next-day-waiting">
            <span class="text-5xl" aria-hidden="true">⏳</span>
            <h2 class="text-xl font-bold text-amber-800 dark:text-amber-300">{{ __('The vehicle schedule for :date is waiting for the approver to check and confirm', ['date' => $thaiLong($nextDay)]) }}</h2>
            <span class="rounded-full border border-zinc-300 bg-white px-3 py-1 text-xs font-semibold text-zinc-700 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-200">
                {{ __('Status:') }} {{ $reviewStates[$waitingState] ?? $reviewStates[ScheduleReviewStatus::Draft->value] }}
            </span>
            <p class="max-w-xl text-sm text-amber-800 dark:text-amber-300">
                {{ __('The fleet team (admin) has saved the vehicle schedule and sends it to the department head / approver to check.') }}
                <strong class="block">{{ __('You can see your jobs and accept them as soon as the approver confirms the schedule.') }}</strong>
            </p>
            <flux:button variant="primary" class="[--color-accent:var(--color-amber-600)]" wire:click="$refresh">
                <span aria-hidden="true">🔄</span> {{ __('Check the latest approval status') }}
            </flux:button>
        </div>
    @else
        {{-- Approval banner --}}
        @if ($tab === 'all')
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-green-300 bg-green-50 px-5 py-4 dark:border-green-900 dark:bg-green-950/30">
                <div class="flex items-start gap-3">
                    <span class="flex size-7 shrink-0 items-center justify-center rounded-md bg-green-500 text-white" aria-hidden="true">✓</span>
                    <div>
                        <p class="font-bold text-green-800 dark:text-green-300">{{ __('Every job the admin team gives you is shown here straight away') }}</p>
                        <p class="text-xs text-green-700 dark:text-green-400">{{ __('A job marked "waiting for the schedule to be confirmed" can be accepted once the approver confirms its schedule.') }}</p>
                    </div>
                </div>
                <span class="rounded-full bg-green-500 px-3 py-1 text-xs font-bold text-white">✓ {{ __('Approved') }}</span>
            </div>
            @if ($nextDayWaiting !== [])
                <p class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-300">
                    <span aria-hidden="true">⏳</span> {{ __('Note:') }}
                    <strong>{{ __('Next day\'s trips (:date)', ['date' => $thaiShort($nextDay)]) }}</strong>
                    {{ __('are still waiting for the approver: you can see them but accept them only after the schedule is confirmed.') }}
                </p>
            @endif
        @elseif ($approval = $dayApproval($shownTrips))
            @php
                $bannerDate = $tab === 'next' ? $nextDay : $today;
            @endphp
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-green-300 bg-green-50 px-5 py-4 dark:border-green-900 dark:bg-green-950/30" data-test="day-approved">
                <div class="flex items-start gap-3">
                    <span class="flex size-7 shrink-0 items-center justify-center rounded-md bg-green-500 text-white" aria-hidden="true">✓</span>
                    <div>
                        <p class="font-bold text-green-800 dark:text-green-300">{{ __('The vehicle schedule for :date is approved and confirmed', ['date' => $thaiShort($bannerDate)]) }}</p>
                        <p class="text-xs text-green-700 dark:text-green-400">
                            {{ __('Approved by:') }} <strong>{{ $approval['by'] ?? '-' }}</strong> {{ __('at :time', ['time' => __(':time hrs.', ['time' => $approval['at']])]) }}
                            @if ($approval['note'])
                                ({{ $approval['note'] }})
                            @endif
                        </p>
                    </div>
                </div>
                <span class="rounded-full bg-green-500 px-3 py-1 text-xs font-bold text-white">✓ {{ __('Officially confirmed schedule') }}</span>
            </div>
        @endif

        {{-- Trip list --}}
        @php
            $listDates = array_column($shownTrips, 'travel_date');
            $listTitle = match ($tab) {
                'next' => __('Driving schedule for the next day (:date)', ['date' => $thaiLong($nextDay)]),
                'all' => $listDates === []
                    ? __('All driving schedules')
                    : __('All driving schedules (:from - :to)', ['from' => $thaiShort(Date::parse(min($listDates))), 'to' => $thaiShort(Date::parse(max($listDates)))]),
                default => __('Today\'s driving schedule (:date)', ['date' => $thaiLong($today)]),
            };
        @endphp
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="flex items-center gap-2 text-lg font-bold text-zinc-900 dark:text-white"><span aria-hidden="true">📋</span> {{ $listTitle }}</h2>
            <span class="rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold text-blue-800 dark:bg-blue-500/20 dark:text-blue-300">{{ __(':count missions in total', ['count' => count($shownTrips)]) }}</span>
        </div>

        @if ($shownTrips === [])
            <div class="flex flex-col items-center gap-3 rounded-2xl border border-zinc-200 bg-white px-6 py-14 text-center shadow-xs dark:border-zinc-700 dark:bg-zinc-900" data-test="no-trips">
                <span class="text-5xl" aria-hidden="true">☕</span>
                <flux:heading size="lg">
                    {{ match ($tab) { 'next' => __('No driving jobs on the next day'), 'all' => __('No approved driving jobs'), default => __('No driving jobs today') } }}
                </flux:heading>
                <flux:text>{{ __('The admin team has not assigned you a mission on :date. Check with the office team for your jobs.', ['date' => $thaiLong($tab === 'next' ? $nextDay : $today)]) }}</flux:text>
            </div>
        @else
            <div class="space-y-5">
                @foreach ($shownTrips as $trip)
                    @php
                        $stops = $this->stopsOf($trip);
                        $stopCount = count($stops);
                        $doneCount = count(array_filter($stops, fn (array $stop): bool => $stop['done_at'] !== null));
                        $percent = $stopCount === 0 ? 0 : (int) round($doneCount / $stopCount * 100);
                        $currentStop = $this->currentStopIndex($trip);
                        $lastDone = $this->lastDoneStopIndex($trip);
                        $isUnderway = $this->isUnderway($trip);
                        $isComplete = $trip['status'] === BookingStatus::Completed;
                        $isCancelled = $trip['status'] === BookingStatus::Cancelled;
                        $isWaiting = ! $isComplete && ! $isCancelled && in_array($trip['trip_progress'], [null, TripProgress::Assigned], true);
                        $isAccepted = ! $isComplete && ! $isCancelled && $trip['trip_progress'] === TripProgress::Accepted;
                        $acceptedAt = $this->progressTime($trip, TripProgress::Accepted);
                        $startedAt = $this->progressTime($trip, TripProgress::EnRoute);
                        $vehicle = $fleetByLabel[$trip['vehicle']] ?? null;
                        $stopTimes = array_filter(array_column($stops, 'time'));
                        $timeLine = ($stopTimes !== [] ? implode(' / ', $stopTimes) : $trip['departure_time']).($trip['return_time'] ? ' - '.$trip['return_time'] : '');
                        $tripDate = Date::parse($trip['travel_date']);
                        $isAwaitingConfirmation = ! $isComplete && ! $isCancelled && $trip['schedule_review'] !== ScheduleReviewStatus::Approved;
                    @endphp
                    <article wire:key="driver-trip-{{ $trip['id'] }}" @class([
                        'rounded-2xl border border-s-4 bg-white p-5 shadow-xs sm:p-6 dark:bg-zinc-900',
                        'border-zinc-200 border-s-blue-600 dark:border-zinc-700' => ! $isComplete && ! $isCancelled,
                        'border-zinc-200 border-s-green-500 dark:border-zinc-700' => $isComplete,
                        'border-zinc-200 border-s-zinc-400 opacity-75 dark:border-zinc-700' => $isCancelled,
                    ]) data-test="trip-{{ $trip['id'] }}">
                        {{-- Card header --}}
                        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-100 pb-4 dark:border-zinc-800">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-lg font-bold text-zinc-900 dark:text-white">{{ __('Time :times hrs.', ['times' => $timeLine]) }}</h3>
                                <span class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-semibold text-blue-800 dark:bg-blue-500/20 dark:text-blue-300">
                                    <span aria-hidden="true">📅</span> {{ $tripDate->isSameDay($today) ? __('Today') : ($tripDate->isSameDay($nextDay) ? __('Next day') : $thaiShort($tripDate)) }} ({{ $thaiShort($tripDate) }})
                                </span>
                                <span class="rounded-md border border-blue-200 bg-blue-50 px-2 py-0.5 text-xs font-medium text-blue-700 dark:border-blue-500/40 dark:bg-blue-500/10 dark:text-blue-300">
                                    ✓ {{ __('From the admin vehicle schedule (vehicle :number)', ['number' => ($fleetPosition[$trip['vehicle']] ?? 0) + 1]) }}
                                </span>
                                <span class="font-mono text-xs text-zinc-400">{{ $trip['id'] }}</span>
                            </div>
                            @if ($isComplete)
                                <span class="rounded-full border border-zinc-300 bg-white px-3 py-1 text-xs font-semibold text-zinc-600 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">{{ __('Mission completed') }}</span>
                            @elseif ($isCancelled)
                                <span class="rounded-full border border-zinc-300 bg-zinc-100 px-3 py-1 text-xs font-semibold text-zinc-600">{{ __('Cancelled') }}</span>
                            @elseif ($isAwaitingConfirmation)
                                <span class="rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-700" data-test="awaiting-confirmation-{{ $trip['id'] }}">⏳ {{ __('Waiting for the schedule to be confirmed') }}</span>
                            @elseif ($isUnderway)
                                <span class="rounded-full border border-blue-200 bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-700">🚐 {{ __('On the road') }}</span>
                            @else
                                <span class="rounded-full border border-green-200 bg-green-50 px-3 py-1 text-xs font-semibold text-green-700">{{ __('Vehicle assigned (admin vehicle schedule)') }}</span>
                            @endif
                        </header>

                        {{-- Vehicle --}}
                        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-4 dark:border-zinc-700 dark:bg-zinc-800/60">
                            <p class="flex items-center gap-2 text-sm font-semibold text-zinc-700 dark:text-zinc-200"><span aria-hidden="true">🚗</span> {{ __('Vehicle for this mission:') }}</p>
                            <div class="flex items-center gap-3 rounded-xl border-2 border-amber-800 bg-amber-50 px-5 py-2 shadow-sm dark:bg-amber-500/10">
                                <span class="text-2xl font-bold tracking-wide text-zinc-900 dark:text-white">{{ $vehicle['plate'] ?? $trip['vehicle'] }}</span>
                                @if ($vehicle)
                                    <span class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-semibold text-blue-800 dark:bg-blue-500/20 dark:text-blue-300">{{ __('Type:') }} {{ $vehicle['type']->label() }}</span>
                                @endif
                            </div>
                        </div>

                        {{-- Destinations --}}
                        <div class="mt-5">
                            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                                <p class="flex items-center gap-1.5 font-bold text-zinc-900 dark:text-white"><span aria-hidden="true">📍</span> {{ __('Route and destinations (:count items):', ['count' => $stopCount]) }}</p>
                                <span class="rounded-full border border-green-200 bg-green-50 px-2.5 py-0.5 text-xs font-semibold text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300">
                                    {{ __('Done :done/:total jobs (:percent%)', ['done' => $doneCount, 'total' => $stopCount, 'percent' => $percent]) }}
                                </span>
                            </div>
                            <div class="rounded-xl border border-zinc-200 bg-slate-50 px-4 py-3 dark:border-zinc-700 dark:bg-zinc-800/60">
                                <div class="flex items-center justify-between text-xs text-zinc-600 dark:text-zinc-300">
                                    <span>{{ __('Progress by destination:') }} <strong class="text-blue-800 dark:text-blue-400">{{ __(':done of :total done', ['done' => $doneCount, 'total' => $stopCount]) }}</strong></span>
                                    <span class="rounded-full border border-green-200 bg-white px-2 py-0.5 font-semibold text-green-700 dark:border-green-500/40 dark:bg-zinc-900">{{ $percent }}%</span>
                                </div>
                                <div class="mt-2 h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}">
                                    <div class="h-full rounded-full bg-emerald-500 transition-all" style="width: {{ $percent }}%"></div>
                                </div>
                            </div>

                            <ol class="mt-4 space-y-4 border-s-2 border-zinc-200 ps-6 dark:border-zinc-700">
                                @foreach ($stops as $index => $stop)
                                    @php
                                        $isDone = $stop['done_at'] !== null;
                                        $isCurrent = $index === $currentStop;
                                    @endphp
                                    <li wire:key="driver-trip-{{ $trip['id'] }}-stop-{{ $index }}" class="relative" data-test="stop-{{ $trip['id'] }}-{{ $index }}">
                                        <span @class([
                                            'absolute -start-[33px] top-0.5 size-4 rounded-full border-2 border-white shadow dark:border-zinc-900',
                                            'bg-emerald-500' => $isDone,
                                            'bg-blue-600 ring-4 ring-blue-200 dark:ring-blue-500/30' => ! $isDone && $isCurrent && ! $isComplete,
                                            'bg-zinc-300 dark:bg-zinc-600' => ! $isDone && ! $isCurrent,
                                        ]) aria-hidden="true"></span>
                                        <div class="flex flex-wrap items-start justify-between gap-2">
                                            <div class="min-w-0">
                                                <p @class(['font-bold', 'text-emerald-700 dark:text-emerald-400' => $isDone, 'text-zinc-900 dark:text-white' => ! $isDone])>{{ $index + 1 }}. {{ $stop['place'] }}</p>
                                                <p class="text-sm text-zinc-600 dark:text-zinc-300"><span class="font-semibold">{{ __('Mission:') }}</span> {{ $stop['detail'] }}</p>
                                                <span class="mt-1 inline-flex items-center gap-1 rounded-md bg-blue-50 px-2 py-0.5 text-xs font-medium text-blue-800 dark:bg-blue-500/10 dark:text-blue-300">
                                                    <span aria-hidden="true">⏱️</span>
                                                    {{ __('Appointment / passengers:') }}
                                                    {{ $stop['time'] ? __(':time hrs. / :count people', ['time' => $stop['time'], 'count' => $stop['passengers']]) : __(':count people', ['count' => $stop['passengers']]) }}
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-2">
                                                @if ($isDone)
                                                    <span class="rounded-md border border-green-200 bg-green-50 px-2 py-1 text-xs font-semibold text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300">
                                                        ✓ {{ __('Done') }} ({{ __(':time hrs.', ['time' => Date::parse($stop['done_at'])->format('H:i')]) }})
                                                    </span>
                                                    @if ($isUnderway && $index === $lastDone)
                                                        <flux:button size="xs" wire:click="undoStop('{{ $trip['id'] }}', {{ $index }})" data-test="undo-{{ $trip['id'] }}-{{ $index }}">↩ {{ __('Undo') }}</flux:button>
                                                    @endif
                                                @elseif (! $isCancelled && ! $isComplete)
                                                    <flux:button
                                                        size="xs"
                                                        variant="primary"
                                                        class="[--color-accent:var(--color-emerald-600)]"
                                                        wire:click="completeStop('{{ $trip['id'] }}', {{ $index }})"
                                                        :disabled="! ($isUnderway && $isCurrent)"
                                                        :title="$isUnderway ? null : __('Accept the job and set off first')"
                                                        data-test="complete-{{ $trip['id'] }}-{{ $index }}"
                                                    >
                                                        🏁 {{ __('Mark this stop done') }}
                                                    </flux:button>
                                                @endif
                                            </div>
                                        </div>
                                    </li>
                                @endforeach
                            </ol>
                        </div>

                        {{-- Requester --}}
                        <div class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-slate-50 px-4 py-4 text-sm dark:bg-zinc-800/60">
                            <div class="space-y-1">
                                <p class="font-bold text-zinc-900 dark:text-white"><span aria-hidden="true">👤</span> {{ __('Requester:') }} K.{{ $trip['requester_name'] }}{{ $trip['requester_department'] ? ' ('.$trip['requester_department'].')' : '' }}</p>
                                <p class="text-zinc-600 dark:text-zinc-300"><span aria-hidden="true">📝</span> {{ __('Notes / passengers:') }} {{ $trip['notes'] ?? '-' }}</p>
                                <p class="text-zinc-600 dark:text-zinc-300">
                                    <span aria-hidden="true">🧑‍✈️</span> {{ __('Driver requested by the booker:') }}
                                    <strong class="text-blue-700 dark:text-blue-400">{{ $trip['preferred_driver'] ?? __('Company driver requested') }}</strong>
                                </p>
                            </div>
                            @if ($trip['requester_phone'])
                                <a href="tel:{{ preg_replace('/[^0-9+]/', '', $trip['requester_phone']) }}" class="inline-flex items-center gap-2 rounded-full bg-emerald-500 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-600">
                                    <span aria-hidden="true">📞</span> {{ __('Call (K.:name: :phone)', ['name' => $trip['requester_name'], 'phone' => $trip['requester_phone']]) }}
                                </a>
                            @endif
                        </div>

                        {{-- Actions --}}
                        <footer class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-dashed border-zinc-200 pt-4 dark:border-zinc-700">
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($isAwaitingConfirmation)
                                    <p class="text-sm font-semibold text-amber-700 dark:text-amber-400">⏳ {{ __('You can accept this job once the approver confirms the vehicle schedule.') }}</p>
                                @elseif ($isWaiting)
                                    <p class="text-sm font-semibold text-red-600 dark:text-red-400">⚠️ {{ __('You have not accepted this job yet (accept it before setting off)') }}</p>
                                @elseif ($acceptedAt)
                                    <span class="rounded-full border border-blue-200 bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-700 dark:border-blue-500/40 dark:bg-blue-500/10 dark:text-blue-300">
                                        ✓ {{ __('Job accepted') }} ({{ __(':time hrs.', ['time' => $acceptedAt]) }})
                                    </span>
                                @endif
                                @if ($startedAt && ! $isWaiting)
                                    <span class="rounded-full border border-blue-200 bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-700 dark:border-blue-500/40 dark:bg-blue-500/10 dark:text-blue-300">
                                        🚐 {{ __('Set off') }} ({{ __(':time hrs.', ['time' => $startedAt]) }})
                                    </span>
                                @endif
                                @if ($trip['status'] === BookingStatus::Approved && ! $isAwaitingConfirmation)
                                    <flux:button size="xs" variant="ghost" icon="exclamation-triangle" wire:click="startNote('{{ $trip['id'] }}')">{{ __('Note / problem') }}</flux:button>
                                @endif
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                @if ($isAwaitingConfirmation)
                                    <flux:button disabled data-test="accept-locked-{{ $trip['id'] }}">🔒 {{ __('Accept this job') }}</flux:button>
                                @elseif ($isWaiting)
                                    <flux:button variant="primary" wire:click="acceptTrip('{{ $trip['id'] }}')" data-test="accept-{{ $trip['id'] }}">✓ {{ __('Accept this job') }}</flux:button>
                                    <flux:button disabled>🔒 {{ __('Set off (accept the job first)') }}</flux:button>
                                @elseif ($isAccepted)
                                    <flux:button variant="primary" class="[--color-accent:var(--color-emerald-600)]" wire:click="startTrip('{{ $trip['id'] }}')" data-test="start-{{ $trip['id'] }}">🚐 {{ __('Set off now') }}</flux:button>
                                @elseif ($isUnderway && $doneCount === $stopCount)
                                    <flux:button variant="primary" class="[--color-accent:var(--color-emerald-600)]" wire:click="finishTrip('{{ $trip['id'] }}')" data-test="finish-{{ $trip['id'] }}">✅ {{ __('Finish job') }}</flux:button>
                                @elseif ($isUnderway)
                                    <span class="text-sm font-semibold text-blue-700 dark:text-blue-400">{{ __('On the mission (:done/:total jobs)', ['done' => $doneCount, 'total' => $stopCount]) }}</span>
                                @elseif ($isComplete)
                                    <span class="rounded-full border border-green-300 bg-green-50 px-4 py-1.5 text-sm font-semibold text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300">
                                        <span aria-hidden="true">✅</span> {{ __('Mission completed at every destination (:done/:total jobs)', ['done' => $stopCount, 'total' => $stopCount]) }}
                                    </span>
                                @endif
                            </div>
                        </footer>
                    </article>
                @endforeach
            </div>
        @endif
    @endif

    {{-- Note / problem report --}}
    <flux:modal name="trip-note" class="w-full max-w-md">
        @if ($selectedTrip = $this->selectedTrip)
            <form wire:submit="saveNote" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Note or problem for :id', ['id' => $selectedTrip['id']]) }}</flux:heading>
                    <flux:text class="mt-1">{{ __('Problems are highlighted for the admin team on the trip.') }}</flux:text>
                </div>
                <flux:select wire:model="issueType" :label="__('Type')">
                    <flux:select.option value="">{{ __('General note (no problem)') }}</flux:select.option>
                    @foreach (TripIssue::cases() as $issue)
                        <flux:select.option wire:key="issue-{{ $issue->value }}" :value="$issue->value">{{ $issue->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:textarea wire:model="issueNote" :label="__('Details')" rows="3" :placeholder="__('e.g. Heavy traffic on Rama 4, about 20 minutes late')" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</section>
