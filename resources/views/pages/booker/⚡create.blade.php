<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\BookingSettingsStore;
use App\Contracts\QuickKeywordStore;
use App\Livewire\Forms\BookingRequestForm;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @phpstan-import-type QuickKeyword from QuickKeywordStore
 *
 * @property-read list<QuickKeyword> $quickKeywords
 */
new #[Title('New vehicle request')] class extends Component {
    public BookingRequestForm $form;

    public string $newKeyword = '';

    public ?string $editingKeywordId = null;

    public string $editingKeywordText = '';

    public ?string $deletingKeywordId = null;

    /**
     * Mount the component with sensible defaults for a new trip.
     */
    public function mount(): void
    {
        $this->form->travel_date = Date::tomorrow()->toDateString();
        $this->form->departure_time = '09:00';
        $this->form->origin = app(BookingSettingsStore::class)->get()['default_origin'];
        $this->form->startNewRequest(auth()->user());
    }

    /**
     * The signed-in booker's saved quick keywords.
     *
     * @return list<QuickKeyword>
     */
    #[Computed]
    public function quickKeywords(): array
    {
        return app(QuickKeywordStore::class)->forUser(auth()->user());
    }

    /**
     * Add an empty mission row (the FM form has room for six).
     */
    public function addStop(): void
    {
        if (! $this->form->addStop()) {
            Flux::toast(variant: 'warning', text: __('The form has room for up to :count rows.', ['count' => BookingRequestForm::MAX_BOOKING_STOPS]));
        }
    }

    /**
     * Remove one mission row; the last remaining row cannot be removed.
     */
    public function removeStop(int $index): void
    {
        $this->form->removeStop($index);
    }

    /**
     * Save a new quick keyword from the manager popup.
     */
    public function addKeyword(): void
    {
        $this->newKeyword = trim($this->newKeyword);

        $this->validate(['newKeyword' => $this->keywordRules()], attributes: ['newKeyword' => __('keyword')]);

        app(QuickKeywordStore::class)->add(auth()->user(), $this->newKeyword);

        Flux::toast(variant: 'success', text: __('Keyword ":text" added.', ['text' => $this->newKeyword]));

        $this->reset('newKeyword');
        unset($this->quickKeywords);
    }

    /**
     * Switch one keyword into edit mode.
     */
    public function startEditingKeyword(string $id): void
    {
        $keyword = $this->findKeywordOrFail($id);

        $this->editingKeywordId = $id;
        $this->editingKeywordText = $keyword['text'];
        $this->resetErrorBag('editingKeywordText');
    }

    /**
     * Leave edit mode without saving.
     */
    public function cancelEditingKeyword(): void
    {
        $this->reset('editingKeywordId', 'editingKeywordText');
        $this->resetErrorBag('editingKeywordText');
    }

    /**
     * Save the edited keyword text.
     */
    public function saveKeyword(): void
    {
        abort_if($this->editingKeywordId === null, 404);

        $this->findKeywordOrFail($this->editingKeywordId);
        $this->editingKeywordText = trim($this->editingKeywordText);

        $this->validate(
            ['editingKeywordText' => $this->keywordRules(except: $this->editingKeywordId)],
            attributes: ['editingKeywordText' => __('keyword')],
        );

        app(QuickKeywordStore::class)->rename(auth()->user(), $this->editingKeywordId, $this->editingKeywordText);

        Flux::toast(variant: 'success', text: __('Keyword updated.'));

        $this->cancelEditingKeyword();
        unset($this->quickKeywords);
    }

    /**
     * Ask the booker to confirm removing a keyword.
     */
    public function confirmKeywordRemoval(string $id): void
    {
        $this->findKeywordOrFail($id);

        $this->deletingKeywordId = $id;

        Flux::modal('confirm-delete-keyword')->show();
    }

    /**
     * Remove the keyword the booker confirmed.
     */
    public function removeKeyword(): void
    {
        abort_if($this->deletingKeywordId === null, 404);

        $keyword = $this->findKeywordOrFail($this->deletingKeywordId);

        app(QuickKeywordStore::class)->remove(auth()->user(), $keyword['id']);

        if ($this->editingKeywordId === $keyword['id']) {
            $this->cancelEditingKeyword();
        }

        $this->deletingKeywordId = null;
        unset($this->quickKeywords);

        Flux::modal('confirm-delete-keyword')->close();
        Flux::toast(variant: 'success', text: __('Keyword ":text" removed.', ['text' => $keyword['text']]));
    }

    /**
     * Rules for a keyword: required, short, and not already saved (ignoring the one being edited).
     *
     * @return array<int, mixed>
     */
    protected function keywordRules(?string $except = null): array
    {
        $savedTexts = collect($this->quickKeywords)
            ->reject(fn (array $keyword): bool => $keyword['id'] === $except)
            ->map(fn (array $keyword): string => Str::lower($keyword['text']));

        return [
            'required',
            'string',
            'max:100',
            function (string $attribute, mixed $value, Closure $fail) use ($savedTexts): void {
                if ($savedTexts->contains(Str::lower((string) $value))) {
                    $fail(__('This keyword is already saved.'));
                }
            },
        ];
    }

    /**
     * @return QuickKeyword
     */
    protected function findKeywordOrFail(string $id): array
    {
        return collect($this->quickKeywords)->firstWhere('id', $id) ?? abort(404);
    }

    /**
     * Validate the new request, then show it as the official FM form for the booker to confirm.
     */
    public function reviewNewRequest(): void
    {
        $this->form->validatedTripDetails();

        Flux::modal('booking-form-preview')->show();
    }

    /**
     * Submit the confirmed request and return to the booking list.
     *
     * If something is missing (e.g. the form was opened from the preview button),
     * close the FM form so the errors on the page can be seen.
     */
    public function submitNewRequest(): void
    {
        try {
            $tripDetails = $this->form->validatedTripDetails();
        } catch (ValidationException $exception) {
            Flux::modal('booking-form-preview')->close();

            throw $exception;
        }

        $bookingRequest = app(BookingRequestStore::class)->create($tripDetails, auth()->user());

        Flux::toast(variant: 'success', text: __('Request :id submitted and waiting for approval.', ['id' => $bookingRequest['id']]));

        $this->redirectRoute('booker', navigate: true);
    }
}; ?>

@php
    $settings = app(\App\Contracts\BookingSettingsStore::class)->get();
    $today = \Illuminate\Support\Facades\Date::today();

    /*
     * Advance-booking check: mirrors the existing travel_date rule (after_or_equal today / tomorrow).
     */
    $earliestTravelDate = $settings['allow_same_day_booking'] ? $today : $today->addDay();
    $chosenTravelDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $form->travel_date) === 1 ? \Illuminate\Support\Facades\Date::parse($form->travel_date) : null;
    $daysAhead = $chosenTravelDate ? (int) $today->diffInDays($chosenTravelDate, false) : null;
    $meetsAdvanceRule = $chosenTravelDate !== null && $chosenTravelDate->greaterThanOrEqualTo($earliestTravelDate);

    $maxStops = \App\Livewire\Forms\BookingRequestForm::MAX_BOOKING_STOPS;
    $stopCount = count($form->stops);

    /*
     * Unsaved draft in the shape the FM form component expects, for the preview modal.
     */
    $draftStops = array_map(fn (array $stop): array => [
        'detail' => (string) $stop['detail'],
        'time' => $stop['time'] ?: null,
        'passengers' => (int) $stop['passengers'],
        'place' => (string) $stop['place'],
    ], $form->stops);

    $draftRequest = [
        'id' => __('Draft'),
        'requester_name' => filled($form->requester_name) ? $form->requester_name : auth()->user()->name,
        'requester_department' => $form->requester_department ?: null,
        'related_departments' => array_values(array_diff($form->related_departments, [$form->requester_department])),
        'requester_phone' => $form->requester_phone ?: null,
        'booking_date' => $form->booking_date ?: null,
        'preferred_driver' => $form->preferred_driver ?: null,
        'travel_date' => $chosenTravelDate?->toDateString() ?? $today->toDateString(),
        'departure_time' => $form->departure_time ?: '-',
        'return_time' => $form->return_time ?: null,
        'origin' => $form->origin,
        'destination' => $draftStops[0]['place'] ?? $form->destination,
        'passengers' => $draftStops === [] ? (int) $form->passengers : max(array_column($draftStops, 'passengers')),
        'purpose' => $draftStops[0]['detail'] ?? $form->purpose,
        'notes' => $form->notes,
        'stops' => $draftStops,
        'status' => \App\Enums\BookingStatus::Pending,
        'vehicle' => null,
        'driver' => null,
        'approver_name' => null,
        'created_at' => \Illuminate\Support\Facades\Date::now()->toIso8601String(),
    ];
@endphp

<section class="booker-theme flex w-full flex-col gap-6">
    <x-booker.rules-banner />

    <x-booker.tabs />

    <flux:card class="space-y-6 rounded-2xl p-5! shadow-xs sm:p-7!">
        @php
            $departmentOptions = $form->departmentOptions();
            $driverSuggestions = collect(app(\App\Contracts\DriverStore::class)->all())->pluck('name')->push(__('Driving myself'))->unique()->values();
            $advanceRuleText = $settings['allow_same_day_booking'] ? __('same-day booking allowed') : __('at least 1 day ahead');
        @endphp

        {{-- Form header --}}
        <div class="flex flex-wrap items-start justify-between gap-4 border-b border-zinc-200 pb-5 dark:border-zinc-700">
            <div>
                <flux:heading size="xl" level="1" class="flex items-center gap-2">
                    <span aria-hidden="true">🚐</span>
                    {{ __('Vehicle request approval form') }}
                </flux:heading>
                <flux:text class="mt-1">
                    {{ __('Fill in the details to request approval to use a company vehicle') }} ({{ $settings['allow_same_day_booking'] ? __('same-day booking allowed') : __('must be at least 1 day ahead') }})
                </flux:text>
            </div>
            <flux:button
                size="sm"
                wire:click="$refresh"
                x-on:click="$flux.modal('booking-form-preview').show()"
                class="border-blue-700! text-blue-800! hover:bg-blue-50! dark:border-blue-400! dark:text-blue-300! dark:hover:bg-blue-500/10!"
            >
                {{ __('Form') }}
            </flux:button>
        </div>

        {{-- Advance booking check --}}
        <div
            @class([
                'flex items-center gap-4 rounded-xl border px-5 py-4',
                'border-green-200 bg-green-50 dark:border-green-900 dark:bg-green-950/40' => $meetsAdvanceRule,
                'border-red-200 bg-red-50 dark:border-red-900 dark:bg-red-950/40' => $chosenTravelDate && ! $meetsAdvanceRule,
                'border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900/60' => ! $chosenTravelDate,
            ])
            data-test="advance-booking-check"
            aria-live="polite"
        >
            <span @class([
                'flex size-6 shrink-0 items-center justify-center rounded-md text-white',
                'bg-green-500' => $meetsAdvanceRule,
                'bg-red-500' => $chosenTravelDate && ! $meetsAdvanceRule,
                'bg-zinc-400' => ! $chosenTravelDate,
            ]) aria-hidden="true">
                @if ($meetsAdvanceRule)
                    <flux:icon.check variant="micro" />
                @elseif ($chosenTravelDate)
                    <flux:icon.x-mark variant="micro" />
                @else
                    <flux:icon.minus variant="micro" />
                @endif
            </span>
            <div class="min-w-0 text-sm">
                <p @class([
                    'flex flex-wrap items-center gap-2 font-semibold',
                    'text-green-700 dark:text-green-400' => $meetsAdvanceRule,
                    'text-red-700 dark:text-red-400' => $chosenTravelDate && ! $meetsAdvanceRule,
                    'text-zinc-700 dark:text-zinc-200' => ! $chosenTravelDate,
                ])>
                    {{ __('Advance booking check') }}:
                    <span class="rounded-md bg-white px-2 py-0.5 text-xs font-medium text-zinc-700 shadow-xs dark:bg-zinc-800 dark:text-zinc-200">
                        {{ $advanceRuleText }}
                    </span>
                </p>
                <p @class([
                    'mt-0.5 text-xs',
                    'text-green-700 dark:text-green-400' => $meetsAdvanceRule,
                    'text-red-700 dark:text-red-400' => $chosenTravelDate && ! $meetsAdvanceRule,
                    'text-zinc-500' => ! $chosenTravelDate,
                ])>
                    @if ($meetsAdvanceRule)
                        ✓ {{ __('Correct') }}: {{ $daysAhead === 0 ? __('Same-day booking') : __('Booked :count days ahead', ['count' => $daysAhead]) }}
                    @elseif ($chosenTravelDate)
                        ✗ {{ __('Not allowed: choose a travel date from :date onwards.', ['date' => $earliestTravelDate->translatedFormat('j M').' '.($earliestTravelDate->year + 543)]) }}
                    @else
                        {{ __('Choose a travel date to check it against the booking rules.') }}
                    @endif
                </p>
            </div>
        </div>

        <form wire:submit="reviewNewRequest" class="space-y-6" id="new-booking-request-form">
            {{-- Requester --}}
            <div class="grid gap-x-5 gap-y-5 md:grid-cols-2">
                @php
                    $chosenBookingDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $form->booking_date) === 1 ? \Illuminate\Support\Facades\Date::parse($form->booking_date) : null;
                @endphp
                <div class="grid content-start gap-2">
                    <label for="booking-date" class="text-sm font-medium text-zinc-800 dark:text-white">
                        <span aria-hidden="true">📅</span>&nbsp;{{ __('Booking date') }} <span class="text-red-500" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="booking-date"
                        type="date"
                        wire:model.live="form.booking_date"
                        max="{{ $today->toDateString() }}"
                        required
                        @error('form.booking_date') aria-invalid="true" @enderror
                        @class([
                            'h-10 w-full rounded-lg border bg-white px-3 text-base text-zinc-800 shadow-xs focus:ring-2 focus:outline-none sm:text-sm dark:bg-white/10 dark:text-white dark:scheme-dark',
                            'border-zinc-200 border-b-zinc-300/80 focus:border-blue-500 focus:ring-blue-500/30 dark:border-white/10' => ! $errors->has('form.booking_date'),
                            'border-red-500 focus:ring-red-500/30' => $errors->has('form.booking_date'),
                        ])
                        data-test="booking-date"
                    />
                    @if ($chosenBookingDate)
                        <flux:text class="text-xs font-semibold text-blue-700! dark:text-blue-400!">
                            {{ $chosenBookingDate->translatedFormat('j F') }} {{ __('B.E.') }} {{ $chosenBookingDate->year + 543 }}
                        </flux:text>
                    @endif
                    <flux:error name="form.booking_date" />
                </div>

                <flux:field>
                    <flux:label>{{ __('Requester full name') }} <span class="text-red-500" aria-hidden="true">*</span></flux:label>
                    <flux:input wire:model="form.requester_name" autocomplete="name" />
                    <flux:error name="form.requester_name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Department/Section') }} <span class="text-red-500" aria-hidden="true">*</span></flux:label>
                    <flux:select wire:model="form.requester_department" :placeholder="__('Choose a department')">
                        @foreach ($departmentOptions as $department)
                            <flux:select.option :value="$department" wire:key="department-{{ $loop->index }}">{{ $department }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="form.requester_department" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Contact phone number') }} <span class="text-red-500" aria-hidden="true">*</span></flux:label>
                    <flux:input type="tel" wire:model="form.requester_phone" autocomplete="tel" inputmode="tel" placeholder="08x-xxx-xxxx" />
                    <flux:error name="form.requester_phone" />
                </flux:field>

                <div class="md:col-span-2">
                    <flux:field>
                        <flux:label><span aria-hidden="true">👤</span>&nbsp;{{ __('Vehicle driver') }}</flux:label>
                        <flux:input
                            wire:model="form.preferred_driver"
                            list="preferred-driver-options"
                            :placeholder="__('Type a driver name or pick from the list (e.g. :names or \':self\')', ['names' => $driverSuggestions->take(3)->join(', '), 'self' => __('Driving myself')])"
                        />
                        <datalist id="preferred-driver-options">
                            @foreach ($driverSuggestions as $driverName)
                                <option value="{{ $driverName }}"></option>
                            @endforeach
                        </datalist>
                        <flux:error name="form.preferred_driver" />
                    </flux:field>
                    <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                        * {{ __('Optional. If left empty, the admin assigns a driver to suit the mission.') }}
                    </p>
                </div>

                <x-booker.related-departments-field
                    class="md:col-span-2"
                    model="form"
                    :departments="$departmentOptions"
                    :requester-department="$form->requester_department"
                />
            </div>

            {{-- Schedule --}}
            <div class="grid gap-5 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-5 md:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)_minmax(0,1fr)] dark:border-zinc-600 dark:bg-zinc-900/60" role="group" aria-label="{{ __('Vehicle usage schedule') }}">
                <flux:field>
                    <flux:label>
                        <span aria-hidden="true">📅</span>&nbsp;{{ __('Date of use') }}
                        <span class="text-red-500" aria-hidden="true">*</span>
                        <span class="ms-1 font-semibold text-red-600 dark:text-red-400">({{ $settings['allow_same_day_booking'] ? __('same-day booking allowed') : __('1 day ahead') }})</span>
                    </flux:label>
                    <flux:input type="date" wire:model.live="form.travel_date" :min="$earliestTravelDate->toDateString()" class:input="font-semibold" />
                    @if ($chosenTravelDate)
                        <flux:text class="text-xs font-semibold text-blue-700! dark:text-blue-400!">
                            {{ $chosenTravelDate->translatedFormat('j F') }} {{ __('B.E.') }} {{ $chosenTravelDate->year + 543 }}
                        </flux:text>
                    @endif
                    <flux:error name="form.travel_date" />
                </flux:field>

                <div class="grid content-start gap-2">
                    <flux:label><span aria-hidden="true">⏰</span>&nbsp;{{ __('From time') }} <span class="text-red-500" aria-hidden="true">*</span></flux:label>
                    <x-clock-picker
                        wire:model="form.departure_time"
                        name="form.departure_time"
                        appearance="boxed"
                    />
                </div>

                <div class="grid content-start gap-2">
                    <flux:label><span aria-hidden="true">⏰</span>&nbsp;{{ __('To time') }} <span class="text-red-500" aria-hidden="true">*</span></flux:label>
                    <x-clock-picker
                        wire:model="form.return_time"
                        name="form.return_time"
                        appearance="boxed"
                    />
                </div>
            </div>

            {{-- Mission & destination (1 to 6 rows) --}}
            <section
                class="overflow-hidden rounded-xl border border-blue-200 shadow-xs dark:border-blue-900"
                aria-labelledby="mission-heading"
                x-data="{
                    target: null,
                    keywordHint: false,
                    rememberField(index, field) {
                        this.target = { index, field };
                    },
                    firstEmptyField(stops) {
                        for (const [index, stop] of stops.entries()) {
                            for (const field of ['detail', 'place']) {
                                if (! String(stop[field] ?? '').trim()) {
                                    return { index, field };
                                }
                            }
                        }

                        return null;
                    },
                    insertKeyword(text) {
                        const stops = $wire.form.stops ?? [];
                        const target = this.target && stops[this.target.index] !== undefined
                            ? this.target
                            : this.firstEmptyField(stops);

                        if (! target) {
                            this.keywordHint = true;
                            setTimeout(() => this.keywordHint = false, 3500);

                            return;
                        }

                        const current = String(stops[target.index][target.field] ?? '').trimEnd();

                        $wire.$set(`form.stops.${target.index}.${target.field}`, current ? `${current} ${text}` : text, false);
                        this.target = target;
                        this.$nextTick(() => document.getElementById(`stop-${target.field}-${target.index}`)?.focus());
                    },
                }"
                x-on:stop-removed.window="target = null"
            >
                <div class="bg-linear-to-r from-blue-900 via-blue-700 to-blue-600 px-4 py-4 text-white sm:px-5">
                    <h2 id="mission-heading" class="flex items-center gap-2 font-semibold">
                        <flux:icon.map variant="mini" />
                        {{ __('Mission and destination table (rows 1 - 6)') }}
                        <span class="text-red-300" aria-hidden="true">*</span>
                    </h2>

                    <p class="mt-3 mb-2 text-xs font-medium text-blue-100">{{ __('Quick keywords:') }}</p>
                    <div class="flex flex-wrap items-center gap-2" data-test="quick-keywords">
                        @foreach ($this->quickKeywords as $keyword)
                            <button
                                type="button"
                                wire:key="quick-keyword-{{ $keyword['id'] }}"
                                x-on:click="insertKeyword(@js($keyword['text']))"
                                title="{{ $keyword['text'] }}"
                                class="max-w-full truncate rounded-full border border-white/25 bg-white/10 px-3 py-1 text-xs font-medium text-white transition hover:bg-white hover:text-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white sm:max-w-xs"
                            >
                                {{ $keyword['text'] }}
                            </button>
                        @endforeach
                        <flux:modal.trigger name="quick-keywords-manager">
                            <button
                                type="button"
                                class="flex h-7 items-center gap-1 rounded-full border border-dashed border-white/50 px-3 text-xs font-medium text-white transition hover:border-white hover:bg-white/15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                                aria-label="{{ __('Manage quick keywords') }}"
                                data-test="manage-keywords-button"
                            >
                                <flux:icon.plus variant="micro" />
                                @if ($this->quickKeywords === [])
                                    {{ __('Add keyword') }}
                                @endif
                            </button>
                        </flux:modal.trigger>
                    </div>
                    <p x-show="keywordHint" x-cloak x-transition class="mt-2 text-xs text-amber-200" role="status">
                        {{ __('Every field is filled in. Click the field you want to add the keyword to first.') }}
                    </p>
                </div>

                <div class="overflow-x-auto bg-white dark:bg-zinc-800">
                    <table class="w-full min-w-200 table-fixed text-sm">
                        <colgroup>
                            <col class="w-18">
                            <col>
                            <col class="w-36">
                            <col class="w-44">
                            <col class="w-60">
                            <col class="w-16">
                        </colgroup>
                        <thead class="bg-slate-50 text-xs font-semibold text-zinc-600 dark:bg-zinc-900 dark:text-zinc-300">
                            <tr>
                                <th scope="col" class="px-3 py-3 text-center">{{ __('No.') }}</th>
                                <th scope="col" class="px-3 py-3 text-start">{{ __('Details (mission / items / purpose)') }} <span class="text-red-500" aria-hidden="true">*</span></th>
                                <th scope="col" class="px-3 py-3 text-center">{{ __('Time') }}</th>
                                <th scope="col" class="px-3 py-3 text-center">{{ __('Number of people') }}</th>
                                <th scope="col" class="px-3 py-3 text-start">{{ __('Place (destination / stop)') }} <span class="text-red-500" aria-hidden="true">*</span></th>
                                <th scope="col" class="px-3 py-3 text-center">{{ __('Delete') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($form->stops as $index => $stop)
                                <tr wire:key="stop-{{ $stop['id'] }}" class="border-t border-zinc-200 align-top dark:border-zinc-700" data-test="stop-row">
                                    <th scope="row" class="px-3 py-4 text-center font-semibold text-blue-700 dark:text-blue-400">{{ $loop->iteration }}.)</th>

                                    <td class="px-3 py-3">
                                        <flux:field>
                                            <flux:input
                                                id="stop-detail-{{ $index }}"
                                                wire:model="form.stops.{{ $index }}.detail"
                                                x-on:focus="rememberField({{ $index }}, 'detail')"
                                                :placeholder="__('e.g. Meet the client to deliver the contract')"
                                                :aria-label="__('Details for row :number', ['number' => $loop->iteration])"
                                            />
                                            <flux:error name="form.stops.{{ $index }}.detail" />
                                            @if ($index === 0 && ! $errors->has('form.stops.0.detail'))
                                                <flux:error name="form.purpose" />
                                            @endif
                                        </flux:field>
                                    </td>

                                    <td class="px-3 py-3">
                                        <x-clock-picker
                                            wire:model="form.stops.{{ $index }}.time"
                                            name="form.stops.{{ $index }}.time"
                                            appearance="boxed"
                                            floating
                                            clearable
                                        />
                                    </td>

                                    <td class="px-3 py-3">
                                        <flux:field>
                                            <flux:input.group>
                                                <flux:button
                                                    size="sm"
                                                    icon="minus"
                                                    x-on:click="$wire.$set('form.stops.{{ $index }}.passengers', Math.max(1, (parseInt($wire.form.stops[{{ $index }}].passengers) || 1) - 1), false)"
                                                    :aria-label="__('One passenger fewer')"
                                                />
                                                <flux:input
                                                    size="sm"
                                                    inputmode="numeric"
                                                    pattern="[0-9]*"
                                                    maxlength="3"
                                                    wire:model="form.stops.{{ $index }}.passengers"
                                                    class:input="text-center tabular-nums"
                                                    :aria-label="__('Number of people for row :number', ['number' => $loop->iteration])"
                                                />
                                                <flux:button
                                                    size="sm"
                                                    icon="plus"
                                                    x-on:click="$wire.$set('form.stops.{{ $index }}.passengers', Math.min({{ $settings['max_passengers'] }}, (parseInt($wire.form.stops[{{ $index }}].passengers) || 0) + 1), false)"
                                                    :aria-label="__('One passenger more')"
                                                />
                                            </flux:input.group>
                                            <flux:error name="form.stops.{{ $index }}.passengers" />
                                            @if ($index === 0 && ! $errors->has('form.stops.0.passengers'))
                                                <flux:error name="form.passengers" />
                                            @endif
                                        </flux:field>
                                    </td>

                                    <td class="px-3 py-3">
                                        <flux:field>
                                            <flux:input
                                                id="stop-place-{{ $index }}"
                                                wire:model="form.stops.{{ $index }}.place"
                                                x-on:focus="rememberField({{ $index }}, 'place')"
                                                :placeholder="__('e.g. Laem Chabang Industrial Estate')"
                                                :aria-label="__('Place for row :number', ['number' => $loop->iteration])"
                                            />
                                            <flux:error name="form.stops.{{ $index }}.place" />
                                            @if ($index === 0 && ! $errors->has('form.stops.0.place'))
                                                <flux:error name="form.destination" />
                                            @endif
                                        </flux:field>
                                    </td>

                                    <td class="px-3 py-3 text-center">
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            icon="trash"
                                            class="text-zinc-400! hover:text-red-600! disabled:hover:text-zinc-400!"
                                            wire:click="removeStop({{ $index }})"
                                            x-on:click="$dispatch('stop-removed')"
                                            :disabled="$stopCount <= 1"
                                            :aria-label="__('Delete row :number', ['number' => $loop->iteration])"
                                        />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 bg-slate-50 px-4 py-3 sm:px-5 dark:border-zinc-700 dark:bg-zinc-900/60">
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:button size="sm" icon="plus" wire:click="addStop" :disabled="$stopCount >= $maxStops" data-test="add-stop-button">
                            {{ __('Add a new row') }}
                        </flux:button>
                        @if ($stopCount >= $maxStops)
                            <span class="text-xs font-medium text-amber-700 dark:text-amber-400" role="status">
                                {{ __('All :count rows are in use.', ['count' => $maxStops]) }}
                            </span>
                        @endif
                    </div>
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">
                        * {{ __('At least 1 row is required, up to :count rows as on the paper form.', ['count' => $maxStops]) }}
                    </span>
                </div>
                @error('form.stops')
                    <p class="border-t border-red-200 bg-red-50 px-4 py-2 text-sm text-red-700 sm:px-5 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">{{ $message }}</p>
                @enderror
            </section>

            {{-- Remarks --}}
            <flux:field>
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <flux:label>{{ __('Notes (optional)') }}</flux:label>
                    <flux:text class="text-xs">{{ __('Passenger names, emergency contact or luggage the driver should know about.') }}</flux:text>
                </div>
                <flux:textarea wire:model="form.notes" rows="3" :placeholder="__('Anything the driver or approver should know')" />
                <flux:error name="form.notes" />
            </flux:field>

            {{-- Actions --}}
            <div class="flex flex-col-reverse gap-3 border-t border-zinc-200 pt-5 sm:flex-row sm:items-center sm:justify-between dark:border-zinc-700">
                <div class="flex flex-wrap gap-2">
                    <flux:button icon="eye" wire:click="$refresh" x-on:click="$flux.modal('booking-form-preview').show()" data-test="preview-form-button">
                        {{ __('Preview the official form') }}
                    </flux:button>
                    <flux:modal.trigger name="confirm-clear-form">
                        <flux:button icon="arrow-path" variant="ghost">{{ __('Clear form') }}</flux:button>
                    </flux:modal.trigger>
                </div>
                <div class="flex flex-wrap justify-end gap-2">
                    <flux:button variant="ghost" :href="route('booker')" wire:navigate>{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" icon-trailing="paper-airplane" data-test="review-request-button">
                        {{ __('Submit vehicle request') }}
                    </flux:button>
                </div>
            </div>
        </form>
    </flux:card>

    {{-- The request as the official FM form: preview, or confirm before sending --}}
    <flux:modal name="booking-form-preview" :closable="false" class="w-full max-w-5xl overflow-hidden p-0!">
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
                            {{ __('Request ID: :id', ['id' => __('Draft')]) }}
                            ({{ \App\Enums\BookingStatus::Pending->label() }})
                            • {{ __('Form submitted: :time', ['time' => __(':time hrs.', ['time' => now()->format('H:i')])]) }}
                        </p>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <flux:button size="sm" variant="primary" icon="printer" x-on:click="printForm()">
                        {{ __('Print document (A4)') }}
                    </flux:button>
                    <flux:modal.close>
                        <flux:button size="sm" variant="ghost" icon="x-mark" class="border border-white/30 text-white! hover:bg-white/15!" :aria-label="__('Close')" />
                    </flux:modal.close>
                </div>
            </header>
            <div class="min-h-0 flex-1 overflow-y-auto bg-zinc-100 p-3 sm:p-6 dark:bg-zinc-900">
                <div x-ref="sheet">
                    <x-booker.fm-document :booking-request="$draftRequest" />
                </div>
            </div>
            <footer class="flex shrink-0 justify-end gap-3 border-t border-zinc-200 bg-white px-5 py-4 dark:border-zinc-700 dark:bg-zinc-800">
                <flux:modal.close>
                    <flux:button class="min-w-24">{{ __('Edit') }}</flux:button>
                </flux:modal.close>
                <flux:button
                    variant="primary"
                    class="min-w-24"
                    wire:click="submitNewRequest"
                    wire:loading.attr="disabled"
                    wire:target="submitNewRequest"
                    data-test="submit-request-button"
                >
                    {{ __('Confirm') }}
                </flux:button>
            </footer>
        </div>
    </flux:modal>

    {{-- Quick keywords manager --}}
    <flux:modal name="quick-keywords-manager" wire:close="cancelEditingKeyword" :closable="false" class="w-full max-w-xl overflow-hidden p-0!">
        <div class="flex max-h-[calc(100dvh-2rem)] flex-col">
            <header class="flex shrink-0 items-start justify-between gap-3 bg-linear-to-r from-blue-900 via-blue-700 to-blue-600 px-5 py-4 text-white">
                <div>
                    <h2 class="font-semibold">{{ __('Manage quick keywords') }}</h2>
                    <p class="text-xs text-blue-100">{{ __('Add, edit or delete keywords to insert into the form.') }}</p>
                </div>
                <flux:modal.close>
                    <flux:button size="sm" variant="ghost" icon="x-mark" class="border border-white/30 text-white! hover:bg-white/15!" :aria-label="__('Close')" />
                </flux:modal.close>
            </header>

            <div class="min-h-0 flex-1 space-y-5 overflow-y-auto p-5">
                <form wire:submit="addKeyword" class="space-y-2 rounded-xl border border-zinc-200 bg-slate-50 p-4 dark:border-zinc-700 dark:bg-zinc-900/60" data-test="add-keyword-form">
                    <label for="new-keyword" class="text-sm font-semibold text-zinc-800 dark:text-white">{{ __('Add a new keyword') }}</label>
                    <div class="flex gap-2">
                        <div class="min-w-0 flex-1">
                            <flux:input id="new-keyword" wire:model="newKeyword" :placeholder="__('Type a keyword, e.g. Go to inspect and accept the work...')" maxlength="100" />
                        </div>
                        <flux:button type="submit" variant="primary" icon="plus">{{ __('Add') }}</flux:button>
                    </div>
                    <flux:error name="newKeyword" />
                </form>

                <div class="space-y-2">
                    <h3 class="text-sm font-semibold text-zinc-800 dark:text-white">{{ __('Saved keywords') }}</h3>

                    @forelse ($this->quickKeywords as $keyword)
                        <div wire:key="manage-keyword-{{ $keyword['id'] }}" class="rounded-xl border border-zinc-200 bg-white px-3 py-2.5 dark:border-zinc-700 dark:bg-zinc-800">
                            @if ($editingKeywordId === $keyword['id'])
                                <form wire:submit="saveKeyword" class="space-y-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <div class="min-w-0 flex-1">
                                            <flux:input wire:model="editingKeywordText" size="sm" maxlength="100" :aria-label="__('Edit keyword')" autofocus />
                                        </div>
                                        <flux:button type="submit" size="sm" variant="primary" icon="check">{{ __('Save') }}</flux:button>
                                        <flux:button size="sm" variant="ghost" wire:click="cancelEditingKeyword">{{ __('Cancel') }}</flux:button>
                                    </div>
                                    <flux:error name="editingKeywordText" />
                                </form>
                            @else
                                <div class="flex items-center gap-2">
                                    <span class="min-w-0 flex-1 wrap-break-word font-medium text-zinc-800 dark:text-white">{{ $keyword['text'] }}</span>
                                    <flux:button size="sm" wire:click="startEditingKeyword('{{ $keyword['id'] }}')">{{ __('Edit') }}</flux:button>
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        icon="trash"
                                        class="text-zinc-400! hover:text-red-600!"
                                        wire:click="confirmKeywordRemoval('{{ $keyword['id'] }}')"
                                        :aria-label="__('Delete :text', ['text' => $keyword['text']])"
                                    />
                                </div>
                            @endif
                        </div>
                    @empty
                        <div class="flex flex-col items-center gap-2 rounded-xl border border-dashed border-zinc-300 px-6 py-8 text-center dark:border-zinc-600" data-test="keywords-empty">
                            <flux:icon.tag class="size-8 text-zinc-400" />
                            <flux:heading>{{ __('No saved keywords yet') }}</flux:heading>
                            <flux:text>{{ __('Add a keyword above to get started.') }}</flux:text>
                        </div>
                    @endforelse
                </div>

                <flux:text class="text-xs">{{ __('Keywords are kept for your current sign-in session.') }}</flux:text>
            </div>
        </div>
    </flux:modal>

    {{-- Confirm deleting a keyword (stacks above the manager) --}}
    <flux:modal name="confirm-delete-keyword" class="w-full max-w-sm">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete this keyword?') }}</flux:heading>
                <flux:text class="mt-1">
                    "{{ collect($this->quickKeywords)->firstWhere('id', $deletingKeywordId)['text'] ?? '' }}"
                </flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" icon="trash" wire:click="removeKeyword" data-test="confirm-delete-keyword">{{ __('Delete') }}</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Confirm clearing the form --}}
    <flux:modal name="confirm-clear-form" class="w-full max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Clear the form?') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Everything you have filled in will be removed and the form starts again.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Keep editing') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" icon="arrow-path" :href="route('booker.create')" wire:navigate>{{ __('Clear form') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</section>
