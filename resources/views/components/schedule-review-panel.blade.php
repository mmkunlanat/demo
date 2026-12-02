@props([
    'bookingRequest',
    'problems' => [],
])

@php
    use App\Enums\ScheduleReviewStatus;

    $review = $bookingRequest['schedule_review'];
    $latestChangeRequest = collect($bookingRequest['review_log'])->last(fn (array $entry): bool => $entry['status'] === ScheduleReviewStatus::ChangesRequested);
@endphp

{{-- Schedule review state of a dispatched trip, shared by the admin and Head of Admin pages. --}}
@if ($review)
    <div {{ $attributes->class('space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700') }} data-test="schedule-review-panel">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:heading size="sm">{{ __('Vehicle schedule review') }}</flux:heading>
            <flux:badge size="sm" :color="$review->color()" :icon="$review->icon()">{{ $review->label() }}</flux:badge>
        </div>

        @foreach ($problems as $field => $problem)
            <flux:callout wire:key="schedule-problem-{{ $field }}" variant="warning" icon="exclamation-triangle" :heading="($field === 'vehicle' ? __('Vehicle') : __('Driver')).': '.$problem" />
        @endforeach

        @if ($review === ScheduleReviewStatus::ChangesRequested && $latestChangeRequest)
            <flux:callout variant="danger" icon="arrow-uturn-left" :heading="__('Head of Admin asked for changes')">
                <flux:callout.text class="whitespace-pre-line" data-test="change-request-comment">{{ $latestChangeRequest['note'] }}</flux:callout.text>
            </flux:callout>
        @endif

        @if ($bookingRequest['review_log'] !== [])
            <x-schedule-review-log :log="$bookingRequest['review_log']" />
        @else
            <flux:text class="text-sm">{{ __('The schedule has not been sent to the Head of Admin yet.') }}</flux:text>
        @endif
    </div>
@endif
