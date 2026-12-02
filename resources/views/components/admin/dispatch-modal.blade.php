@props([
    'bookingRequest' => null,
    'vehicles' => [],
    'drivers' => [],
])

{{-- Assign a vehicle, driver and 24-hour times to a request. Binds to a ScheduleDispatchList component. --}}
    <flux:modal name="dispatch-booking" class="w-full max-w-xl">
        @if ($selectedRequest = $bookingRequest)
            <form wire:submit="dispatchBookingRequest" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Dispatch request :id', ['id' => $selectedRequest['id']]) }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ $selectedRequest['requester_name'] }} · <x-travel-date :date="$selectedRequest['travel_date']" /> ·
                        {{ trans_choice(':count passenger|:count passengers', $selectedRequest['passengers']) }}
                    </flux:text>
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <x-clock-picker wire:model="departureTime" name="departureTime" :label="__('Departure time')" />
                    <x-clock-picker wire:model="returnTime" name="returnTime" :label="__('Return time (optional)')" clearable />
                </div>

                <flux:select wire:model="vehicle" :label="__('Vehicle')" :placeholder="__('Choose a vehicle')">
                    @foreach ($vehicles as $option)
                        <flux:select.option
                            wire:key="dispatch-vehicle-{{ $option['id'] }}"
                            :value="$option['label']"
                            :disabled="$option['seats'] < $selectedRequest['passengers']"
                        >
                            {{ $option['label'] }} ({{ __(':seats seats', ['seats' => $option['seats']]) }})
                        </flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="driver" :label="__('Driver')" :placeholder="__('Choose a driver')">
                    @foreach ($drivers as $option)
                        <flux:select.option wire:key="dispatch-driver-{{ $option['id'] }}" :value="$option['name']">{{ $option['name'] }} · {{ $option['phone'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:textarea wire:model="approvalNote" :label="__('Note to the booker (optional)')" rows="2" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit">{{ __('Save assignment') }}</flux:button>
                    <flux:button type="button" variant="primary" icon="paper-airplane" wire:click="dispatchBookingRequest(true)" data-test="confirm-dispatch-button">
                        {{ __('Save and send for review') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
