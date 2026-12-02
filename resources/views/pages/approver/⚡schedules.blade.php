<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\DriverStore;
use App\Contracts\ScheduleSheetStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Livewire\ScheduleDispatchList;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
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
     * Trips whose mission lines are shown under their row.
     *
     * @var list<string>
     */
    public array $openMissionRows = [];

    /**
     * The fleet vehicle a booker request is being placed on (null: choose in the dispatch form).
     */
    public ?string $targetVehicle = null;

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
     * Requests waiting for a vehicle: pending ones, and approved ones without a vehicle yet. Soonest first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function waitingRequests(): array
    {
        $waiting = array_values(array_filter(
            $this->bookingRequests,
            fn (array $request): bool => $request['status'] === BookingStatus::Pending
                || ($request['status'] === BookingStatus::Approved && $request['vehicle'] === null),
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
     * Choose a booker request to place on a vehicle's row (or on any vehicle when none is given).
     */
    public function pickRequestFor(?string $vehicleLabel = null): void
    {
        abort_if($vehicleLabel !== null && ! in_array($vehicleLabel, array_column(app(VehicleStore::class)->all(), 'label'), true), 404);

        $this->targetVehicle = $vehicleLabel;

        Flux::modal('pick-booker-request')->show();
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
     * Show or hide a trip's mission lines.
     */
    public function toggleMissions(string $id): void
    {
        $this->openMissionRows = in_array($id, $this->openMissionRows, true)
            ? array_values(array_diff($this->openMissionRows, [$id]))
            : [...$this->openMissionRows, $id];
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
        unset($this->dayTrips, $this->sheetRows, $this->sheetNotes, $this->dayStatus, $this->waitingRequests, $this->draftSchedules);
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
        'draft' => ['label' => __('Draft (not sent for review)'), 'class' => 'border-zinc-300 bg-zinc-100 text-zinc-700'],
        'returned' => ['label' => __('Returned for changes'), 'class' => 'border-red-200 bg-red-50 text-red-700'],
        'pending' => ['label' => __('Waiting for the approver'), 'class' => 'border-amber-200 bg-amber-50 text-amber-800'],
        'approved' => ['label' => __('Approved (sent to drivers)'), 'class' => 'border-green-200 bg-green-50 text-green-700'],
    ];
    $dayPill = $statusPills[$this->dayStatus];

    $tripChip = function (array $trip): array {
        return match ($trip['schedule_review']) {
            \App\Enums\ScheduleReviewStatus::PendingReview => ['label' => '⏳ '.__('Waiting for the approver'), 'class' => 'border-amber-200 bg-amber-50 text-amber-800'],
            \App\Enums\ScheduleReviewStatus::ChangesRequested => ['label' => '↩ '.__('Returned for changes'), 'class' => 'border-red-200 bg-red-50 text-red-700'],
            \App\Enums\ScheduleReviewStatus::Approved => $trip['trip_progress'] === \App\Enums\TripProgress::Assigned
                ? ['label' => '⏳ '.__('Waiting for the driver'), 'class' => 'border-zinc-200 bg-zinc-100 text-zinc-600']
                : ['label' => '✓ '.($trip['trip_progress']?->label() ?? __('Approved')), 'class' => 'border-green-200 bg-green-50 text-green-700'],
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
        printSchedule() {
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
    {{-- Toolbar --}}
    <div class="space-y-4 rounded-2xl border border-zinc-200 bg-white p-4 shadow-xs sm:p-5 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="flex items-center gap-2 text-lg font-bold text-zinc-900 dark:text-white">
                <span aria-hidden="true">🚐</span> {{ __('Vehicle dispatch & fleet management') }}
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
                    <span aria-hidden="true">📋</span> {{ __('Requests from bookers (:count)', ['count' => count($this->waitingRequests)]) }}
                    @if ($waitingOnDay !== [])
                        <span class="inline-flex min-w-5 items-center justify-center rounded-full bg-red-500 px-1.5 text-xs font-bold text-white" title="{{ __('Waiting for this day') }}">{{ count($waitingOnDay) }}</span>
                    @endif
                </button>
            </nav>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span class="inline-flex items-center rounded-lg border px-3 py-1.5 text-xs font-semibold {{ $dayPill['class'] }}" data-test="day-status">{{ $dayPill['label'] }}</span>
            <flux:button size="sm" variant="primary" icon="plus" class="[--color-accent:var(--color-sky-600)]" wire:click="pickRequestFor" data-test="add-row">
                {{ __('Add vehicle / new row') }}
            </flux:button>
            <span class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-semibold text-white dark:bg-zinc-700" title="{{ __('Every change on the sheet is saved straight away.') }}">
                <span aria-hidden="true">💾</span> {{ __('Saved automatically') }}
            </span>
            <flux:button
                size="sm"
                variant="primary"
                class="[--color-accent:var(--color-emerald-600)]"
                wire:click="startScheduleSubmission"
                :disabled="$this->draftSchedules === []"
                data-test="send-for-review"
            >
                <span aria-hidden="true">📤</span> {{ __('Send to the approver') }}
            </flux:button>
            <flux:button size="sm" class="border-blue-200! text-blue-800! hover:bg-blue-50! dark:border-blue-500/40! dark:text-blue-300!" x-on:click="printSchedule()" :disabled="$view !== 'sheet'">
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
                                $note = $this->sheetNotes[$vehicle['id']] ?? ['comment' => null, 'color' => null];
                                $rowColor = $note['color'] ? $rowColors[$note['color']] : '';
                                $isLastRowOfVehicle = ($this->sheetRows[$loop->index + 1]['vehicle']['id'] ?? null) !== $vehicle['id'];
                                $rowKey = $vehicle['id'].'-'.($trip['id'] ?? 'empty');
                            @endphp
                            <tr wire:key="sheet-row-{{ $rowKey }}" class="text-center" data-test="sheet-row">
                                <td class="border border-zinc-800 px-2 py-4 font-bold dark:border-zinc-600 {{ $rowColor }}">{{ $loop->iteration }}</td>

                                {{-- Plate --}}
                                <td class="border border-zinc-800 px-2 py-2 font-bold text-zinc-900 dark:border-zinc-600 dark:text-white {{ $plateColors[$vehicle['type']->value] ?? '' }}">
                                    @if ($trip && $trip['status'] === BookingStatus::Approved)
                                        <select
                                            wire:change="changeTrip('{{ $trip['id'] }}', 'vehicle', $event.target.value)"
                                            class="w-full cursor-pointer rounded-md border border-transparent bg-transparent px-1 py-1 text-center font-bold hover:border-zinc-400 focus:border-blue-500 focus:outline-none print:appearance-none"
                                            aria-label="{{ __('Vehicle for :id', ['id' => $trip['id']]) }}"
                                        >
                                            @foreach (array_unique([$vehicle['label'], ...$assignableVehicleLabels]) as $label)
                                                <option value="{{ $label }}" @selected($label === $vehicle['label'])>{{ $label === $vehicle['label'] ? $vehicle['plate'] : $label }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span title="{{ $vehicle['model'] }}">{{ $vehicle['plate'] }}</span>
                                    @endif
                                    <div class="text-[11px] font-normal text-zinc-500">{{ $vehicle['model'] }}</div>
                                </td>

                                @if ($trip)
                                    <td class="border border-zinc-800 px-2 py-2 font-mono text-xs dark:border-zinc-600 {{ $rowColor }}">{{ $this->driverCodes[$trip['driver']] ?? '#N/A' }}</td>
                                    <td class="border border-zinc-800 px-2 py-2 font-semibold dark:border-zinc-600 {{ $rowColor }}">
                                        @if ($trip['status'] === BookingStatus::Approved)
                                            <select
                                                wire:change="changeTrip('{{ $trip['id'] }}', 'driver', $event.target.value)"
                                                class="w-full cursor-pointer rounded-md border border-transparent bg-transparent px-1 py-1 text-center font-semibold hover:border-zinc-400 focus:border-blue-500 focus:outline-none print:appearance-none"
                                                aria-label="{{ __('Driver for :id', ['id' => $trip['id']]) }}"
                                            >
                                                @foreach (array_unique([$trip['driver'], ...$assignableDriverNames]) as $driverName)
                                                    <option value="{{ $driverName }}" @selected($driverName === $trip['driver'])>{{ $driverName }}{{ isset($this->driverCodes[$driverName]) ? ' ('.$this->driverCodes[$driverName].')' : '' }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            {{ $trip['driver'] }}
                                        @endif
                                    </td>
                                    <td class="border border-zinc-800 px-2 py-2 font-semibold dark:border-zinc-600 {{ $rowColor }}">
                                        @if ($trip['status'] === BookingStatus::Approved)
                                            <button type="button" wire:click="startDispatch('{{ $trip['id'] }}')" class="rounded-md px-1 py-1 hover:bg-zinc-100 dark:hover:bg-zinc-800" title="{{ __('Change times') }}">
                                                {{ $clock($trip['departure_time']) }}{{ $trip['return_time'] ? ' / '.$clock($trip['return_time']) : '' }}
                                            </button>
                                        @else
                                            {{ $clock($trip['departure_time']) }}{{ $trip['return_time'] ? ' / '.$clock($trip['return_time']) : '' }}
                                        @endif
                                    </td>
                                    <td class="border border-zinc-800 px-2 py-2 text-xs dark:border-zinc-600 {{ $rowColor }}">{{ $trip['requester_department'] ?? '-' }}</td>
                                    <td class="border border-zinc-800 px-2 py-2 dark:border-zinc-600 {{ $rowColor }}">
                                        <div class="font-semibold text-blue-800 dark:text-blue-400">K.{{ $trip['requester_name'] }}</div>
                                        <div class="font-mono text-[11px] text-zinc-400">{{ $trip['id'] }}</div>
                                    </td>
                                @else
                                    <td class="border border-zinc-800 px-2 py-2 text-zinc-500 dark:border-zinc-600 {{ $rowColor }}">#N/A</td>
                                    <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600 {{ $rowColor }}">{{ __('Choose driver') }}</td>
                                    <td class="border border-zinc-800 px-2 py-2 dark:border-zinc-600 {{ $rowColor }}"></td>
                                    <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600 {{ $rowColor }}">{{ __('Department/Section') }}</td>
                                    <td class="border border-zinc-800 px-2 py-2 text-zinc-400 dark:border-zinc-600 {{ $rowColor }}">K.{{ __('name') }}1/K.{{ __('name') }}2</td>
                                @endif

                                {{-- Tools --}}
                                <td class="border border-zinc-800 bg-slate-50 px-2 py-2 print:hidden dark:border-zinc-600 dark:bg-zinc-800/60">
                                    <div class="flex flex-wrap items-center justify-center gap-1">
                                        @if ($trip)
                                            @php
                                                $chip = $tripChip($trip);
                                            @endphp
                                            <span class="w-full rounded-full border px-2 py-0.5 text-[11px] font-semibold {{ $chip['class'] }}">{{ $chip['label'] }}</span>
                                            <flux:button size="xs" wire:click="toggleMissions('{{ $trip['id'] }}')" class="text-violet-700! dark:text-violet-300!">
                                                {{ in_array($trip['id'], $openMissionRows, true) ? '− '.__('Hide') : '+ '.__('Details') }}
                                            </flux:button>
                                        @else
                                            <flux:button size="xs" class="border-blue-200! bg-blue-50! text-blue-700! dark:border-blue-500/40! dark:bg-blue-500/10! dark:text-blue-300!" wire:click="pickRequestFor('{{ $vehicle['label'] }}')" data-test="booker-request-{{ $vehicle['id'] }}">
                                                <span aria-hidden="true">📥</span> {{ __('Bookers\' request') }}
                                            </flux:button>
                                        @endif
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
                                    </div>
                                </td>
                            </tr>

                            {{-- Mission lines --}}
                            @if ($trip && in_array($trip['id'], $openMissionRows, true))
                                <tr wire:key="sheet-missions-{{ $rowKey }}">
                                    <td colspan="7" class="border border-zinc-800 bg-white px-3 py-3 dark:border-zinc-600 dark:bg-zinc-900">
                                        <ol class="space-y-1.5 rounded-lg border border-zinc-200 bg-slate-50 p-2 dark:border-zinc-700 dark:bg-zinc-800/60">
                                            @foreach ($missionLines($trip) as $line)
                                                <li wire:key="sheet-mission-{{ $rowKey }}-{{ $loop->index }}" class="rounded-md border border-zinc-200 bg-white px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                                    <span class="me-1 font-semibold text-blue-800 dark:text-blue-400">{{ $loop->iteration }}.</span>
                                                    {{ $line['place'] }} ({{ $line['detail'] }}
                                                    @if ($line['time'])
                                                        <span class="font-semibold text-red-600">{{ __(':time hrs.', ['time' => $line['time']]) }}</span>
                                                    @endif
                                                    / {{ __(':count people', ['count' => $line['passengers']]) }})
                                                </li>
                                            @endforeach
                                        </ol>
                                        <p class="mt-1.5 text-xs text-zinc-500">💡 {{ __('Mission lines come from the booker\'s request form.') }}</p>
                                    </td>
                                    <td class="border border-zinc-800 bg-slate-50 px-2 py-2 text-center text-xs text-zinc-500 print:hidden dark:border-zinc-600 dark:bg-zinc-800/60">
                                        <button type="button" wire:click="toggleMissions('{{ $trip['id'] }}')" class="hover:text-zinc-800">✕ {{ __('Hide') }}</button>
                                    </td>
                                </tr>
                            @endif

                            {{-- Comment --}}
                            @if ($note['comment'] && $isLastRowOfVehicle)
                                <tr wire:key="sheet-comment-{{ $vehicle['id'] }}">
                                    <td colspan="7" class="border border-zinc-800 bg-orange-100 px-4 py-3 text-start font-semibold text-red-600 dark:border-zinc-600 dark:bg-orange-500/15 dark:text-red-400">
                                        <div class="flex items-center justify-between gap-3">
                                            <span>{{ $note['comment'] }}</span>
                                            <button type="button" wire:click="clearComment('{{ $vehicle['id'] }}')" class="text-red-500 hover:text-red-700 print:hidden" aria-label="{{ __('Remove comment') }}">✕</button>
                                        </div>
                                    </td>
                                    <td class="border border-zinc-800 bg-orange-50 px-2 py-2 text-center text-xs text-orange-700 print:hidden dark:border-zinc-600 dark:bg-orange-500/10">{{ __('Comment') }}</td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @else
        {{-- Requests waiting for a vehicle --}}
        <div class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-xs sm:p-6 dark:border-zinc-700 dark:bg-zinc-900" data-test="waiting-requests">
            <h2 class="mb-4 text-lg font-bold text-zinc-900 dark:text-white">{{ __('Requests from bookers waiting for a vehicle (:count)', ['count' => count($this->waitingRequests)]) }}</h2>
            @if ($this->waitingRequests === [])
                <flux:text>{{ __('Every request has a vehicle.') }}</flux:text>
            @else
                <div class="overflow-hidden rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <flux:table class="[&_thead]:bg-slate-100/80 dark:[&_thead]:bg-zinc-900 [&_th]:px-4! [&_th]:text-xs! [&_th]:font-semibold! [&_td]:px-4! [&_td]:py-3!">
                        <flux:table.columns>
                            <flux:table.column>{{ __('Request ID') }}</flux:table.column>
                            <flux:table.column>{{ __('Date of use') }}</flux:table.column>
                            <flux:table.column>{{ __('Requester & department') }}</flux:table.column>
                            <flux:table.column>{{ __('Trip') }}</flux:table.column>
                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                            <flux:table.column align="end"></flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($this->waitingRequests as $request)
                                <flux:table.row :key="'waiting-'.$request['id']">
                                    <flux:table.cell class="font-semibold text-blue-800 dark:text-blue-400">{{ $request['id'] }}</flux:table.cell>
                                    <flux:table.cell class="whitespace-nowrap">
                                        {{ $thaiShortDate(\Illuminate\Support\Facades\Date::parse($request['travel_date'])) }}
                                        <div class="text-xs text-zinc-500">{{ $request['departure_time'] }}{{ $request['return_time'] ? ' - '.$request['return_time'] : '' }} {{ __('hrs.') }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        {{ $request['requester_name'] }}
                                        <div class="text-xs text-zinc-500">{{ $request['requester_department'] ?? '-' }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell class="max-w-72">
                                        <span aria-hidden="true">📍</span> {{ $request['destination'] }}
                                        <div class="text-xs text-zinc-500">{{ __('(:count destinations in total)', ['count' => max(1, count($request['stops']))]) }} · {{ trans_choice(':count passenger|:count passengers', $request['passengers']) }}</div>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$request['status'] === BookingStatus::Approved ? 'blue' : 'amber'">
                                            {{ $request['status'] === BookingStatus::Approved ? __('Approved (awaiting vehicle assignment)') : $request['status']->label() }}
                                        </flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        <flux:button size="sm" variant="primary" icon="truck" wire:click="dispatchRequest('{{ $request['id'] }}')">{{ __('Assign vehicle & driver') }}</flux:button>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
        </div>
    @endif

    {{-- Pick a booker request to put on a vehicle --}}
    <flux:modal name="pick-booker-request" class="w-full max-w-2xl">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Bookers\' requests waiting for a vehicle') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ $targetVehicle ? __('Choose a request to put on :vehicle.', ['vehicle' => $targetVehicle]) : __('Choose a request, then pick its vehicle and driver.') }}
                </flux:text>
            </div>
            @if ($this->waitingRequests === [])
                <flux:text>{{ __('Every request has a vehicle.') }}</flux:text>
            @else
                <ul class="max-h-96 divide-y divide-zinc-200 overflow-y-auto rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                    @foreach (array_merge($waitingOnDay, array_values(array_filter($this->waitingRequests, fn (array $request): bool => $request['travel_date'] !== $scheduleDate))) as $request)
                        <li wire:key="pick-{{ $request['id'] }}" class="flex flex-wrap items-center justify-between gap-3 p-3">
                            <div class="min-w-0 text-sm">
                                <div class="font-semibold text-zinc-900 dark:text-white">
                                    <span class="text-blue-800 dark:text-blue-400">{{ $request['id'] }}</span> · {{ $request['requester_name'] }}
                                    @if ($request['travel_date'] === $scheduleDate)
                                        <flux:badge size="sm" color="red" class="ms-1">{{ __('This day') }}</flux:badge>
                                    @endif
                                </div>
                                <div class="text-xs text-zinc-500">
                                    {{ $thaiShortDate(\Illuminate\Support\Facades\Date::parse($request['travel_date'])) }} · {{ $request['departure_time'] }}{{ $request['return_time'] ? '–'.$request['return_time'] : '' }} · 📍 {{ $request['destination'] }} · {{ trans_choice(':count passenger|:count passengers', $request['passengers']) }}
                                </div>
                            </div>
                            <flux:button size="sm" variant="primary" icon="truck" wire:click="dispatchRequest('{{ $request['id'] }}')">{{ __('Assign vehicle & driver') }}</flux:button>
                        </li>
                    @endforeach
                </ul>
            @endif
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
