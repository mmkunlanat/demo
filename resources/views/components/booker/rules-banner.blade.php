{{--
    Company booking rule shown to bookers: book at least 1 day ahead and submit by 15.00,
    with the current time and whether it is still before the daily cut-off.

    The wording is the company's stated rule. The form itself validates against the admin
    "Settings & rules" (earliest travel date, service hours), not against this cut-off.
--}}
@php
    $submissionCutOff = '15:00';
    $currentTime = now()->format('H:i');
    $isBeforeCutOff = $currentTime < $submissionCutOff;
@endphp

<div {{ $attributes->class('flex flex-col gap-2 rounded-xl border border-blue-200 border-s-4 border-s-blue-600 bg-blue-50 px-4 py-3 text-sm text-zinc-700 shadow-xs lg:flex-row lg:items-center lg:justify-between dark:border-blue-900 dark:border-s-blue-500 dark:bg-blue-950/40 dark:text-zinc-200') }} role="note" data-test="booking-rules">
    <p class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
        <flux:badge size="sm" color="blue" variant="solid" class="rounded-full! font-semibold">{{ __('Company booking rules') }}</flux:badge>
        <span>
            {{ __('Bookers must fill in the request before the date of use') }}
            <strong class="text-zinc-900 dark:text-white">{{ __('at least 1 day') }}</strong>
            {{ __('and submit it by') }}
            <strong class="text-zinc-900 dark:text-white">{{ __(':time hrs.', ['time' => '15.00']) }}</strong>
        </span>
    </p>
    <p class="shrink-0 text-xs lg:text-sm">
        {{ __('Current time:') }}
        <strong class="text-zinc-900 dark:text-white">{{ __(':time hrs.', ['time' => $currentTime]) }}</strong>
        @if ($isBeforeCutOff)
            <span class="text-green-700 dark:text-green-400">{{ __('(within normal submission time)') }}</span>
        @else
            <span class="text-amber-700 dark:text-amber-400">{{ __('(past 15.00)') }}</span>
        @endif
    </p>
</div>
