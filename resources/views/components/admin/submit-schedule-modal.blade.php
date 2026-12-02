@props([
    'schedules' => [],
])

{{-- Confirm sending one or more dispatched schedules to the Head of Admin. Binds to a ScheduleDispatchList component. --}}
    <flux:modal name="submit-schedule" class="w-full max-w-md">
        <form wire:submit="submitSchedules" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Send vehicle schedule to the Head of Admin?') }}</flux:heading>
                <flux:text class="mt-1">{{ __('The Head of Admin checks the vehicle, driver and times. Once approved, the trip goes to the driver.') }}</flux:text>
            </div>
            <ul class="space-y-1 text-sm">
                @foreach ($schedules as $item)
                    <li wire:key="submit-{{ $item['id'] }}" class="text-zinc-800 dark:text-white">
                        <span class="font-mono">{{ $item['id'] }}</span> · <x-travel-date :date="$item['travel_date']" /> {{ $item['departure_time'] }} · {{ $item['vehicle'] }} · {{ $item['driver'] }}
                    </li>
                @endforeach
            </ul>
            <flux:textarea wire:model="scheduleNote" :label="__('Note to the Head of Admin (optional)')" rows="2" :placeholder="__('e.g. Changed to the Commuter van as requested')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Back') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="paper-airplane" data-test="confirm-submit-schedule-button">{{ __('Send for review') }}</flux:button>
            </div>
        </form>
    </flux:modal>
