<?php

use App\Contracts\BookingRequestStore;
use App\Enums\BookingStatus;
use Illuminate\Support\Facades\Date;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @phpstan-import-type BookingRequest from BookingRequestStore
 */
new #[Title('Reports')] class extends Component {
    #[Url(as: 'from')]
    public string $dateFrom = '';

    #[Url(as: 'to')]
    public string $dateTo = '';

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    /**
     * Default to the current month.
     */
    public function mount(): void
    {
        $this->dateFrom = $this->dateFrom ?: Date::today()->startOfMonth()->toDateString();
        $this->dateTo = $this->dateTo ?: Date::today()->endOfMonth()->toDateString();
    }

    /**
     * Requests whose travel date falls in the reporting period (and match the status filter).
     *
     * @return list<BookingRequest>
     */
    #[Computed]
    public function requests(): array
    {
        $status = BookingStatus::tryFrom($this->statusFilter);

        return array_values(array_filter(
            app(BookingRequestStore::class)->all(),
            fn (array $request): bool => ($this->dateFrom === '' || $request['travel_date'] >= $this->dateFrom)
                && ($this->dateTo === '' || $request['travel_date'] <= $this->dateTo)
                && ($status === null || $request['status'] === $status),
        ));
    }

    /**
     * Headline figures for the period.
     *
     * @return array{requests: int, trips: int, passengers: int, approval_rate: ?int}
     */
    #[Computed]
    public function totals(): array
    {
        $trips = array_filter($this->requests, fn (array $request): bool => in_array($request['status'], [BookingStatus::Approved, BookingStatus::Completed], true));
        $decided = array_filter($this->requests, fn (array $request): bool => in_array($request['status'], [BookingStatus::Approved, BookingStatus::Completed, BookingStatus::Rejected], true));

        return [
            'requests' => count($this->requests),
            'trips' => count($trips),
            'passengers' => array_sum(array_column($trips, 'passengers')),
            'approval_rate' => $decided === [] ? null : (int) round(count($trips) / count($decided) * 100),
        ];
    }

    /**
     * @return list<array{label: string, count: int}>
     */
    #[Computed]
    public function byStatus(): array
    {
        return array_map(fn (BookingStatus $status): array => [
            'label' => $status->label(),
            'count' => count(array_filter($this->requests, fn (array $request): bool => $request['status'] === $status)),
        ], BookingStatus::cases());
    }

    /**
     * @return list<array{label: string, count: int}>
     */
    #[Computed]
    public function byDepartment(): array
    {
        return $this->countBy(fn (array $request): string => $request['requester_department'] ?? __('Not specified'));
    }

    /**
     * Trips (approved or completed) per vehicle, with passengers carried.
     *
     * @return list<array{label: string, count: int, passengers: int}>
     */
    #[Computed]
    public function byVehicle(): array
    {
        $rows = [];

        foreach ($this->requests as $request) {
            if ($request['vehicle'] === null || ! in_array($request['status'], [BookingStatus::Approved, BookingStatus::Completed], true)) {
                continue;
            }

            $rows[$request['vehicle']] ??= ['label' => $request['vehicle'], 'count' => 0, 'passengers' => 0];
            $rows[$request['vehicle']]['count']++;
            $rows[$request['vehicle']]['passengers'] += $request['passengers'];
        }

        usort($rows, fn (array $first, array $second): int => $second['count'] <=> $first['count']);

        return $rows;
    }

    /**
     * @return list<array{label: string, count: int}>
     */
    #[Computed]
    public function topDestinations(): array
    {
        return array_slice($this->countBy(fn (array $request): string => $request['destination']), 0, 5);
    }

    /**
     * Download the requests in the period as a CSV file (UTF-8 with BOM so Excel shows Thai correctly).
     */
    public function exportCsv(): StreamedResponse
    {
        $requests = $this->requests;
        $filename = 'booking-report-'.$this->dateFrom.'-to-'.$this->dateTo.'.csv';

        return response()->streamDownload(function () use ($requests): void {
            $output = fopen('php://output', 'w');

            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [__('Reference'), __('Requester'), __('Department'), __('Travel date'), __('Departure time'), __('Return time'), __('From'), __('To'), __('Passengers'), __('Purpose'), __('Status'), __('Vehicle'), __('Driver')]);

            foreach ($requests as $request) {
                fputcsv($output, [
                    $request['id'], $request['requester_name'], $request['requester_department'], $request['travel_date'],
                    $request['departure_time'], $request['return_time'], $request['origin'], $request['destination'],
                    $request['passengers'], $request['purpose'], $request['status']->label(), $request['vehicle'], $request['driver'],
                ]);
            }

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Fill the period from a quick preset.
     */
    public function applyPeriod(string $period): void
    {
        $today = Date::today();

        [$from, $to] = match ($period) {
            'last-month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'last-30-days' => [$today->subDays(29), $today],
            'this-year' => [$today->startOfYear(), $today->endOfYear()],
            default => [$today->startOfMonth(), $today->endOfMonth()],
        };

        $this->dateFrom = $from->toDateString();
        $this->dateTo = $to->toDateString();
    }

    /**
     * Count the period's requests by a key, largest first.
     *
     * @param  callable(BookingRequest): string  $key
     * @return list<array{label: string, count: int}>
     */
    protected function countBy(callable $key): array
    {
        $counts = [];

        foreach ($this->requests as $request) {
            $label = $key($request);
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }

        arsort($counts);

        return array_map(fn (string $label, int $count): array => ['label' => $label, 'count' => $count], array_keys($counts), array_values($counts));
    }
}; ?>

<x-pages::admin.layout :heading="__('Reports')" :subheading="__('Usage by travel date. Choose a period, then download the details as CSV.')">
    {{-- Period filter --}}
    <flux:card class="flex flex-wrap items-end gap-3">
        <flux:input type="date" wire:model.live="dateFrom" :label="__('Travel date from')" :max="$dateTo ?: null" />
        <flux:input type="date" wire:model.live="dateTo" :label="__('Travel date to')" :min="$dateFrom ?: null" />
        <flux:select wire:model.live="statusFilter" :label="__('Status')" class="w-48">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            @foreach (BookingStatus::cases() as $option)
                <flux:select.option wire:key="report-status-{{ $option->value }}" :value="$option->value">{{ $option->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        <div class="flex flex-wrap gap-2">
            @foreach (['this-month' => __('This month'), 'last-month' => __('Last month'), 'last-30-days' => __('Last 30 days'), 'this-year' => __('This year')] as $period => $periodLabel)
                <flux:button size="sm" wire:key="period-{{ $period }}" wire:click="applyPeriod('{{ $period }}')">{{ $periodLabel }}</flux:button>
            @endforeach
        </div>
        <flux:button variant="primary" icon="arrow-down-tray" wire:click="exportCsv" class="ms-auto" data-test="export-csv-button">{{ __('Download CSV') }}</flux:button>
    </flux:card>

    {{-- Headline figures --}}
    <div class="grid grid-cols-2 gap-4 xl:grid-cols-4" data-test="report-totals">
        @foreach ([
            ['label' => __('Requests'), 'value' => $this->totals['requests']],
            ['label' => __('Trips (approved or completed)'), 'value' => $this->totals['trips']],
            ['label' => __('Passengers carried'), 'value' => $this->totals['passengers']],
            ['label' => __('Approval rate'), 'value' => $this->totals['approval_rate'] === null ? '—' : $this->totals['approval_rate'].'%'],
        ] as $figure)
            <div wire:key="figure-{{ $loop->index }}" class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:text>{{ $figure['label'] }}</flux:text>
                <div class="mt-2 text-3xl font-semibold tabular-nums text-zinc-800 dark:text-white">{{ $figure['value'] }}</div>
            </div>
        @endforeach
    </div>

    {{-- Breakdowns: each row shows the value as text plus a thin single-hue bar --}}
    <div class="grid gap-6 xl:grid-cols-2">
        @foreach ([
            ['title' => __('By status'), 'rows' => $this->byStatus, 'unit' => __('requests')],
            ['title' => __('By department'), 'rows' => $this->byDepartment, 'unit' => __('requests')],
            ['title' => __('Trips by vehicle'), 'rows' => $this->byVehicle, 'unit' => __('trips')],
            ['title' => __('Top destinations'), 'rows' => $this->topDestinations, 'unit' => __('requests')],
        ] as $breakdown)
            @php($max = max([1, ...array_column($breakdown['rows'], 'count')]))
            <flux:card wire:key="breakdown-{{ $loop->index }}" class="space-y-3">
                <flux:heading>{{ $breakdown['title'] }}</flux:heading>
                @forelse ($breakdown['rows'] as $row)
                    <div wire:key="breakdown-{{ $loop->parent->index }}-{{ $loop->index }}" class="grid grid-cols-[minmax(0,10rem)_1fr_auto] items-center gap-3 text-sm" title="{{ $row['label'] }}: {{ $row['count'] }} {{ $breakdown['unit'] }}">
                        <span class="truncate text-zinc-800 dark:text-white">{{ $row['label'] }}</span>
                        <span class="h-2 rounded-full bg-zinc-100 dark:bg-zinc-700">
                            <span class="block h-2 rounded-full bg-zinc-700 dark:bg-zinc-200" style="width: {{ round($row['count'] / $max * 100) }}%"></span>
                        </span>
                        <span class="text-end tabular-nums text-zinc-800 dark:text-white">
                            {{ $row['count'] }}
                            @isset($row['passengers'])
                                <span class="text-xs text-zinc-500">· {{ trans_choice(':count passenger|:count passengers', $row['passengers']) }}</span>
                            @endisset
                        </span>
                    </div>
                @empty
                    <flux:text class="text-sm">{{ __('No data in this period.') }}</flux:text>
                @endforelse
            </flux:card>
        @endforeach
    </div>
</x-pages::admin.layout>
