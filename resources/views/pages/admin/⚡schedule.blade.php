<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\BookingSettingsStore;
use App\Enums\BookingStatus;
use App\Enums\ScheduleReviewStatus;
use App\Enums\TripProgress;
use App\Livewire\Forms\BookingRequestForm;
use App\Livewire\ScheduleDispatchList;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;

/**
 * The admin team's main page: the vehicle schedule. Add jobs (from waiting requests
 * or new), assign vehicles, drivers and 24-hour times, and send the schedule to the
 * Head of Admin for review.
 *
 * @phpstan-import-type BookingRequest from BookingRequestStore
 * @phpstan-import-type BookingRequestAttributes from BookingRequestStore
 *
 * @property-read list<BookingRequest> $unscheduledRequests
 * @property-read array<string, list<BookingRequest>> $tripsByDate
 * @property-read array{today: int, unscheduled: int, draft: int, pending_review: int, changes_requested: int} $scheduleCounts
 */
new #[Title('Vehicle schedule')] class extends ScheduleDispatchList {
    #[Url(as: 'review', except: '')]
    public string $reviewFilter = '';

    public string $addMode = 'request';

    public BookingRequestForm $jobForm;

    /**
     * Open on today's and upcoming trips.
     */
    public function mount(): void
    {
        if (! request()->has('from')) {
            $this->dateFrom = Date::today()->toDateString();
        }
    }

    /**
     * Every trip on the schedule: dispatched (approved) and completed requests.
     *
     * @return list<BookingRequest>
     */
    protected function loadBookingRequests(): array
    {
        return array_values(array_filter(
            app(BookingRequestStore::class)->forScheduleReview(),
            fn (array $bookingRequest): bool => in_array($bookingRequest['status'], [BookingStatus::Approved, BookingStatus::Completed], true),
        ));
    }

    /**
     * The schedule reads in time order, soonest first.
     */
    protected function listsLatestTripFirst(): bool
    {
        return false;
    }

    /**
     * Filter by schedule review status.
     *
     * @param  BookingRequest  $bookingRequest
     */
    protected function matchesExtraFilters(array $bookingRequest): bool
    {
        return $this->reviewFilter === '' || $bookingRequest['schedule_review']?->value === $this->reviewFilter;
    }

    /**
     * Clear every filter, including the review status.
     */
    public function clearFilters(): void
    {
        parent::clearFilters();

        $this->reviewFilter = '';
    }

    /**
     * Requests waiting for a vehicle and driver, soonest trip first: pending ones, and
     * ones the approver has approved without a vehicle yet.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function unscheduledRequests(): array
    {
        $waiting = array_values(array_filter(
            app(BookingRequestStore::class)->all(),
            fn (array $bookingRequest): bool => $bookingRequest['status'] === BookingStatus::Pending
                || ($bookingRequest['status'] === BookingStatus::Approved && $bookingRequest['vehicle'] === null),
        ));

        usort($waiting, fn (array $first, array $second): int => [$first['travel_date'], $first['departure_time']] <=> [$second['travel_date'], $second['departure_time']]);

        return $waiting;
    }

    /**
     * Filtered trips grouped by travel date.
     *
     * @return array<string, list<BookingRequest>>
     */
    #[Computed]
    public function tripsByDate(): array
    {
        $grouped = [];

        foreach ($this->filteredBookingRequests as $trip) {
            $grouped[$trip['travel_date']][] = $trip;
        }

        return $grouped;
    }

    /**
     * Counts for the summary cards. Review counts only include upcoming (approved) trips.
     *
     * @return array{today: int, unscheduled: int, draft: int, pending_review: int, changes_requested: int}
     */
    #[Computed]
    public function scheduleCounts(): array
    {
        $today = Date::today()->toDateString();
        $counts = ['today' => 0, 'unscheduled' => count($this->unscheduledRequests), 'draft' => 0, 'pending_review' => 0, 'changes_requested' => 0];

        foreach ($this->bookingRequests as $trip) {
            if ($trip['status'] !== BookingStatus::Approved) {
                continue;
            }

            if ($trip['travel_date'] === $today) {
                $counts['today']++;
            }

            match ($trip['schedule_review']) {
                ScheduleReviewStatus::Draft => $counts['draft']++,
                ScheduleReviewStatus::PendingReview => $counts['pending_review']++,
                ScheduleReviewStatus::ChangesRequested => $counts['changes_requested']++,
                default => null,
            };
        }

        return $counts;
    }

    /**
     * Show only today's trips.
     */
    public function showToday(): void
    {
        $this->dateFrom = Date::today()->toDateString();
        $this->dateTo = Date::today()->toDateString();
        $this->reviewFilter = '';
    }

    /**
     * Open the "add job" modal: pick a waiting request, or create a new job.
     */
    public function startAddingJob(): void
    {
        $this->jobForm->reset();
        $this->jobForm->travel_date = Date::tomorrow()->toDateString();
        $this->jobForm->departure_time = '09:00';
        $this->jobForm->origin = app(BookingSettingsStore::class)->get()['default_origin'];
        $this->vehicle = '';
        $this->driver = '';
        $this->approvalNote = '';
        $this->addMode = $this->unscheduledRequests === [] ? 'new' : 'request';
        $this->resetErrorBag();

        Flux::modal('add-job')->show();
    }

    /**
     * Create a new job and put it straight on the schedule with its vehicle and driver.
     * Optionally send it to the Head of Admin for review at the same time.
     */
    public function createJob(bool $sendForReview = false): void
    {
        $details = $this->jobForm->validatedTripDetails();

        if (! $this->assignmentIsValid($this->unsavedBookingRequest($details), $details['departure_time'], $details['return_time'])) {
            return;
        }

        $store = app(BookingRequestStore::class);
        $created = $store->create($details, auth()->user());

        $dispatched = $store->assign(
            $created['id'],
            auth()->user(),
            $this->vehicle,
            $this->driver,
            $details['departure_time'],
            $details['return_time'],
            filled($this->approvalNote) ? trim($this->approvalNote) : null,
        );

        $isSentForReview = $sendForReview && $this->sendForReviewIfReady($dispatched);

        $this->refreshBookingRequests();

        Flux::modal('add-job')->close();
        Flux::toast(variant: 'success', text: $isSentForReview
            ? __('Job :id added to the schedule and sent to the Head of Admin for review.', ['id' => $created['id']])
            : __('Job :id added to the schedule.', ['id' => $created['id']]));
    }

    /**
     * A not-yet-saved request with the new job's details, for the assignment checks.
     *
     * @param  BookingRequestAttributes  $details
     * @return BookingRequest
     */
    protected function unsavedBookingRequest(array $details): array
    {
        $now = Date::now()->toIso8601String();

        return [
            ...$details,
            'id' => '',
            'requester_id' => auth()->id(),
            'requester_name' => (string) auth()->user()?->name,
            'requester_department' => null,
            'status' => BookingStatus::Pending,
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
    }

    /**
     * Forget cached computed data after the store changes.
     */
    protected function refreshBookingRequests(): void
    {
        parent::refreshBookingRequests();

        unset($this->unscheduledRequests, $this->tripsByDate, $this->scheduleCounts);
    }
}; ?>

@php
    $today = Date::today()->toDateString();
@endphp

<x-pages::admin.layout :heading="__('Vehicle schedule')" :subheading="__('Plan every trip: add jobs, assign vehicles and drivers with 24-hour times, then send the schedule to the Head of Admin.')">
    <x-admin.schedule-notifications :returned="$this->returnedSchedules" :drafts="$this->draftSchedules" />

    {{-- Summary --}}
    <div class="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-5" data-test="schedule-summary">
        @foreach ([
            ['key' => 'today', 'label' => __('Trips today'), 'icon' => 'calendar-days', 'action' => 'showToday', 'active' => $dateFrom === $today && $dateTo === $today],
            ['key' => 'unscheduled', 'label' => __('Waiting for a vehicle'), 'icon' => 'inbox-arrow-down', 'action' => 'startAddingJob', 'active' => false],
            ['key' => ScheduleReviewStatus::Draft->value, 'label' => ScheduleReviewStatus::Draft->label(), 'icon' => ScheduleReviewStatus::Draft->icon(), 'action' => null, 'active' => $reviewFilter === ScheduleReviewStatus::Draft->value],
            ['key' => ScheduleReviewStatus::PendingReview->value, 'label' => ScheduleReviewStatus::PendingReview->label(), 'icon' => ScheduleReviewStatus::PendingReview->icon(), 'action' => null, 'active' => $reviewFilter === ScheduleReviewStatus::PendingReview->value],
            ['key' => ScheduleReviewStatus::ChangesRequested->value, 'label' => ScheduleReviewStatus::ChangesRequested->label(), 'icon' => ScheduleReviewStatus::ChangesRequested->icon(), 'action' => null, 'active' => $reviewFilter === ScheduleReviewStatus::ChangesRequested->value],
        ] as $card)
            <button
                type="button"
                wire:key="schedule-card-{{ $card['key'] }}"
                @if ($card['action'])
                    wire:click="{{ $card['action'] }}"
                @else
                    wire:click="$set('reviewFilter', '{{ $card['active'] ? '' : $card['key'] }}')"
                @endif
                @class([
                    'rounded-xl border p-4 text-start transition hover:border-zinc-400 dark:hover:border-zinc-500',
                    'border-zinc-800 dark:border-white' => $card['active'],
                    'border-zinc-200 dark:border-zinc-700' => ! $card['active'],
                ])
            >
                <div class="flex items-center justify-between gap-2">
                    <flux:text>{{ $card['label'] }}</flux:text>
                    <flux:icon :icon="$card['icon']" variant="mini" class="shrink-0 text-zinc-400" />
                </div>
                <div class="mt-2 text-3xl font-semibold tabular-nums text-zinc-800 dark:text-white">{{ $this->scheduleCounts[$card['key']] }}</div>
            </button>
        @endforeach
    </div>

    <flux:card class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <flux:heading size="lg" level="2">{{ __('Vehicle schedule') }}</flux:heading>
                <flux:text>{{ __('Trips in time order, grouped by day.') }}</flux:text>
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($this->draftSchedules !== [])
                    <flux:button icon="paper-airplane" wire:click="startScheduleSubmission">{{ __('Send vehicle schedule') }}</flux:button>
                @endif
                <flux:button variant="primary" icon="plus" wire:click="startAddingJob" data-test="add-job-button">{{ __('Add job') }}</flux:button>
            </div>
        </div>

        {{-- Filters --}}
        <div class="grid gap-4 md:grid-cols-[1fr_auto_auto]">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :label="__('Search')" :placeholder="__('Search by reference, requester, place or purpose')" clearable />
            <flux:input type="date" wire:model.live="dateFrom" :label="__('Travel date from')" :max="$dateTo ?: null" />
            <flux:input type="date" wire:model.live="dateTo" :label="__('Travel date to')" :min="$dateFrom ?: null" />
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <div class="-mx-1 overflow-x-auto px-1">
                <flux:radio.group wire:model.live="reviewFilter" variant="segmented" size="sm" class="w-max">
                    <flux:radio value="" :label="__('All')" />
                    @foreach (ScheduleReviewStatus::cases() as $option)
                        <flux:radio wire:key="schedule-filter-{{ $option->value }}" :value="$option->value" :label="$option->label()" />
                    @endforeach
                </flux:radio.group>
            </div>
            <flux:button size="xs" wire:click="applyDatePreset('upcoming')">{{ __('Upcoming trips') }}</flux:button>
            <flux:button size="xs" wire:click="applyDatePreset('past')">{{ __('Past trips') }}</flux:button>
            @if ($this->hasActiveFilters || $reviewFilter !== '')
                <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="clearFilters" class="ms-auto">{{ __('Clear filters') }}</flux:button>
            @endif
        </div>

        @if ($this->hasInvalidDateRange)
            <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('The start date must be on or before the end date.')" />
        @endif

        {{-- Schedule grouped by day --}}
        @forelse ($this->tripsByDate as $date => $trips)
            <div wire:key="schedule-day-{{ $date }}" class="space-y-2" data-test="schedule-day">
                <div class="flex items-center gap-2 text-sm font-medium text-zinc-500">
                    <x-travel-date :date="$date" />
                    @if ($date === $today)
                        <flux:badge size="sm" color="sky">{{ __('Today') }}</flux:badge>
                    @endif
                    <span class="text-xs font-normal">· {{ trans_choice(':count trip|:count trips', count($trips)) }}</span>
                </div>

                <flux:table>
                    <flux:table.columns>
                        <flux:table.column class="w-28">{{ __('Time (24h)') }}</flux:table.column>
                        <flux:table.column>{{ __('Trip') }}</flux:table.column>
                        <flux:table.column>{{ __('Vehicle') }}</flux:table.column>
                        <flux:table.column>{{ __('Driver') }}</flux:table.column>
                        <flux:table.column>{{ __('Schedule') }}</flux:table.column>
                        <flux:table.column></flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($trips as $trip)
                            @php
                                $review = $trip['schedule_review'];
                                $progress = $trip['trip_progress'] ?? TripProgress::Assigned;
                            @endphp
                            <flux:table.row :key="$trip['id']">
                                <flux:table.cell class="whitespace-nowrap font-mono tabular-nums">
                                    <div class="font-semibold text-zinc-800 dark:text-white">{{ $trip['departure_time'] }}</div>
                                    @if ($trip['return_time'])
                                        <div class="text-xs text-zinc-500">{{ __('until :time', ['time' => $trip['return_time']]) }}</div>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>
                                    <div class="font-medium text-zinc-800 dark:text-white">{{ $trip['origin'] }} → {{ $trip['destination'] }}</div>
                                    <div class="text-xs text-zinc-500">
                                        <span class="font-mono">{{ $trip['id'] }}</span> · {{ $trip['requester_name'] }} · {{ trans_choice(':count passenger|:count passengers', $trip['passengers']) }}
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell class="text-zinc-800 dark:text-white">{{ $trip['vehicle'] }}</flux:table.cell>
                                <flux:table.cell class="text-zinc-800 dark:text-white">{{ $trip['driver'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <div class="flex flex-col items-start gap-1">
                                        @if ($trip['status'] === BookingStatus::Completed)
                                            <flux:badge size="sm" :color="$trip['status']->color()" :icon="$trip['status']->icon()" inset="top bottom">{{ $trip['status']->label() }}</flux:badge>
                                        @else
                                            <flux:badge size="sm" :color="$review->color()" :icon="$review->icon()" inset="top bottom" data-test="review-{{ $trip['id'] }}">{{ $review->label() }}</flux:badge>
                                            @if ($review === ScheduleReviewStatus::Approved)
                                                <flux:badge size="sm" :color="$progress->color()" :icon="$progress->icon()" inset="top bottom">{{ $progress->label() }}</flux:badge>
                                            @endif
                                        @endif
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" inset="top bottom" :aria-label="__('Actions for :id', ['id' => $trip['id']])" />
                                        <flux:menu>
                                            <flux:menu.item icon="eye" wire:click="showBookingRequest('{{ $trip['id'] }}')">{{ __('View details') }}</flux:menu.item>
                                            @if ($trip['status'] === BookingStatus::Approved)
                                                <flux:menu.item icon="truck" wire:click="startDispatch('{{ $trip['id'] }}')">{{ __('Edit vehicle, driver & times') }}</flux:menu.item>
                                            @endif
                                            @if ($this->canSubmitSchedule($trip))
                                                <flux:menu.item icon="paper-airplane" wire:click="startScheduleSubmission('{{ $trip['id'] }}')">{{ __('Send schedule to Head of Admin') }}</flux:menu.item>
                                            @endif
                                        </flux:menu>
                                    </flux:dropdown>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        @empty
            <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-600">
                <flux:icon.calendar-days class="size-10 text-zinc-400" />
                <flux:heading>{{ __('No trips on the schedule') }}</flux:heading>
                <flux:text>{{ __('Add a job to start planning.') }}</flux:text>
                <div class="flex gap-2">
                    @if ($this->hasActiveFilters || $reviewFilter !== '')
                        <flux:button size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</flux:button>
                    @endif
                    <flux:button size="sm" variant="primary" icon="plus" wire:click="startAddingJob">{{ __('Add job') }}</flux:button>
                </div>
            </div>
        @endforelse
    </flux:card>

    {{-- Add a job: from a waiting request, or a new one --}}
    <flux:modal name="add-job" class="w-full max-w-2xl">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Add a job to the schedule') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Pick a request that is waiting for a vehicle, or create a new job directly.') }}</flux:text>
            </div>

            <flux:radio.group wire:model.live="addMode" variant="segmented" size="sm" class="w-max">
                <flux:radio value="request" :label="__('Waiting requests').' ('.count($this->unscheduledRequests).')'" />
                <flux:radio value="new" :label="__('New job')" />
            </flux:radio.group>

            @if ($addMode === 'request')
                @if ($this->unscheduledRequests === [])
                    <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-zinc-300 px-6 py-8 text-center dark:border-zinc-600">
                        <flux:icon.check-badge class="size-8 text-zinc-400" />
                        <flux:text>{{ __('Every request already has a vehicle.') }}</flux:text>
                        <flux:button size="sm" wire:click="$set('addMode', 'new')">{{ __('Create a new job') }}</flux:button>
                    </div>
                @else
                    <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700" data-test="waiting-requests">
                        @foreach ($this->unscheduledRequests as $waiting)
                            <li wire:key="waiting-{{ $waiting['id'] }}" class="flex flex-wrap items-center justify-between gap-3 p-3">
                                <div class="min-w-0 text-sm">
                                    <div class="font-medium text-zinc-800 dark:text-white">{{ $waiting['origin'] }} → {{ $waiting['destination'] }}</div>
                                    <div class="text-xs text-zinc-500">
                                        <span class="font-mono">{{ $waiting['id'] }}</span> ·
                                        <x-travel-date :date="$waiting['travel_date']" />
                                        <span class="font-mono">{{ $waiting['departure_time'] }}{{ $waiting['return_time'] ? '–'.$waiting['return_time'] : '' }}</span> ·
                                        {{ $waiting['requester_name'] }} · {{ trans_choice(':count passenger|:count passengers', $waiting['passengers']) }}
                                    </div>
                                </div>
                                <flux:button size="sm" variant="primary" icon="truck" wire:click="startDispatch('{{ $waiting['id'] }}')">{{ __('Assign vehicle & driver') }}</flux:button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                </div>
            @else
                <form wire:submit="createJob" class="space-y-6">
                    <x-booking-request-fields model="jobForm" />

                    <div class="grid gap-5 sm:grid-cols-2">
                        <flux:select wire:model="vehicle" :label="__('Vehicle')" :placeholder="__('Choose a vehicle')">
                            @foreach ($this->assignableVehicles as $option)
                                <flux:select.option wire:key="job-vehicle-{{ $option['id'] }}" :value="$option['label']">
                                    {{ $option['label'] }} ({{ __(':seats seats', ['seats' => $option['seats']]) }})
                                </flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model="driver" :label="__('Driver')" :placeholder="__('Choose a driver')">
                            @foreach ($this->assignableDrivers as $option)
                                <flux:select.option wire:key="job-driver-{{ $option['id'] }}" :value="$option['name']">{{ $option['name'] }} · {{ $option['phone'] }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    <div class="flex flex-wrap justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" data-test="create-job-button">{{ __('Add to schedule') }}</flux:button>
                        <flux:button type="button" variant="primary" icon="paper-airplane" wire:click="createJob(true)">{{ __('Add and send for review') }}</flux:button>
                    </div>
                </form>
            @endif
        </div>
    </flux:modal>

    {{-- Trip detail --}}
    <flux:modal name="booking-request-detail" wire:close="closeBookingRequest" class="w-full max-w-2xl">
        @if ($selectedRequest = $this->selectedBookingRequest)
            <div class="space-y-6">
                <div class="flex flex-wrap items-start justify-between gap-3 pe-8">
                    <div>
                        <flux:text class="font-mono text-xs">{{ $selectedRequest['id'] }}</flux:text>
                        <flux:heading size="lg">{{ $selectedRequest['origin'] }} → {{ $selectedRequest['destination'] }}</flux:heading>
                    </div>
                    <flux:badge :color="$selectedRequest['status']->color()" :icon="$selectedRequest['status']->icon()">{{ $selectedRequest['status']->label() }}</flux:badge>
                </div>

                <x-schedule-review-panel :booking-request="$selectedRequest" />

                <x-booking-request-details :booking-request="$selectedRequest" show-requester />

                <div class="flex flex-wrap justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                    @if ($selectedRequest['status'] === BookingStatus::Approved)
                        <flux:button icon="truck" wire:click="startDispatch('{{ $selectedRequest['id'] }}')">{{ __('Edit vehicle, driver & times') }}</flux:button>
                    @endif
                    @if ($this->canSubmitSchedule($selectedRequest))
                        <flux:button variant="primary" icon="paper-airplane" wire:click="startScheduleSubmission('{{ $selectedRequest['id'] }}')">{{ __('Send schedule to Head of Admin') }}</flux:button>
                    @endif
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Dispatch: vehicle, driver and 24-hour times (stacks above "add job" when opened from it) --}}
    <x-admin.dispatch-modal :booking-request="$this->selectedBookingRequest" :vehicles="$this->assignableVehicles" :drivers="$this->assignableDrivers" />

    {{-- Send schedule(s) to the Head of Admin --}}
    <x-admin.submit-schedule-modal :schedules="$isSubmittingAllSchedules ? $this->draftSchedules : array_filter([$this->selectedBookingRequest])" />
</x-pages::admin.layout>
