@props([
    'returned' => [],
    'drafts' => [],
])

@php
    use App\Enums\ScheduleReviewStatus;
@endphp

{{--
    The admin team's notifications on the vehicle schedule: schedules the Head of Admin
    returned for changes, and dispatched trips that have not been sent for review yet.
    Binds to a ScheduleDispatchList component.
--}}
<div {{ $attributes->class('flex flex-col gap-4 empty:hidden') }}>
    @if ($returned !== [])
        <flux:callout variant="danger" icon="bell-alert" data-test="returned-schedules">
            <flux:callout.heading>
                {{ trans_choice('The Head of Admin returned :count schedule for changes|The Head of Admin returned :count schedules for changes', count($returned)) }}
            </flux:callout.heading>
            <div class="mt-2 space-y-3">
                @foreach ($returned as $item)
                    @php($changeRequest = collect($item['review_log'])->last(fn (array $entry): bool => $entry['status'] === ScheduleReviewStatus::ChangesRequested))
                    <div wire:key="returned-{{ $item['id'] }}" class="flex flex-wrap items-start justify-between gap-3 rounded-lg bg-white/60 p-3 dark:bg-zinc-900/40">
                        <div class="min-w-0 text-sm">
                            <div class="font-medium text-zinc-800 dark:text-white">
                                <span class="font-mono">{{ $item['id'] }}</span> · <x-travel-date :date="$item['travel_date']" /> {{ $item['departure_time'] }} · {{ $item['vehicle'] }} · {{ $item['driver'] }}
                            </div>
                            <div class="whitespace-pre-line text-zinc-700 dark:text-zinc-300">“{{ $changeRequest['note'] ?? '' }}”</div>
                            <div class="text-xs text-zinc-500">{{ $changeRequest['by'] ?? '' }}</div>
                        </div>
                        <div class="flex gap-2">
                            <flux:button size="sm" icon="truck" wire:click="startDispatch('{{ $item['id'] }}')">{{ __('Edit schedule') }}</flux:button>
                            <flux:button size="sm" variant="primary" icon="paper-airplane" wire:click="startScheduleSubmission('{{ $item['id'] }}')">{{ __('Send again') }}</flux:button>
                        </div>
                    </div>
                @endforeach
            </div>
        </flux:callout>
    @endif

    @if ($drafts !== [])
        <flux:callout variant="secondary" icon="paper-airplane" data-test="draft-schedules">
            <flux:callout.heading>
                {{ trans_choice(':count dispatched trip has not been sent to the Head of Admin|:count dispatched trips have not been sent to the Head of Admin', count($drafts)) }}
            </flux:callout.heading>
            <flux:callout.text>{{ __('Drivers only see a trip after the Head of Admin approves its schedule.') }} {{ implode(', ', array_column($drafts, 'id')) }}</flux:callout.text>
            <x-slot name="actions">
                <flux:button size="sm" variant="primary" icon="paper-airplane" wire:click="startScheduleSubmission">{{ __('Send vehicle schedule') }}</flux:button>
            </x-slot>
        </flux:callout>
    @endif
</div>
