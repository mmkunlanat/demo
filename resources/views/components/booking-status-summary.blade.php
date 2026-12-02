@props([
    'statusCounts',
    'statusFilter' => '',
    'statuses' => [],
    'totalLabel' => null,
])

{{--
    Clickable count cards. Clicking a card sets the surrounding component's statusFilter.
    $statuses is a list of BookingStatus cases to show after the "all" card.
--}}
<div {{ $attributes->class('grid grid-cols-2 gap-4 lg:grid-cols-4') }} data-test="booking-summary">
    @foreach ([
        ['key' => '', 'label' => $totalLabel ?? __('All requests'), 'icon' => 'clipboard-document-list'],
        ...array_map(fn ($status) => ['key' => $status->value, 'label' => $status->label(), 'icon' => $status->icon()], $statuses),
    ] as $card)
        <button
            type="button"
            wire:key="summary-{{ $card['key'] ?: 'all' }}"
            wire:click="$set('statusFilter', '{{ $card['key'] }}')"
            @class([
                'rounded-xl border p-4 text-start transition hover:border-zinc-400 dark:hover:border-zinc-500',
                'border-zinc-800 dark:border-white' => $statusFilter === $card['key'],
                'border-zinc-200 dark:border-zinc-700' => $statusFilter !== $card['key'],
            ])
        >
            <div class="flex items-center justify-between">
                <flux:text>{{ $card['label'] }}</flux:text>
                <flux:icon :icon="$card['icon']" variant="mini" class="text-zinc-400" />
            </div>
            <div class="mt-2 text-3xl font-semibold tabular-nums text-zinc-800 dark:text-white">
                {{ $statusCounts[$card['key']] }}
            </div>
        </button>
    @endforeach
</div>
