<?php

use App\Contracts\BookingSettingsStore;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Settings & rules')] class extends Component {
    public string $organisationName = '';

    public string $defaultOrigin = '';

    public int|string|null $maxPassengers = 50;

    public string $serviceStartsAt = '';

    public ?string $serviceEndsAt = '';

    public bool $allowSameDayBooking = true;

    public int|string|null $dueSoonDays = 2;

    /**
     * Load the current settings into the form.
     */
    public function mount(): void
    {
        $this->fillFromSettings(app(BookingSettingsStore::class)->get());
    }

    /**
     * Validate and save the settings.
     */
    public function save(): void
    {
        $validated = $this->validate([
            'organisationName' => ['required', 'string', 'max:150'],
            'defaultOrigin' => ['required', 'string', 'max:255'],
            'maxPassengers' => ['required', 'integer', 'min:1', 'max:100'],
            'serviceStartsAt' => ['required', 'date_format:H:i'],
            'serviceEndsAt' => ['required', 'date_format:H:i', 'after:serviceStartsAt'],
            'allowSameDayBooking' => ['boolean'],
            'dueSoonDays' => ['required', 'integer', 'min:0', 'max:30'],
        ], attributes: [
            'organisationName' => __('organisation name'),
            'defaultOrigin' => __('default origin'),
            'maxPassengers' => __('maximum passengers'),
            'serviceStartsAt' => __('service start'),
            'serviceEndsAt' => __('service end'),
            'dueSoonDays' => __('due soon window'),
        ]);

        app(BookingSettingsStore::class)->update([
            'organisation_name' => trim($validated['organisationName']),
            'default_origin' => trim($validated['defaultOrigin']),
            'max_passengers' => (int) $validated['maxPassengers'],
            'service_starts_at' => $validated['serviceStartsAt'],
            'service_ends_at' => $validated['serviceEndsAt'],
            'allow_same_day_booking' => (bool) $validated['allowSameDayBooking'],
            'due_soon_days' => (int) $validated['dueSoonDays'],
        ]);

        Flux::toast(variant: 'success', text: __('Settings saved. New requests follow these rules.'));
    }

    /**
     * Ask for confirmation before restoring the defaults.
     */
    public function confirmReset(): void
    {
        Flux::modal('confirm-settings-reset')->show();
    }

    /**
     * Restore the default settings.
     */
    public function resetToDefaults(): void
    {
        $this->fillFromSettings(app(BookingSettingsStore::class)->reset());
        $this->resetErrorBag();

        Flux::modal('confirm-settings-reset')->close();
        Flux::toast(text: __('Default settings restored.'));
    }

    /**
     * @param  array{organisation_name: string, default_origin: string, max_passengers: int, service_starts_at: string, service_ends_at: string, allow_same_day_booking: bool, due_soon_days: int}  $settings
     */
    protected function fillFromSettings(array $settings): void
    {
        $this->organisationName = $settings['organisation_name'];
        $this->defaultOrigin = $settings['default_origin'];
        $this->maxPassengers = $settings['max_passengers'];
        $this->serviceStartsAt = $settings['service_starts_at'];
        $this->serviceEndsAt = $settings['service_ends_at'];
        $this->allowSameDayBooking = $settings['allow_same_day_booking'];
        $this->dueSoonDays = $settings['due_soon_days'];
    }
}; ?>

<x-pages::admin.layout :heading="__('Settings & rules')" :subheading="__('Rules here apply to new and edited requests straight away.')">
    <form wire:submit="save" class="grid items-start gap-6 xl:grid-cols-2">
        <flux:card class="space-y-5">
            <flux:heading>{{ __('Organisation') }}</flux:heading>
            <flux:input wire:model="organisationName" :label="__('Organisation name')" />
            <flux:input wire:model="defaultOrigin" :label="__('Default origin')" :description="__('Pre-filled as the starting point on new requests.')" icon="map-pin" />
        </flux:card>

        <flux:card class="space-y-5">
            <flux:heading>{{ __('Booking rules') }}</flux:heading>

            <div class="grid gap-5 sm:grid-cols-2">
                <x-clock-picker wire:model="serviceStartsAt" name="serviceStartsAt" :label="__('Service starts')" />
                <x-clock-picker wire:model="serviceEndsAt" name="serviceEndsAt" :label="__('Service ends')" />
                <flux:input type="number" min="1" max="100" wire:model="maxPassengers" :label="__('Maximum passengers per request')" />
                <flux:input type="number" min="0" max="30" wire:model="dueSoonDays" :label="__('“Due soon” window (days)')" :description="__('Pending trips this close are flagged for approvers.')" />
            </div>

            <flux:switch wire:model="allowSameDayBooking" :label="__('Allow same-day bookings')" :description="__('When off, the earliest travel date is tomorrow.')" />
        </flux:card>

        <div class="flex flex-wrap justify-end gap-2 xl:col-span-2">
            <flux:button variant="ghost" wire:click="confirmReset">{{ __('Restore defaults') }}</flux:button>
            <flux:button type="submit" variant="primary" data-test="save-settings-button">{{ __('Save settings') }}</flux:button>
        </div>
    </form>

    <flux:modal name="confirm-settings-reset" class="w-full max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Restore default settings?') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Your changes to the organisation details and booking rules will be replaced.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="resetToDefaults">{{ __('Restore defaults') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</x-pages::admin.layout>
