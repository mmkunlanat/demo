<?php

use App\Contracts\BookingRequestStore;
use App\Contracts\VehicleStore;
use App\Enums\BookingStatus;
use App\Enums\TripProgress;
use Illuminate\Support\Facades\Date;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * "Status from the drivers (real-time)" on top of the vehicle schedule: the vehicles that finished
 * every job of the day and can take more work. Refreshes itself while the page is open; clicking a
 * vehicle opens the booker request picker for it on the schedule.
 *
 * @phpstan-import-type Vehicle from VehicleStore
 *
 * @property-read list<array{vehicle: Vehicle, finished_at: ?string, stop_count: int, drivers: list<string>}> $finishedVehicles
 * @property-read list<array{vehicle: Vehicle, driver: ?string, stops_done: int, stops_total: int}> $runningVehicles
 */
new class extends Component {
    /**
     * The schedule day (Y-m-d).
     */
    public string $date = '';

    /**
     * Vehicles whose trips that day are all completed, in fleet order, with when the last one ended.
     *
     * @return list<array{vehicle: Vehicle, finished_at: ?string, stop_count: int, drivers: list<string>}>
     */
    #[Computed]
    public function finishedVehicles(): array
    {
        $dayTrips = array_values(array_filter(
            app(BookingRequestStore::class)->all(),
            fn (array $trip): bool => $trip['travel_date'] === $this->date
                && $trip['vehicle'] !== null
                && in_array($trip['status'], [BookingStatus::Approved, BookingStatus::Completed], true),
        ));

        $finished = [];

        foreach (app(VehicleStore::class)->all() as $vehicle) {
            $trips = array_values(array_filter($dayTrips, fn (array $trip): bool => $trip['vehicle'] === $vehicle['label']));

            if ($trips === [] || array_filter($trips, fn (array $trip): bool => $trip['status'] !== BookingStatus::Completed) !== []) {
                continue;
            }

            $finishedAt = collect($trips)
                ->flatMap(fn (array $trip): array => $trip['trip_log'])
                ->filter(fn (array $entry): bool => $entry['progress'] === TripProgress::Delivered)
                ->max('at');
            $stopCount = array_sum(array_map(fn (array $trip): int => max(1, count($trip['stops'])), $trips));

            $finished[] = [
                'vehicle' => $vehicle,
                'finished_at' => $finishedAt === null ? null : Date::parse($finishedAt)->format('H:i'),
                'stop_count' => $stopCount,
                'drivers' => array_values(array_unique(array_filter(array_column($trips, 'driver')))),
            ];
        }

        return $finished;
    }

    /**
     * Vehicles whose driver is out on a trip of the day right now, with the destinations done so far.
     *
     * @return list<array{vehicle: Vehicle, driver: ?string, stops_done: int, stops_total: int}>
     */
    #[Computed]
    public function runningVehicles(): array
    {
        $fleet = collect(app(VehicleStore::class)->all())->keyBy('label');
        $running = [];

        foreach (app(BookingRequestStore::class)->all() as $trip) {
            $isRunning = $trip['travel_date'] === $this->date
                && $trip['status'] === BookingStatus::Approved
                && in_array($trip['trip_progress'], [TripProgress::EnRoute, TripProgress::AtPickup], true)
                && $fleet->has($trip['vehicle']);

            if (! $isRunning) {
                continue;
            }

            $running[] = [
                'vehicle' => $fleet->get($trip['vehicle']),
                'driver' => $trip['driver'],
                'stops_done' => count(array_filter($trip['stop_completions'], fn (?string $doneAt): bool => $doneAt !== null)),
                'stops_total' => max(1, count($trip['stops'])),
            ];
        }

        return $running;
    }
}; ?>

<div wire:poll.15s.visible class="mb-4 rounded-2xl border border-emerald-300 bg-linear-to-br from-emerald-50 to-sky-50 px-5 py-4 print:hidden dark:border-emerald-500/30 dark:from-emerald-500/10 dark:to-sky-500/10" data-test="finished-vehicles">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <p class="flex items-center gap-2 font-bold text-emerald-950 dark:text-emerald-100">
            <span aria-hidden="true">🚦</span> {{ __('Status from the drivers (real-time)') }}
        </p>
        <div class="flex flex-wrap gap-2">
            <span class="inline-flex items-center gap-1 rounded-full border border-emerald-300 bg-emerald-100 px-3 py-1 text-xs font-bold text-emerald-800 dark:border-emerald-500/40 dark:bg-emerald-500/20 dark:text-emerald-200">
                <span aria-hidden="true">✅</span> {{ __('Finished :count vehicles', ['count' => count($this->finishedVehicles)]) }}
            </span>
            <span class="inline-flex items-center gap-1 rounded-full border border-blue-300 bg-blue-100 px-3 py-1 text-xs font-bold text-blue-800 dark:border-blue-500/40 dark:bg-blue-500/20 dark:text-blue-200">
                <span aria-hidden="true">🚗</span> {{ __('On the road :count vehicles', ['count' => count($this->runningVehicles)]) }}
            </span>
        </div>
    </div>

    @if ($this->runningVehicles !== [])
        <p class="mt-3 text-sm font-bold text-blue-900 dark:text-blue-200">{{ __('On the road now:') }}</p>
        <ul class="mt-2 flex flex-wrap gap-3">
            @foreach ($this->runningVehicles as $running)
                <li wire:key="running-{{ $running['vehicle']['id'] }}-{{ $loop->index }}" class="flex items-center gap-3 rounded-xl border border-blue-200 bg-white px-4 py-2.5 shadow-xs dark:border-blue-500/40 dark:bg-zinc-900" data-test="running-vehicle-{{ $running['vehicle']['id'] }}">
                    <span class="text-2xl" aria-hidden="true">🚗</span>
                    <span class="space-y-0.5">
                        <span class="block font-bold text-zinc-900 dark:text-white">{{ $running['vehicle']['plate'] }} ({{ $running['vehicle']['type']->label() }})</span>
                        <span class="flex flex-wrap items-center gap-2 text-xs text-zinc-600 dark:text-zinc-300">
                            <span><span aria-hidden="true">👤</span> {{ $running['driver'] ?? '-' }} · {{ __('Done :done/:total jobs', ['done' => $running['stops_done'], 'total' => $running['stops_total']]) }}</span>
                            <span class="rounded-md bg-blue-100 px-1.5 py-0.5 font-semibold text-blue-800 dark:bg-blue-500/20 dark:text-blue-300"><span aria-hidden="true">🚗</span> {{ __('Running now') }}</span>
                        </span>
                    </span>
                </li>
            @endforeach
        </ul>
    @endif

    <p class="mt-3 text-sm font-bold text-emerald-900 dark:text-emerald-200">{{ __('Finished jobs — vehicles ready for more work:') }}</p>

    @if ($this->finishedVehicles === [])
        <p class="mt-1 text-xs text-emerald-800/80 dark:text-emerald-300/80">{{ __('No vehicle has finished all of its jobs on this day yet.') }}</p>
    @else
        <ul class="mt-2 flex flex-wrap gap-3">
            @foreach ($this->finishedVehicles as $finished)
                <li wire:key="finished-{{ $finished['vehicle']['id'] }}">
                    <button
                        type="button"
                        @if ($finished['vehicle']['status']->isAssignable())
                            wire:click="$parent.pickRequestFor('{{ $finished['vehicle']['label'] }}')"
                            title="{{ __('Add a job to this vehicle') }}"
                        @else
                            disabled
                        @endif
                        class="flex items-center gap-3 rounded-xl border border-emerald-300 bg-white px-4 py-2.5 text-start shadow-xs transition enabled:hover:-translate-y-0.5 enabled:hover:shadow-md dark:border-emerald-500/40 dark:bg-zinc-900"
                        data-test="finished-vehicle-{{ $finished['vehicle']['id'] }}"
                    >
                        <span class="text-2xl" aria-hidden="true">🏁</span>
                        <span class="space-y-0.5">
                            <span class="block font-bold text-zinc-900 dark:text-white">{{ $finished['vehicle']['plate'] }} ({{ $finished['vehicle']['type']->label() }})</span>
                            <span class="flex flex-wrap items-center gap-2 text-xs text-zinc-600 dark:text-zinc-300">
                                <span><span aria-hidden="true">👤</span> {{ $finished['drivers'] !== [] ? implode(', ', $finished['drivers']) : '-' }} · {{ __('Done :done/:total jobs', ['done' => $finished['stop_count'], 'total' => $finished['stop_count']]) }}</span>
                                <span class="rounded-md bg-emerald-100 px-1.5 py-0.5 font-semibold text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-300"><span aria-hidden="true">✅</span> {{ __('Free now') }}</span>
                            </span>
                            @if ($finished['finished_at'])
                                <span class="block text-xs text-emerald-700 dark:text-emerald-400"><span aria-hidden="true">⏱️</span> {{ __('Finished :time hrs.', ['time' => $finished['finished_at']]) }}</span>
                            @endif
                        </span>
                    </button>
                </li>
            @endforeach
        </ul>
    @endif
</div>
