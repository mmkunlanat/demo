@props([
    'log' => [],
])

{{-- Chronological log of a trip: driver progress steps, notes and reported problems. --}}
<ol {{ $attributes->class('space-y-3') }} data-test="trip-timeline">
    @foreach ($log as $entry)
        @php
            $icon = match ($entry['kind']) {
                'progress' => $entry['progress']?->icon() ?? 'check-circle',
                'issue' => 'exclamation-triangle',
                default => 'chat-bubble-left-ellipsis',
            };
            $title = match ($entry['kind']) {
                'progress' => $entry['progress']?->label(),
                'issue' => __('Problem: :issue', ['issue' => $entry['issue']?->label()]),
                default => __('Note'),
            };
            $loggedAt = \Illuminate\Support\Facades\Date::parse($entry['at']);
        @endphp
        <li wire:key="log-{{ $loop->index }}" class="flex gap-3">
            <span @class([
                'flex size-7 shrink-0 items-center justify-center rounded-full',
                'bg-red-100 text-red-700 dark:bg-red-500/20 dark:text-red-300' => $entry['kind'] === 'issue',
                'bg-zinc-100 text-zinc-600 dark:bg-zinc-700 dark:text-zinc-300' => $entry['kind'] !== 'issue',
            ])>
                <flux:icon :icon="$icon" variant="micro" />
            </span>
            <div class="min-w-0 text-sm">
                <div class="font-medium text-zinc-800 dark:text-white">{{ $title }}</div>
                @if ($entry['note'])
                    <div class="whitespace-pre-line text-zinc-600 dark:text-zinc-300">{{ $entry['note'] }}</div>
                @endif
                <div class="text-xs text-zinc-500">
                    <span class="font-mono tabular-nums">{{ $loggedAt->translatedFormat('j M') }} {{ $loggedAt->format('H:i') }}</span>
                    @if ($entry['by'])
                        · {{ $entry['by'] }}
                    @endif
                </div>
            </div>
        </li>
    @endforeach
</ol>
