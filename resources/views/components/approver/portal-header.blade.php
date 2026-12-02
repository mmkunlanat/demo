{{--
    "Approver Portal" banner with its three tabs. All three are views of /approver (?tab=...).
    The schedule tab is only shown to people allowed to review vehicle schedules (Head of Admin).
--}}
@props([
    'currentTab' => 'pending',
])
@php
    use App\Contracts\BookingRequestStore;
    use App\Enums\BookingStatus;
    use App\Enums\ScheduleReviewStatus;

    $store = app(BookingRequestStore::class);
    $departmentRequests = app(\App\Services\ApproverScope::class)->requestsFor(auth()->user());
    $canReviewSchedules = auth()->user()?->can('review-vehicle-schedules') ?? false;

    $pendingCount = count(array_filter($departmentRequests, fn (array $request): bool => $request['status'] === BookingStatus::Pending));
    $decidedCount = count(array_filter($departmentRequests, fn (array $request): bool => $request['status'] !== BookingStatus::Pending && $request['approver_name'] !== null));
    $approvedScheduleDays = count(array_unique(array_column(array_filter(
        $store->forScheduleReview(),
        fn (array $request): bool => $request['schedule_review'] === ScheduleReviewStatus::Approved
            && in_array($request['status'], [BookingStatus::Approved, BookingStatus::Completed], true),
    ), 'travel_date')));
    $waitingScheduleDays = $canReviewSchedules
        ? count(array_unique(array_column($store->activeSchedules(ScheduleReviewStatus::PendingReview), 'travel_date')))
        : 0;

    $tabs = array_filter([
        $canReviewSchedules ? ['key' => 'schedules', 'emoji' => '📊', 'label' => __('Vehicle schedules awaiting confirmation'), 'count' => $waitingScheduleDays, 'alert' => 'bg-red-500 text-white', 'url' => route('approver', ['tab' => 'schedules'])] : null,
        ['key' => 'pending', 'emoji' => '⏳', 'label' => __('Requests awaiting approval'), 'count' => $pendingCount, 'alert' => 'bg-amber-400 text-amber-950', 'url' => route('approver')],
        ['key' => 'history', 'emoji' => '📜', 'label' => __('Completed history'), 'count' => $decidedCount + $approvedScheduleDays, 'alert' => null, 'url' => route('approver', ['tab' => 'history'])],
    ]);
@endphp

<div {{ $attributes->class('rounded-2xl bg-linear-to-br from-slate-900 via-slate-900 to-blue-950 p-5 text-white shadow-lg sm:p-6') }} data-test="approver-portal-header">
    <div class="flex items-start gap-4">
        <span class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-blue-500 text-2xl shadow-md shadow-blue-500/30" aria-hidden="true">👔</span>
        <div class="min-w-0">
            <h1 class="text-lg font-bold sm:text-xl">{{ __('Vehicle approval and schedule confirmation (Approver Portal)') }}</h1>
            <p class="mt-1 text-sm text-slate-300">{{ __('For department heads and managers: review vehicle requests and confirm the vehicle schedule before it is sent to the drivers.') }}</p>
        </div>
    </div>

    <nav class="mt-4 flex flex-wrap gap-2" aria-label="{{ __('Approver') }}">
        @foreach ($tabs as $tab)
            @php
                $isCurrent = $currentTab === $tab['key'];
            @endphp
            <a
                href="{{ $tab['url'] }}"
                wire:navigate
                wire:key="approver-tab-{{ $tab['key'] }}"
                @if ($isCurrent) aria-current="page" @endif
                @class([
                    'inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-400',
                    'bg-blue-600 text-white shadow-md shadow-blue-600/40' => $isCurrent,
                    'bg-white/10 text-slate-100 hover:bg-white/20' => ! $isCurrent,
                ])
                data-test="approver-tab-{{ $tab['key'] }}"
            >
                <span aria-hidden="true">{{ $tab['emoji'] }}</span>
                {{ $tab['label'] }}
                <span @class([
                    'inline-flex min-w-6 items-center justify-center rounded-full px-1.5 py-0.5 text-xs font-bold tabular-nums',
                    $tab['alert'] => $tab['alert'] !== null && $tab['count'] > 0,
                    'bg-white/25 text-white' => $tab['alert'] === null || $tab['count'] === 0,
                ])>{{ $tab['count'] }}</span>
            </a>
        @endforeach
    </nav>
</div>
