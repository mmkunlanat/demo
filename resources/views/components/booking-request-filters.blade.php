@props([
    'statusCounts',
    'dateFrom' => '',
    'dateTo' => '',
    'hasInvalidDateRange' => false,
    'hasActiveFilters' => false,
    'searchPlaceholder' => null,
])

{{--
    Search, travel date range, quick presets and status filter for a booking list.
    Binds to the filter properties of the surrounding BookingRequestList component.
--}}
<div {{ $attributes->class('flex flex-col gap-4') }}>
    <div class="grid gap-4 md:grid-cols-[1fr_auto_auto]">
        <flux:input
            wire:model.live.debounce.300ms="search"
            icon="magnifying-glass"
            :label="__('Search')"
            :placeholder="$searchPlaceholder ?? __('Search by reference, place or purpose')"
            clearable
        />
        <flux:input type="date" wire:model.live="dateFrom" :label="__('Travel date from')" :max="$dateTo ?: null" data-test="date-from" />
        <flux:input type="date" wire:model.live="dateTo" :label="__('Travel date to')" :min="$dateFrom ?: null" data-test="date-to" />
    </div>

    @if ($hasInvalidDateRange)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('The start date must be on or before the end date.')" />
    @endif

    <div class="flex flex-wrap items-center gap-2">
        <flux:text class="me-1 text-sm">{{ __('Quick range:') }}</flux:text>
        @foreach ([
            'upcoming' => __('Upcoming trips'),
            'last-30-days' => __('Last 30 days'),
            'this-month' => __('This month'),
            'past' => __('Past trips'),
        ] as $preset => $presetLabel)
            <flux:button size="xs" wire:key="preset-{{ $preset }}" wire:click="applyDatePreset('{{ $preset }}')">{{ $presetLabel }}</flux:button>
        @endforeach

        @if ($hasActiveFilters)
            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="clearFilters" class="ms-auto">{{ __('Clear filters') }}</flux:button>
        @endif
    </div>

    <div class="-mx-1 overflow-x-auto px-1">
        <flux:radio.group wire:model.live="statusFilter" variant="segmented" size="sm" class="w-max">
            <flux:radio value="" :label="__('All').' ('.$statusCounts[''].')'" />
            @foreach (\App\Enums\BookingStatus::cases() as $status)
                <flux:radio
                    wire:key="filter-{{ $status->value }}"
                    :value="$status->value"
                    :label="$status->label().' ('.$statusCounts[$status->value].')'"
                />
            @endforeach
        </flux:radio.group>
    </div>
</div>
