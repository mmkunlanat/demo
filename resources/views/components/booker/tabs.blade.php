{{--
    Booker menu shared by the booking list and the new request page.
    The tab for the current page gets the blue background; the other one links to its page.
--}}
@php
    $requestCount = count(app(\App\Contracts\BookingRequestStore::class)->forRequester(auth()->user()));

    $tabs = [
        ['route' => 'booker', 'label' => __('My booking history'), 'icon' => null, 'count' => $requestCount],
        ['route' => 'booker.create', 'label' => __('New request'), 'icon' => 'plus', 'count' => null],
    ];
@endphp

<nav {{ $attributes->class('flex flex-wrap items-center gap-2 border-b border-zinc-200 pb-3 dark:border-zinc-700') }} aria-label="{{ __('Booker') }}" data-test="booker-tabs">
    @foreach ($tabs as $tab)
        @php
            $isCurrent = request()->routeIs($tab['route']);
        @endphp
        <a
            href="{{ route($tab['route']) }}"
            wire:navigate
            wire:key="booker-tab-{{ $tab['route'] }}"
            @if ($isCurrent) aria-current="page" @endif
            @class([
                'inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-500',
                'bg-blue-600 text-white shadow-sm shadow-blue-600/30 hover:bg-blue-700' => $isCurrent,
                'text-zinc-600 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-300 dark:hover:bg-white/10 dark:hover:text-white' => ! $isCurrent,
            ])
            data-test="booker-tab-{{ $tab['route'] }}"
        >
            @if ($tab['icon'])
                <flux:icon :icon="$tab['icon']" variant="micro" />
            @endif
            {{ $tab['label'] }}
            @if ($tab['count'] !== null)
                <span @class([
                    'inline-flex min-w-6 items-center justify-center rounded-md px-1.5 py-0.5 text-xs font-semibold tabular-nums',
                    'bg-white/20 text-white' => $isCurrent,
                    'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300' => ! $isCurrent,
                ])>{{ $tab['count'] }}</span>
            @endif
        </a>
    @endforeach
</nav>
