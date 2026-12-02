<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\BookingSettingsStore;
use App\Contracts\DriverStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Enums\DriverStatus;
use App\Enums\VehicleStatus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * @phpstan-import-type BookingRequest from BookingRequestStore
 * @phpstan-import-type Vehicle from VehicleStore
 * @phpstan-import-type Driver from DriverStore
 */
new #[Title('Administration')] class extends Component {
    #[Url(as: 'days', except: 7)]
    public int $scheduleDays = 7;

    #[Url(as: 'q', except: '')]
    public string $scheduleSearch = '';

    /**
     * @return list<BookingRequest>
     */
    #[Computed]
    public function bookingRequests(): array
    {
        return app(BookingRequestStore::class)->all();
    }

    /**
     * @return list<Vehicle>
     */
    #[Computed]
    public function vehicles(): array
    {
        return app(VehicleStore::class)->all();
    }

    /**
     * @return list<Driver>
     */
    #[Computed]
    public function drivers(): array
    {
        return app(DriverStore::class)->all();
    }

    /**
     * Headline numbers for the tiles.
     *
     * @return array{pending: int, due_soon: int, trips_today: int, vehicles_available: int, vehicles_total: int, vehicles_in_maintenance: int, drivers_available: int, drivers_total: int}
     */
    #[Computed]
    public function metrics(): array
    {
        $today = Date::today()->toDateString();
        $pending = array_filter($this->bookingRequests, fn (array $request): bool => $request['status'] === BookingStatus::Pending);

        return [
            'pending' => count($pending),
            'due_soon' => count($this->dueSoonRequests),
            'trips_today' => count(array_filter(
                $this->bookingRequests,
                fn (array $request): bool => $request['status'] === BookingStatus::Approved && $request['travel_date'] === $today,
            )),
            'vehicles_available' => count(array_filter($this->vehicles, fn (array $vehicle): bool => $vehicle['status'] === VehicleStatus::Available)),
            'vehicles_total' => count(array_filter($this->vehicles, fn (array $vehicle): bool => $vehicle['status'] !== VehicleStatus::Retired)),
            'vehicles_in_maintenance' => count(array_filter($this->vehicles, fn (array $vehicle): bool => $vehicle['status'] === VehicleStatus::Maintenance)),
            'drivers_available' => count(array_filter($this->drivers, fn (array $driver): bool => $driver['status'] === DriverStatus::Available)),
            'drivers_total' => count(array_filter($this->drivers, fn (array $driver): bool => $driver['status'] !== DriverStatus::Inactive)),
        ];
    }

    /**
     * Pending requests whose trip is within the "due soon" window, soonest first.
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function dueSoonRequests(): array
    {
        $threshold = Date::today()->addDays(app(BookingSettingsStore::class)->get()['due_soon_days'])->toDateString();

        $requests = array_values(array_filter(
            $this->bookingRequests,
            fn (array $request): bool => $request['status'] === BookingStatus::Pending && $request['travel_date'] <= $threshold,
        ));

        usort($requests, fn (array $first, array $second): int => [$first['travel_date'], $first['departure_time']] <=> [$second['travel_date'], $second['departure_time']]);

        return $requests;
    }

    /**
     * Approved trips from today within the chosen number of days, grouped by travel date.
     *
     * @return array<string, list<BookingRequest>>
     */
    #[Computed]
    public function schedule(): array
    {
        $days = in_array($this->scheduleDays, [7, 14, 30], true) ? $this->scheduleDays : 7;
        $from = Date::today()->toDateString();
        $to = Date::today()->addDays($days - 1)->toDateString();
        $search = Str::lower(trim($this->scheduleSearch));

        $trips = array_values(array_filter(
            $this->bookingRequests,
            function (array $request) use ($from, $to, $search): bool {
                if ($request['status'] !== BookingStatus::Approved || $request['travel_date'] < $from || $request['travel_date'] > $to) {
                    return false;
                }

                return $search === '' || str_contains(Str::lower(implode(' ', [
                    $request['id'], $request['destination'], $request['vehicle'] ?? '', $request['driver'] ?? '', $request['requester_name'],
                ])), $search);
            },
        ));

        usort($trips, fn (array $first, array $second): int => [$first['travel_date'], $first['departure_time']] <=> [$second['travel_date'], $second['departure_time']]);

        $grouped = [];

        foreach ($trips as $trip) {
            $grouped[$trip['travel_date']][] = $trip;
        }

        return $grouped;
    }
}; ?>

<x-pages::admin.layout :heading="__('Overview')" :subheading="__('Today\'s workload and fleet readiness at a glance.')">
    {{-- Headline tiles --}}
    <div class="grid grid-cols-2 gap-4 xl:grid-cols-4" data-test="admin-metrics">
        @foreach ([
            ['label' => __('Waiting for approval'), 'value' => $this->metrics['pending'], 'detail' => __(':count due soon', ['count' => $this->metrics['due_soon']]), 'icon' => 'clock', 'href' => route('admin.bookings', ['status' => 'pending'])],
            ['label' => __('Trips today'), 'value' => $this->metrics['trips_today'], 'detail' => __('Approved and scheduled'), 'icon' => 'calendar-days', 'href' => route('admin.bookings', ['status' => 'approved', 'from' => now()->toDateString(), 'to' => now()->toDateString()])],
            ['label' => __('Vehicles ready'), 'value' => $this->metrics['vehicles_available'].' / '.$this->metrics['vehicles_total'], 'detail' => __(':count in maintenance', ['count' => $this->metrics['vehicles_in_maintenance']]), 'icon' => 'truck', 'href' => route('admin.vehicles')],
            ['label' => __('Drivers ready'), 'value' => $this->metrics['drivers_available'].' / '.$this->metrics['drivers_total'], 'detail' => __('Not on leave'), 'icon' => 'identification', 'href' => route('admin.drivers')],
        ] as $tile)
            <a
                wire:key="tile-{{ $loop->index }}"
                href="{{ $tile['href'] }}"
                wire:navigate
                class="rounded-xl border border-zinc-200 p-4 transition hover:border-zinc-400 dark:border-zinc-700 dark:hover:border-zinc-500"
            >
                <div class="flex items-center justify-between">
                    <flux:text>{{ $tile['label'] }}</flux:text>
                    <flux:icon :icon="$tile['icon']" variant="mini" class="text-zinc-400" />
                </div>
                <div class="mt-2 text-3xl font-semibold tabular-nums text-zinc-800 dark:text-white">{{ $tile['value'] }}</div>
                <flux:text class="mt-1 text-xs">{{ $tile['detail'] }}</flux:text>
            </a>
        @endforeach
    </div>

    <div class="grid items-start gap-6 xl:grid-cols-5">
        {{-- Needs attention --}}
        <flux:card class="space-y-4 xl:col-span-2">
            <div class="flex items-center justify-between gap-2">
                <flux:heading>{{ __('Needs a decision soon') }}</flux:heading>
                <flux:button size="xs" variant="ghost" icon-trailing="arrow-right" :href="route('admin.bookings', ['status' => 'pending'])" wire:navigate>{{ __('All pending') }}</flux:button>
            </div>

            @forelse ($this->dueSoonRequests as $request)
                <div wire:key="due-{{ $request['id'] }}" class="flex items-start justify-between gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                    <div class="min-w-0">
                        <div class="text-sm font-medium text-zinc-800 dark:text-white">{{ $request['origin'] }} → {{ $request['destination'] }}</div>
                        <flux:text class="text-xs">
                            <span class="font-mono">{{ $request['id'] }}</span> · {{ $request['requester_name'] }} ·
                            <x-travel-date :date="$request['travel_date']" /> {{ $request['departure_time'] }}
                        </flux:text>
                    </div>
                    <flux:badge size="sm" color="red">{{ __('Due soon') }}</flux:badge>
                </div>
            @empty
                <flux:callout icon="check-circle" variant="success" :heading="__('No urgent requests. Everything due soon has been decided.')" />
            @endforelse

            <flux:separator variant="subtle" />

            <flux:heading>{{ __('Fleet status') }}</flux:heading>
            <ul class="space-y-2 text-sm">
                @foreach ($this->vehicles as $vehicle)
                    <li wire:key="fleet-{{ $vehicle['id'] }}" class="flex items-center justify-between gap-3">
                        <span class="truncate text-zinc-800 dark:text-white">{{ $vehicle['label'] }}</span>
                        <flux:badge size="sm" :color="$vehicle['status']->color()">{{ $vehicle['status']->label() }}</flux:badge>
                    </li>
                @endforeach
            </ul>
        </flux:card>

        {{-- Dispatch schedule --}}
        <flux:card class="space-y-4 xl:col-span-3">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <flux:heading>{{ __('Dispatch schedule') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('Approved trips from today onwards.') }}</flux:text>
                </div>
                <div class="flex flex-wrap items-end gap-2">
                    <flux:input wire:model.live.debounce.300ms="scheduleSearch" size="sm" icon="magnifying-glass" :placeholder="__('Search vehicle, driver or place')" class="w-56" clearable />
                    <flux:radio.group wire:model.live="scheduleDays" variant="segmented" size="sm">
                        <flux:radio :value="7" :label="__(':count days', ['count' => 7])" />
                        <flux:radio :value="14" :label="__(':count days', ['count' => 14])" />
                        <flux:radio :value="30" :label="__(':count days', ['count' => 30])" />
                    </flux:radio.group>
                </div>
            </div>

            @forelse ($this->schedule as $date => $trips)
                <div wire:key="day-{{ $date }}" class="space-y-2">
                    <div class="text-sm font-medium text-zinc-500"><x-travel-date :date="$date" /></div>
                    @foreach ($trips as $trip)
                        <div wire:key="trip-{{ $trip['id'] }}" class="grid gap-1 rounded-lg bg-zinc-50 p-3 text-sm sm:grid-cols-[5rem_1fr_auto] sm:items-center dark:bg-zinc-900">
                            <span class="font-mono tabular-nums text-zinc-800 dark:text-white">{{ $trip['departure_time'] }}{{ $trip['return_time'] ? '–'.$trip['return_time'] : '' }}</span>
                            <span class="min-w-0">
                                <span class="block truncate text-zinc-800 dark:text-white">{{ $trip['origin'] }} → {{ $trip['destination'] }}</span>
                                <span class="block truncate text-xs text-zinc-500">{{ $trip['vehicle'] }} · {{ $trip['driver'] }}</span>
                            </span>
                            <span class="font-mono text-xs text-zinc-500">{{ $trip['id'] }}</span>
                        </div>
                    @endforeach
                </div>
            @empty
                <div class="flex flex-col items-center gap-2 rounded-xl border border-dashed border-zinc-300 px-6 py-10 text-center dark:border-zinc-600">
                    <flux:icon.calendar-days class="size-8 text-zinc-400" />
                    <flux:text>{{ __('No approved trips in this period.') }}</flux:text>
                </div>
            @endforelse
        </flux:card>
    </div>
</x-pages::admin.layout>
