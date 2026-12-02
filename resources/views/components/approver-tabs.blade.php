@php
    use App\Contracts\BookingRequestStore;
    use App\Enums\ScheduleReviewStatus;

    $canReviewSchedules = auth()->user()?->can('review-vehicle-schedules') ?? false;
    $waitingCount = $canReviewSchedules ? count(app(BookingRequestStore::class)->activeSchedules(ScheduleReviewStatus::PendingReview)) : 0;
@endphp

{{--
    Switches between the approver's request queue and the Head of Admin's schedule review.
    Only people with the Head of Admin role see the tabs at all.
--}}
@if ($canReviewSchedules)
    <flux:navbar {{ $attributes->class('-mb-2 border-b border-zinc-200 dark:border-zinc-700') }} data-test="approver-tabs">
        <flux:navbar.item icon="clipboard-document-check" :href="route('approver')" :current="request()->routeIs('approver')" wire:navigate>
            {{ __('Booking requests') }}
        </flux:navbar.item>
        <flux:navbar.item
            icon="calendar-days"
            :href="route('approver.schedules')"
            :current="request()->routeIs('approver.schedules')"
            :badge="$waitingCount ?: null"
            badge:color="amber"
            wire:navigate
        >
            {{ __('Vehicle schedule review') }}
        </flux:navbar.item>
    </flux:navbar>
@endif
