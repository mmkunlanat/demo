<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\DriverStore;
use App\Contracts\StaffDirectory;
use App\Enums\BookingStage;
use App\Enums\BookingStatus;
use App\Livewire\BookingRequestList;
use App\Livewire\Forms\BookingRequestForm;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;

/**
 * @phpstan-import-type BookingRequest from BookingRequestStore
 *
 * @property-read array<string, string> $driverPhones
 * @property-read string|null $viewerDepartment
 */
new #[Title('Vehicle booking')] class extends BookingRequestList {
    public BookingRequestForm $editForm;

    public ?string $selectedId = null;

    public bool $isEditing = false;

    public string $cancellationReason = '';

    /**
     * The travel date (the day the booker needs the vehicle) to show requests for.
     */
    #[Url(as: 'date', except: '')]
    public string $travelDate = '';

    /**
     * Whose requests are listed: the booker's own ("mine"), every request made for the
     * booker's department ("department"), or other departments' requests naming it ("mentioned").
     */
    #[Url(as: 'view', except: 'mine')]
    public string $scope = 'mine';

    /**
     * The request lists the booker can switch between.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        return ['mine', 'department', 'mentioned'];
    }

    /**
     * Statuses that get a summary card (and can be filtered on) on this page.
     * Cancelled requests are still listed under "All requests".
     *
     * @return list<BookingStatus>
     */
    public function summaryStatuses(): array
    {
        return [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Rejected, BookingStatus::Completed];
    }

    /**
     * This page only offers the status cards and the travel date search, so ignore
     * any search or date range left in an old link (?q=, ?from=, ?to=), and any
     * status that has no card (e.g. ?status=cancelled).
     */
    public function mount(): void
    {
        $this->reset('search', 'dateFrom', 'dateTo');

        if ($this->statusFilter !== '' && ! in_array(BookingStatus::tryFrom($this->statusFilter), $this->summaryStatuses(), true)) {
            $this->reset('statusFilter');
        }

        if (! in_array($this->scope, $this->scopes(), true)) {
            $this->reset('scope');
        }
    }

    /**
     * The booker's own requests, or those of (or naming) their department, by the chosen scope.
     *
     * @return list<BookingRequest>
     */
    protected function loadBookingRequests(): array
    {
        $store = app(BookingRequestStore::class);
        $department = $this->viewerDepartment;

        if ($this->scope === 'mine') {
            return $store->forRequester(auth()->user());
        }

        if ($department === null) {
            return [];
        }

        return array_values(array_filter(
            $store->forDepartment($department),
            fn (array $bookingRequest): bool => ($bookingRequest['requester_department'] === $department) === ($this->scope === 'department'),
        ));
    }

    /**
     * The signed-in booker's department, which decides the department lists they can read.
     */
    #[Computed]
    public function viewerDepartment(): ?string
    {
        return app(StaffDirectory::class)->departmentOf(auth()->user());
    }

    /**
     * Switch between the booker's own requests and their department's lists.
     */
    public function updatedScope(): void
    {
        if (! in_array($this->scope, $this->scopes(), true)) {
            $this->reset('scope');
        }

        $this->refreshBookingRequests();
    }

    /**
     * Determine whether the signed-in booker made the request (only they may edit or cancel it).
     *
     * @param  BookingRequest  $bookingRequest
     */
    public function isOwnBookingRequest(array $bookingRequest): bool
    {
        return $bookingRequest['requester_id'] === auth()->id();
    }

    /**
     * Keep only the requests whose travel date is the chosen day (not the day they were submitted).
     *
     * @param  BookingRequest  $bookingRequest
     */
    protected function matchesExtraFilters(array $bookingRequest): bool
    {
        $travelDate = $this->validDateOrNull($this->travelDate);

        return $travelDate === null || $bookingRequest['travel_date'] === $travelDate;
    }

    /**
     * The booker's history reads like a log: the most recently submitted request first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function filteredBookingRequests(): array
    {
        $requests = parent::filteredBookingRequests();

        usort($requests, fn (array $first, array $second): int => [$second['created_at'], $second['id']] <=> [$first['created_at'], $first['id']]);

        return $requests;
    }

    /**
     * Determine whether a status or travel date filter is applied.
     */
    #[Computed]
    public function hasActiveFilters(): bool
    {
        return parent::hasActiveFilters() || $this->travelDate !== '';
    }

    /**
     * Clear every filter, including the travel date.
     */
    public function clearFilters(): void
    {
        parent::clearFilters();

        $this->travelDate = '';
    }

    /**
     * Show every request again after a travel date search.
     */
    public function clearTravelDate(): void
    {
        $this->travelDate = '';
    }

    /**
     * Phone numbers of the drivers, keyed by name, for the assigned driver line.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function driverPhones(): array
    {
        return collect(app(DriverStore::class)->all())->pluck('phone', 'name')->all();
    }

    /**
     * Ask to cancel a request straight from its row in the list.
     */
    public function confirmCancellationFor(string $id): void
    {
        abort_if($this->findOwnBookingRequest($id) === null, 404);

        $this->selectedId = $id;
        unset($this->selectedBookingRequest);

        $this->confirmCancellation();
    }

    /**
     * The booking request currently open in the detail modal.
     *
     * @return BookingRequest|null
     */
    #[Computed]
    public function selectedBookingRequest(): ?array
    {
        return $this->selectedId === null ? null : $this->findVisibleBookingRequest($this->selectedId);
    }

    /**
     * Open the detail modal for a request the booker may read: their own, their department's,
     * or one naming their department.
     */
    public function showBookingRequest(string $id): void
    {
        abort_if($this->findVisibleBookingRequest($id) === null, 404);

        $this->selectedId = $id;
        $this->isEditing = false;
        $this->editForm->resetErrorBag();
        unset($this->selectedBookingRequest);

        Flux::modal('booking-request-detail')->show();
    }

    /**
     * Reset modal state once the detail modal is closed.
     */
    public function closeBookingRequest(): void
    {
        $this->selectedId = null;
        $this->isEditing = false;
        $this->cancellationReason = '';
    }

    /**
     * Switch the detail modal into edit mode.
     */
    public function startEditing(): void
    {
        $bookingRequest = $this->selectedBookingRequestOrFail();

        abort_unless($bookingRequest['status']->isEditable(), 403);

        $this->editForm->fillFromOwnBookingRequest($bookingRequest);
        $this->isEditing = true;
    }

    /**
     * Leave edit mode without saving.
     */
    public function stopEditing(): void
    {
        $this->isEditing = false;
        $this->editForm->resetErrorBag();
    }

    /**
     * Save the edited trip details.
     */
    public function saveChanges(): void
    {
        $bookingRequest = $this->selectedBookingRequestOrFail();

        abort_unless($bookingRequest['status']->isEditable(), 403);

        app(BookingRequestStore::class)->update($bookingRequest['id'], $this->editForm->validatedTripDetails());

        $this->isEditing = false;
        $this->refreshBookingRequests();

        Flux::toast(variant: 'success', text: __('Request :id updated.', ['id' => $bookingRequest['id']]));
    }

    /**
     * Ask the booker to confirm cancelling the selected request.
     */
    public function confirmCancellation(): void
    {
        abort_unless($this->selectedBookingRequestOrFail()['status']->isCancellableByBooker(), 403);

        $this->cancellationReason = '';
        $this->resetErrorBag('cancellationReason');

        Flux::modal('confirm-cancellation')->show();
    }

    /**
     * Cancel the selected booking request.
     */
    public function cancelBookingRequest(): void
    {
        $bookingRequest = $this->selectedBookingRequestOrFail();

        abort_unless($bookingRequest['status']->isCancellableByBooker(), 403);

        $this->validate(['cancellationReason' => ['nullable', 'string', 'max:255']]);

        app(BookingRequestStore::class)->cancel(
            $bookingRequest['id'],
            filled($this->cancellationReason) ? trim($this->cancellationReason) : __('Cancelled by booker.'),
        );

        $this->cancellationReason = '';
        $this->refreshBookingRequests();

        Flux::modal('confirm-cancellation')->close();
        Flux::toast(variant: 'warning', text: __('Request :id cancelled.', ['id' => $bookingRequest['id']]));
    }

    /**
     * Find a request only when it belongs to the signed-in booker.
     *
     * @return BookingRequest|null
     */
    protected function findOwnBookingRequest(string $id): ?array
    {
        $bookingRequest = app(BookingRequestStore::class)->find($id);

        return $bookingRequest !== null && $this->isOwnBookingRequest($bookingRequest) ? $bookingRequest : null;
    }

    /**
     * Find a request the booker may read: their own, or one made for or naming their department.
     *
     * @return BookingRequest|null
     */
    protected function findVisibleBookingRequest(string $id): ?array
    {
        $bookingRequest = app(BookingRequestStore::class)->find($id);
        $department = $this->viewerDepartment;

        if ($bookingRequest === null) {
            return null;
        }

        $concernsDepartment = $department !== null
            && ($bookingRequest['requester_department'] === $department || in_array($department, $bookingRequest['related_departments'], true));

        return $this->isOwnBookingRequest($bookingRequest) || $concernsDepartment ? $bookingRequest : null;
    }

    /**
     * @return BookingRequest
     */
    protected function selectedBookingRequestOrFail(): array
    {
        abort_if($this->selectedId === null, 404);

        return $this->findOwnBookingRequest($this->selectedId) ?? abort(404);
    }

    /**
     * Forget cached computed data after the store changes.
     */
    protected function refreshBookingRequests(): void
    {
        parent::refreshBookingRequests();

        unset($this->selectedBookingRequest);
    }
}; ?>

<section class="booker-theme flex w-full flex-col gap-6">
    <x-booker.rules-banner />

    <x-booker.tabs />

    @php
        /*
         * Colour tones for each BookingStatus::color(), written out in full so Tailwind can find the classes.
         */
        $statusTones = [
            'blue' => ['icon' => 'bg-blue-100 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300', 'active' => 'border-blue-500 ring-2 ring-blue-500/25 dark:border-blue-400', 'pill' => 'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300', 'dot' => 'bg-blue-500'],
            'amber' => ['icon' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300', 'active' => 'border-amber-500 ring-2 ring-amber-500/25 dark:border-amber-400', 'pill' => 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300', 'dot' => 'bg-amber-500'],
            'green' => ['icon' => 'bg-green-100 text-green-700 dark:bg-green-500/15 dark:text-green-300', 'active' => 'border-green-500 ring-2 ring-green-500/25 dark:border-green-400', 'pill' => 'border-green-200 bg-green-50 text-green-700 dark:border-green-500/30 dark:bg-green-500/10 dark:text-green-300', 'dot' => 'bg-green-500'],
            'red' => ['icon' => 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300', 'active' => 'border-red-500 ring-2 ring-red-500/25 dark:border-red-400', 'pill' => 'border-red-200 bg-red-50 text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300', 'dot' => 'bg-red-500'],
            'zinc' => ['icon' => 'bg-zinc-100 text-zinc-600 dark:bg-zinc-500/15 dark:text-zinc-300', 'active' => 'border-zinc-500 ring-2 ring-zinc-500/25 dark:border-zinc-400', 'pill' => 'border-zinc-200 bg-zinc-50 text-zinc-600 dark:border-zinc-600 dark:bg-zinc-500/10 dark:text-zinc-300', 'dot' => 'bg-zinc-400'],
        ];

        $summaryCards = [
            ['value' => '', 'label' => __('All requests'), 'icon' => 'clipboard-document-list', 'tone' => 'blue'],
            ...array_map(
                fn (BookingStatus $status): array => ['value' => $status->value, 'label' => $status->label(), 'icon' => $status->icon(), 'tone' => $status->color()],
                $this->summaryStatuses(),
            ),
        ];
    @endphp

    {{-- Page title --}}
    <div class="flex items-center gap-4">
        <span class="hidden size-12 shrink-0 items-center justify-center rounded-2xl bg-blue-600 text-white shadow-sm shadow-blue-600/30 sm:flex">
            <flux:icon.truck class="size-6" />
        </span>
        <div>
            <flux:heading size="xl" level="1">{{ __('Vehicle booking') }}</flux:heading>
            <flux:text class="max-w-prose">{{ __('Request a vehicle for your trip and follow each request from submission to completion.') }}</flux:text>
        </div>
    </div>

    {{-- Status summary: each card also filters the list --}}
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5" data-test="booking-summary" role="group" aria-label="{{ __('Status') }}">
        @foreach ($summaryCards as $card)
            @php
                $isActive = $statusFilter === $card['value'];
            @endphp
            <button
                type="button"
                wire:key="summary-{{ $card['value'] ?: 'all' }}"
                wire:click="$set('statusFilter', '{{ $card['value'] }}')"
                aria-pressed="{{ $isActive ? 'true' : 'false' }}"
                @class([
                    'group flex flex-col gap-3 rounded-2xl border bg-white p-4 text-start shadow-xs transition hover:-translate-y-0.5 hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-500 dark:bg-zinc-900',
                    $statusTones[$card['tone']]['active'] => $isActive,
                    'border-zinc-200 dark:border-zinc-700' => ! $isActive,
                ])
            >
                <span class="flex items-center justify-between gap-2">
                    <span class="flex size-9 items-center justify-center rounded-xl {{ $statusTones[$card['tone']]['icon'] }}">
                        <flux:icon :icon="$card['icon']" variant="mini" />
                    </span>
                    @if ($isActive)
                        <flux:icon.check-circle variant="mini" class="text-blue-600 dark:text-blue-400" />
                    @endif
                </span>
                <span>
                    <span class="block text-2xl font-semibold tabular-nums text-zinc-900 dark:text-white">{{ $this->statusCounts[$card['value']] }}</span>
                    <span class="block truncate text-sm text-zinc-500 dark:text-zinc-400">{{ $card['label'] }}</span>
                </span>
            </button>
        @endforeach
    </div>

    {{-- My vehicle request history and status --}}
    <flux:card class="space-y-6 rounded-2xl p-5! shadow-xs sm:p-7!" data-test="booking-history">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <flux:heading size="xl" level="2" class="flex items-center gap-2">
                    <span aria-hidden="true">📋</span>
                    {{ __('My vehicle request history and status') }}
                </flux:heading>
                <flux:text class="mt-1">{{ __('Track your trip schedule, check request status and print the request form.') }}</flux:text>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <div class="flex items-center gap-2 rounded-lg border border-zinc-200 bg-white px-3 py-1.5 shadow-xs dark:border-zinc-700 dark:bg-zinc-900">
                    <label for="history-travel-date" class="flex items-center gap-1.5 text-sm font-medium whitespace-nowrap text-zinc-700 dark:text-zinc-200">
                        <span aria-hidden="true">📅</span>
                        {{ __('Search date:') }}
                    </label>
                    <input
                        id="history-travel-date"
                        type="date"
                        wire:model.live="travelDate"
                        title="{{ __('Show requests whose travel date is this day') }}"
                        class="h-9 rounded-md border border-zinc-300 bg-white px-2.5 text-sm font-medium text-zinc-800 shadow-xs focus:border-blue-500 focus:ring-2 focus:ring-blue-500/30 focus:outline-none dark:border-zinc-600 dark:bg-zinc-800 dark:text-white dark:scheme-dark"
                        data-test="travel-date-filter"
                    />
                    @if ($travelDate !== '')
                        <flux:button size="xs" variant="subtle" icon="x-mark" wire:click="clearTravelDate" :aria-label="__('Clear date')" data-test="clear-travel-date" />
                    @endif
                </div>

                <flux:button variant="primary" icon="plus" :href="route('booker.create')" wire:navigate>
                    {{ __('Fill in a vehicle request') }}
                </flux:button>
            </div>
        </div>

        {{-- Whose requests: mine, my department's, or other departments' naming mine (read only) --}}
        @php
            $scopeLabels = [
                'mine' => __('My requests'),
                'department' => __('My department\'s requests'),
                'mentioned' => __('Requests naming my department'),
            ];
        @endphp
        <div class="flex flex-wrap items-center gap-3">
            <flux:radio.group wire:model.live="scope" variant="segmented" size="sm" data-test="request-scope">
                @foreach ($this->scopes() as $scopeOption)
                    <flux:radio :value="$scopeOption" :label="$scopeLabels[$scopeOption]" wire:key="scope-{{ $scopeOption }}" />
                @endforeach
            </flux:radio.group>
            @if ($scope !== 'mine')
                <flux:text class="text-xs" data-test="scope-hint">
                    @if ($this->viewerDepartment)
                        {{ __('Department: :department · view only — only the booker can edit or cancel a request.', ['department' => $this->viewerDepartment]) }}
                    @else
                        {{ __('Your account has no department, so there are no department requests to show.') }}
                    @endif
                </flux:text>
            @endif
        </div>

        @if (count($this->filteredBookingRequests) === 0)
            <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-600" data-test="history-empty">
                <span class="flex size-14 items-center justify-center rounded-full bg-blue-50 text-blue-500 dark:bg-blue-950/60 dark:text-blue-400">
                    <flux:icon.calendar-days class="size-7" />
                </span>
                @if ($travelDate !== '')
                    <flux:heading>{{ __('No booking history on the selected date') }}</flux:heading>
                    <flux:text>{{ __('Try another date or clear the date to see all of your bookings.') }}</flux:text>
                @else
                    <flux:heading>{{ __('No requests found') }}</flux:heading>
                    <flux:text>{{ __('Try a different search, status or date range, or create a new request.') }}</flux:text>
                @endif
                <div class="flex gap-2">
                    @if ($this->hasActiveFilters)
                        <flux:button size="sm" wire:click="clearFilters">{{ __('Show all history') }}</flux:button>
                    @endif
                    <flux:button size="sm" variant="primary" icon="plus" :href="route('booker.create')" wire:navigate>{{ __('Fill in a vehicle request') }}</flux:button>
                </div>
            </div>
        @else
            <div class="overflow-hidden rounded-xl border border-zinc-200 dark:border-zinc-700">
                <flux:table class="[&_thead]:bg-slate-100/80 dark:[&_thead]:bg-zinc-900 [&_th]:px-4! [&_th]:py-3.5! [&_th]:text-xs! [&_th]:font-semibold! [&_th]:text-zinc-700! dark:[&_th]:text-zinc-300! [&_td]:px-4! [&_td]:py-4! [&_tbody_tr]:transition-colors [&_tbody_tr:hover]:bg-slate-50 dark:[&_tbody_tr:hover]:bg-white/5">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Request ID') }}</flux:table.column>
                        <flux:table.column>{{ __('Travel date & time') }}</flux:table.column>
                        <flux:table.column>{{ __('Department & requester') }}</flux:table.column>
                        <flux:table.column>{{ __('Vehicle requested / assigned') }}</flux:table.column>
                        <flux:table.column>{{ __('Main destination') }}</flux:table.column>
                        <flux:table.column>{{ __('Request status') }}</flux:table.column>
                        <flux:table.column align="center">{{ __('Actions') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->filteredBookingRequests as $bookingRequest)
                            @php
                                $submittedAt = \Illuminate\Support\Facades\Date::parse($bookingRequest['created_at']);
                                $isClosed = in_array($bookingRequest['status'], [BookingStatus::Rejected, BookingStatus::Cancelled], true);
                                $destinationCount = max(1, count($bookingRequest['stops']));
                                $tone = $statusTones[$bookingRequest['status']->color()];
                                $stage = BookingStage::of($bookingRequest);
                                $isOwn = $this->isOwnBookingRequest($bookingRequest);
                            @endphp
                            <flux:table.row :key="$bookingRequest['id']">
                                <flux:table.cell class="w-32 align-top">
                                    <div class="font-bold text-blue-800 dark:text-blue-400">{{ $bookingRequest['id'] }}</div>
                                    <div class="mt-0.5 text-xs text-zinc-600 dark:text-zinc-300">
                                        {{ __('Form submitted:') }} <span class="font-semibold text-zinc-800 dark:text-white">{{ __(':time hrs.', ['time' => $submittedAt->format('H:i')]) }}</span>
                                    </div>
                                    <div class="text-xs text-zinc-400">{{ __('Submitted on') }} <x-booker.thai-date :date="$bookingRequest['created_at']" /></div>
                                </flux:table.cell>

                                <flux:table.cell class="w-28 align-top">
                                    <x-booker.thai-date :date="$bookingRequest['travel_date']" class="block font-bold text-zinc-900 dark:text-white" />
                                    <div class="text-xs text-zinc-500">
                                        {{ $bookingRequest['departure_time'] }}{{ $bookingRequest['return_time'] ? ' - '.$bookingRequest['return_time'] : '' }} {{ __('hrs.') }}
                                    </div>
                                </flux:table.cell>

                                <flux:table.cell class="min-w-36 align-top">
                                    <div class="font-medium text-zinc-800 dark:text-white">{{ $bookingRequest['requester_name'] }}</div>
                                    <div class="text-xs text-zinc-400">{{ $bookingRequest['requester_department'] ?? '-' }}</div>
                                </flux:table.cell>

                                <flux:table.cell class="max-w-52 min-w-44 align-top">
                                    <div class="truncate text-zinc-800 dark:text-white" title="{{ $bookingRequest['vehicle'] ?? '' }}">
                                        {{ $bookingRequest['vehicle'] ?? ($isClosed ? '-' : __('Vehicle not assigned yet')) }}
                                    </div>
                                    @unless ($isClosed && ! $bookingRequest['driver'])
                                        <div @class([
                                            'mt-0.5 flex items-start gap-1 text-xs',
                                            'text-green-700 dark:text-green-400' => $bookingRequest['driver'],
                                            'text-blue-700 dark:text-blue-400' => ! $bookingRequest['driver'],
                                        ])>
                                            <span aria-hidden="true">👤</span>
                                            <span class="line-clamp-2">
                                                @if ($bookingRequest['driver'])
                                                    {{ isset($this->driverPhones[$bookingRequest['driver']])
                                                        ? __(':name (tel. :phone)', ['name' => $bookingRequest['driver'], 'phone' => $this->driverPhones[$bookingRequest['driver']]])
                                                        : $bookingRequest['driver'] }}
                                                @else
                                                    {{ __('Driver requested: :name', ['name' => $bookingRequest['preferred_driver'] ?? __('Company driver requested')]) }}
                                                @endif
                                            </span>
                                        </div>
                                    @endunless
                                </flux:table.cell>

                                <flux:table.cell class="max-w-56 min-w-44 align-top">
                                    <div class="flex items-start gap-1">
                                        <span aria-hidden="true">📍</span>
                                        <span class="truncate text-zinc-800 dark:text-white" title="{{ $bookingRequest['destination'] }}">{{ $bookingRequest['destination'] }}</span>
                                    </div>
                                    <div class="ps-5 text-xs text-zinc-400">{{ __('(:count destinations in total)', ['count' => $destinationCount]) }}</div>
                                </flux:table.cell>

                                <flux:table.cell class="align-top">
                                    <span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-semibold whitespace-nowrap {{ $tone['pill'] }}">
                                        <span class="size-2 rounded-full {{ $tone['dot'] }}" aria-hidden="true"></span>
                                        {{ $bookingRequest['status']->label() }}
                                    </span>
                                    @if ($bookingRequest['status'] === BookingStatus::Approved)
                                        <div class="mt-1 max-w-44 text-xs text-zinc-500 dark:text-zinc-400" data-test="stage-{{ $bookingRequest['id'] }}">{{ $stage->label() }}</div>
                                    @endif
                                </flux:table.cell>

                                <flux:table.cell align="center" class="align-top">
                                    <div class="flex items-center justify-center gap-1">
                                        <flux:button
                                            size="xs"
                                            icon="document-text"
                                            class="border-blue-200! text-blue-700! hover:bg-blue-50! dark:border-blue-500/40! dark:text-blue-300! dark:hover:bg-blue-500/10!"
                                            wire:click="showBookingRequest('{{ $bookingRequest['id'] }}')"
                                            :aria-label="__('View :id', ['id' => $bookingRequest['id']])"
                                        >
                                            {{ __('View request form') }}
                                        </flux:button>
                                        @if ($isOwn && $bookingRequest['status']->isCancellableByBooker())
                                            <flux:button
                                                size="xs"
                                                variant="subtle"
                                                icon="x-mark"
                                                class="text-zinc-400! hover:text-red-600!"
                                                wire:click="confirmCancellationFor('{{ $bookingRequest['id'] }}')"
                                                :aria-label="__('Cancel request :id', ['id' => $bookingRequest['id']])"
                                                data-test="row-cancel-{{ $bookingRequest['id'] }}"
                                            />
                                        @endif
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        @endif
    </flux:card>

    {{-- Request: FM form (A4) and edit --}}
    <flux:modal
        name="booking-request-detail"
        wire:close="closeBookingRequest"
        :closable="false"
        class="w-full max-w-5xl overflow-hidden p-0!"
    >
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
                {{-- Header --}}
                <header class="flex shrink-0 flex-wrap items-center justify-between gap-3 bg-slate-900 px-5 py-3 text-white">
                    <div class="flex min-w-0 items-center gap-3">
                        <flux:icon.document-text class="size-6 shrink-0 text-slate-300" />
                        <div class="min-w-0">
                            <h2 class="text-base font-semibold">{{ $isEditing ? __('Edit request') : __('Official request form') }}</h2>
                            <p class="truncate text-xs text-slate-300">
                                {{ __('Request ID: :id', ['id' => $selectedRequest['id']]) }}
                                ({{ $selectedRequest['status']->label() }})
                                • {{ __('Form submitted: :time', ['time' => __(':time hrs.', ['time' => \Illuminate\Support\Facades\Date::parse($selectedRequest['created_at'])->format('H:i')])]) }}
                            </p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        @unless ($isEditing)
                            <flux:button size="sm" variant="primary" icon="printer" x-on:click="printForm()" data-test="print-form">
                                {{ __('Print document (A4)') }}
                            </flux:button>
                        @endunless
                        <flux:modal.close>
                            <flux:button size="sm" variant="ghost" icon="x-mark" class="text-white! hover:bg-white/15!" :aria-label="__('Close')" />
                        </flux:modal.close>
                    </div>
                </header>

                {{-- Body --}}
                <div class="min-h-0 flex-1 overflow-y-auto bg-zinc-100 p-3 sm:p-6 dark:bg-zinc-900">
                    @if ($selectedRequest['status_note'])
                        <flux:callout
                            class="mx-auto mb-4 max-w-[210mm]"
                            :variant="$selectedRequest['status'] === BookingStatus::Rejected ? 'danger' : 'secondary'"
                            icon="information-circle"
                            :heading="$selectedRequest['status_note']"
                        />
                    @endif

                    @unless ($this->isOwnBookingRequest($selectedRequest))
                        <flux:callout class="mx-auto mb-4 max-w-[210mm]" variant="secondary" icon="eye" :heading="__('View only: this request was made by :name. Only the booker can edit or cancel it.', ['name' => $selectedRequest['requester_name']])" data-test="read-only-notice" />
                    @endunless

                    @if ($isEditing)
                        <form id="edit-booking-request-form" wire:submit="saveChanges" class="mx-auto max-w-[210mm] space-y-5 rounded-xl bg-white p-6 shadow-xs dark:bg-zinc-800">
                            <x-booking-request-fields model="editForm" />
                            <x-booker.related-departments-field
                                model="editForm"
                                :departments="$editForm->departmentOptions()"
                                :requester-department="$selectedRequest['requester_department']"
                            />
                        </form>
                    @else
                        <div x-ref="sheet" wire:key="fm-sheet-{{ $selectedRequest['id'] }}-{{ $selectedRequest['updated_at'] }}">
                            <x-booker.fm-document :booking-request="$selectedRequest" />
                        </div>

                        {{-- On-screen only: live trip progress and request history (not part of the printed form) --}}
                        <div class="mx-auto mt-4 max-w-[210mm] space-y-3 rounded-xl bg-white p-4 shadow-xs dark:bg-zinc-800" data-test="request-activity">
                            @php
                                $selectedStage = BookingStage::of($selectedRequest);
                            @endphp
                            <div class="flex flex-wrap items-center justify-between gap-2" data-test="request-stage">
                                <flux:heading size="sm">{{ __('Request stage') }}</flux:heading>
                                <flux:badge size="sm" :color="$selectedStage->color()">{{ $selectedStage->label() }}</flux:badge>
                            </div>

                            @if ($selectedRequest['requester_phone'] || $selectedRequest['preferred_driver'])
                                <dl class="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                                    @if ($selectedRequest['requester_phone'])
                                        <div class="flex gap-1.5">
                                            <dt class="text-zinc-500">{{ __('Contact phone number') }}:</dt>
                                            <dd class="font-medium text-zinc-800 dark:text-white">{{ $selectedRequest['requester_phone'] }}</dd>
                                        </div>
                                    @endif
                                    @if ($selectedRequest['preferred_driver'] && ! $selectedRequest['driver'])
                                        <div class="flex gap-1.5">
                                            <dt class="text-zinc-500">{{ __('Driver requested by the booker') }}:</dt>
                                            <dd class="font-medium text-zinc-800 dark:text-white">{{ $selectedRequest['preferred_driver'] }}</dd>
                                        </div>
                                    @endif
                                </dl>
                            @endif

                            @if ($selectedRequest['trip_log'] !== [])
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <flux:heading size="sm">{{ __('Trip progress') }}</flux:heading>
                                    @if ($selectedRequest['trip_progress'])
                                        <flux:badge size="sm" :color="$selectedRequest['trip_progress']->color()" :icon="$selectedRequest['trip_progress']->icon()">
                                            {{ $selectedRequest['trip_progress']->label() }}
                                        </flux:badge>
                                    @endif
                                </div>
                                <x-trip-timeline :log="$selectedRequest['trip_log']" />
                            @endif

                            @if ($selectedRequest['approver_name'])
                                <flux:text class="text-sm">
                                    {{ __('Decided by') }}: <span class="text-zinc-800 dark:text-white">{{ $selectedRequest['approver_name'] }}</span>
                                    @if ($selectedRequest['decided_at'])
                                        · {{ \Illuminate\Support\Facades\Date::parse($selectedRequest['decided_at'])->diffForHumans() }}
                                    @endif
                                </flux:text>
                            @endif

                            <flux:text class="text-xs">
                                {{ __('Requested :created · Last updated :updated', [
                                    'created' => \Illuminate\Support\Facades\Date::parse($selectedRequest['created_at'])->diffForHumans(),
                                    'updated' => \Illuminate\Support\Facades\Date::parse($selectedRequest['updated_at'])->diffForHumans(),
                                ]) }}
                            </flux:text>
                        </div>
                    @endif
                </div>

                {{-- Footer --}}
                <footer class="flex shrink-0 flex-wrap justify-end gap-2 border-t border-zinc-200 bg-white px-5 py-3 dark:border-zinc-700 dark:bg-zinc-800">
                    @if ($isEditing)
                        <flux:button variant="ghost" wire:click="stopEditing">{{ __('Discard changes') }}</flux:button>
                        <flux:button type="submit" form="edit-booking-request-form" variant="primary" icon="check">{{ __('Save changes') }}</flux:button>
                    @else
                        @php
                            $isOwnSelectedRequest = $this->isOwnBookingRequest($selectedRequest);
                        @endphp
                        @if ($isOwnSelectedRequest && $selectedRequest['status']->isCancellableByBooker())
                            <flux:button variant="danger" icon="x-mark" wire:click="confirmCancellation" class="me-auto">
                                {{ __('Cancel request') }}
                            </flux:button>
                        @endif
                        <flux:modal.close>
                            <flux:button>{{ __('Close') }}</flux:button>
                        </flux:modal.close>
                        @if ($isOwnSelectedRequest && $selectedRequest['status']->isEditable())
                            <flux:button variant="primary" icon="pencil-square" wire:click="startEditing">{{ __('Edit') }}</flux:button>
                        @endif
                    @endif
                </footer>
            </div>
        @endif
    </flux:modal>

    {{-- Confirm cancellation (stacks above the detail modal) --}}
    <flux:modal name="confirm-cancellation" class="w-full max-w-md">
        <form wire:submit="cancelBookingRequest" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Cancel request :id?', ['id' => $selectedId]) }}</flux:heading>
                <flux:text class="mt-1">{{ __('The approver and driver will be told the trip is no longer needed. This cannot be undone.') }}</flux:text>
            </div>

            <flux:textarea wire:model="cancellationReason" :label="__('Reason (optional)')" rows="2" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Keep request') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" data-test="confirm-cancel-button">{{ __('Cancel request') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
