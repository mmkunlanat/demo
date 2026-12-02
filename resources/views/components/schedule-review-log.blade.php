@props([
    'log' => [],
])

{{-- Chronological history of a schedule review: each submission, approval and change request. --}}
<ol {{ $attributes->class('space-y-3') }} data-test="schedule-review-log">
    @foreach ($log as $entry)
        @php
            $status = $entry['status'];
            $loggedAt = \Illuminate\Support\Facades\Date::parse($entry['at']);
            $round = count(array_filter(
                array_slice($log, 0, $loop->index + 1),
                fn (array $previous): bool => $previous['status'] === \App\Enums\ScheduleReviewStatus::PendingReview,
            ));
        @endphp
        <li wire:key="review-log-{{ $loop->index }}" class="flex gap-3">
            <span @class([
                'flex size-7 shrink-0 items-center justify-center rounded-full',
                'bg-red-100 text-red-700 dark:bg-red-500/20 dark:text-red-300' => $status === \App\Enums\ScheduleReviewStatus::ChangesRequested,
                'bg-green-100 text-green-700 dark:bg-green-500/20 dark:text-green-300' => $status === \App\Enums\ScheduleReviewStatus::Approved,
                'bg-zinc-100 text-zinc-600 dark:bg-zinc-700 dark:text-zinc-300' => ! in_array($status, [\App\Enums\ScheduleReviewStatus::ChangesRequested, \App\Enums\ScheduleReviewStatus::Approved], true),
            ])>
                <flux:icon :icon="$status->icon()" variant="micro" />
            </span>
            <div class="min-w-0 text-sm">
                <div class="font-medium text-zinc-800 dark:text-white">
                    {{ $status->logLabel() }}
                    @if ($status === \App\Enums\ScheduleReviewStatus::PendingReview)
                        <span class="font-normal text-zinc-500">· {{ __('Round :round', ['round' => $round]) }}</span>
                    @endif
                </div>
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
