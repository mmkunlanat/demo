@props([
    'bookingRequest',
    'showRequester' => false,
])

@php
    use App\Enums\BookingStatus;
    use Illuminate\Support\Facades\Date;

    $status = $bookingRequest['status'];
    $isClosedEarly = in_array($status, [BookingStatus::Rejected, BookingStatus::Cancelled], true);
    $steps = [
        ['label' => __('Submitted'), 'done' => true],
        ['label' => $isClosedEarly ? $status->label() : __('Approved'), 'done' => $status !== BookingStatus::Pending],
        ['label' => __('Trip completed'), 'done' => $status === BookingStatus::Completed],
    ];
    $times = $bookingRequest['departure_time'].($bookingRequest['return_time'] ? ' – '.$bookingRequest['return_time'] : '');
    $requester = $bookingRequest['requester_name'].($bookingRequest['requester_department'] ? ' · '.$bookingRequest['requester_department'] : '');
@endphp

{{-- Read-only details of a booking request: progress, decision note and trip fields. --}}
<div {{ $attributes->class('space-y-6') }}>
    <ol class="flex items-center gap-2 text-xs">
        @foreach ($steps as $index => $step)
            <li wire:key="step-{{ $index }}" class="flex flex-1 items-center gap-2">
                <span @class([
                    'flex size-6 shrink-0 items-center justify-center rounded-full font-medium',
                    'bg-red-500 text-white' => $step['done'] && $isClosedEarly && $index === 1,
                    'bg-zinc-800 text-white dark:bg-white dark:text-zinc-800' => $step['done'] && ! ($isClosedEarly && $index === 1),
                    'bg-zinc-200 text-zinc-500 dark:bg-zinc-700' => ! $step['done'],
                ])>{{ $index + 1 }}</span>
                <span class="{{ $step['done'] ? 'text-zinc-800 dark:text-white' : 'text-zinc-500' }}">{{ $step['label'] }}</span>
                @unless ($loop->last)
                    <span class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></span>
                @endunless
            </li>
        @endforeach
    </ol>

    @if ($bookingRequest['status_note'])
        <flux:callout
            :variant="$status === BookingStatus::Rejected ? 'danger' : 'secondary'"
            icon="information-circle"
            :heading="$bookingRequest['status_note']"
        />
    @endif

    <dl class="grid gap-x-6 gap-y-4 text-sm sm:grid-cols-2">
        @if ($showRequester)
            <div class="sm:col-span-2">
                <dt class="text-zinc-500">{{ __('Requested by') }}</dt>
                <dd class="text-zinc-800 dark:text-white" data-test="requester">{{ $requester }}</dd>
            </div>
        @endif
        <div>
            <dt class="text-zinc-500">{{ __('Travel date') }}</dt>
            <dd class="text-zinc-800 dark:text-white"><x-travel-date :date="$bookingRequest['travel_date']" /></dd>
        </div>
        @foreach ([
            __('Time (24h)') => $times,
            __('From') => $bookingRequest['origin'],
            __('To') => $bookingRequest['destination'],
            __('Passengers') => $bookingRequest['passengers'],
            __('Purpose') => $bookingRequest['purpose'],
            __('Vehicle') => $bookingRequest['vehicle'] ?? __('Assigned after approval'),
            __('Driver') => $bookingRequest['driver'] ?? __('Assigned after approval'),
        ] as $term => $description)
            <div wire:key="detail-{{ $loop->index }}">
                <dt class="text-zinc-500">{{ $term }}</dt>
                <dd class="text-zinc-800 dark:text-white">{{ $description }}</dd>
            </div>
        @endforeach
        <div class="sm:col-span-2">
            <dt class="text-zinc-500">{{ __('Notes') }}</dt>
            <dd class="whitespace-pre-line text-zinc-800 dark:text-white">{{ $bookingRequest['notes'] ?? '—' }}</dd>
        </div>
        @if ($bookingRequest['approver_name'])
            <div class="sm:col-span-2">
                <dt class="text-zinc-500">{{ __('Decided by') }}</dt>
                <dd class="text-zinc-800 dark:text-white">
                    {{ $bookingRequest['approver_name'] }}
                    @if ($bookingRequest['decided_at'])
                        <span class="text-zinc-500">· {{ Date::parse($bookingRequest['decided_at'])->diffForHumans() }}</span>
                    @endif
                </dd>
            </div>
        @endif
    </dl>

    @if ($bookingRequest['trip_log'] !== [])
        <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading size="sm">{{ __('Trip progress') }}</flux:heading>
                @if ($bookingRequest['trip_progress'])
                    <flux:badge size="sm" :color="$bookingRequest['trip_progress']->color()" :icon="$bookingRequest['trip_progress']->icon()">
                        {{ $bookingRequest['trip_progress']->label() }}
                    </flux:badge>
                @endif
            </div>
            <x-trip-timeline :log="$bookingRequest['trip_log']" />
        </div>
    @endif

    <flux:text class="text-xs">
        {{ __('Requested :created · Last updated :updated', [
            'created' => Date::parse($bookingRequest['created_at'])->diffForHumans(),
            'updated' => Date::parse($bookingRequest['updated_at'])->diffForHumans(),
        ]) }}
    </flux:text>
</div>
