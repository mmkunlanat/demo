@props([
    'model' => 'form',
])

{{-- Trip detail fields shared by the "new request" form and the edit modal. --}}
<div {{ $attributes->class('grid gap-5 sm:grid-cols-2') }}>
    <div class="sm:col-span-2">
        <flux:input
            type="date"
            wire:model="{{ $model }}.travel_date"
            :label="__('Travel date')"
            :min="now()->toDateString()"
        />
    </div>

    <x-clock-picker
        wire:model="{{ $model }}.departure_time"
        name="{{ $model }}.departure_time"
        :label="__('Departure time')"
    />

    <x-clock-picker
        wire:model="{{ $model }}.return_time"
        name="{{ $model }}.return_time"
        :label="__('Return time (optional)')"
        clearable
    />

    <flux:input
        wire:model="{{ $model }}.origin"
        :label="__('From')"
        icon="map-pin"
        :placeholder="__('e.g. Head office')"
    />

    <flux:input
        wire:model="{{ $model }}.destination"
        :label="__('To')"
        icon="flag"
        :placeholder="__('e.g. Bangna branch')"
    />

    <flux:input
        type="number"
        min="1"
        max="50"
        wire:model="{{ $model }}.passengers"
        :label="__('Passengers')"
        icon="users"
    />

    <flux:input
        wire:model="{{ $model }}.purpose"
        :label="__('Purpose')"
        :placeholder="__('e.g. Client meeting')"
    />

    <div class="sm:col-span-2">
        <flux:textarea
            wire:model="{{ $model }}.notes"
            :label="__('Notes (optional)')"
            rows="3"
            :placeholder="__('Anything the driver or approver should know')"
        />
    </div>
</div>
