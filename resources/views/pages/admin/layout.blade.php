@props([
    'heading' => null,
    'subheading' => null,
])

{{-- Shared frame for the admin pages: title, section menu and content area. --}}
<section class="flex w-full flex-col gap-6">
    <div>
        <div class="flex items-center gap-2">
            <flux:badge size="sm" icon="shield-check" color="red">{{ __('Administrator') }}</flux:badge>
            <flux:text class="text-sm">{{ app(\App\Contracts\BookingSettingsStore::class)->get()['organisation_name'] }}</flux:text>
        </div>
        <flux:heading size="xl" level="1" class="mt-2">{{ __('Administration') }}</flux:heading>
        <flux:subheading size="lg">{{ __('Manage bookings, fleet, people and rules for the whole organisation.') }}</flux:subheading>
    </div>

    <div class="flex items-start gap-8 max-lg:flex-col">
        <div class="w-full lg:w-[230px] lg:shrink-0">
            <flux:navlist aria-label="{{ __('Administration') }}">
                @foreach (array_filter([
                    auth()->user()->can('review-vehicle-schedules') ? ['route' => 'approver.schedules', 'icon' => 'table-cells', 'label' => __('Vehicle schedule (Spreadsheet)')] : null,
                    ['route' => 'admin.schedule', 'icon' => 'calendar-days', 'label' => __('Vehicle schedule'), 'badge' => count(app(\App\Contracts\BookingRequestStore::class)->activeSchedules(\App\Enums\ScheduleReviewStatus::ChangesRequested)) ?: null],
                    ['route' => 'admin.dashboard', 'icon' => 'chart-pie', 'label' => __('Overview')],
                    ['route' => 'admin.bookings', 'icon' => 'clipboard-document-list', 'label' => __('All booking requests')],
                    ['route' => 'admin.vehicles', 'icon' => 'truck', 'label' => __('Vehicles')],
                    ['route' => 'admin.drivers', 'icon' => 'identification', 'label' => __('Drivers')],
                    ['route' => 'admin.users', 'icon' => 'user-group', 'label' => __('Users & roles')],
                    ['route' => 'admin.reports', 'icon' => 'presentation-chart-bar', 'label' => __('Reports')],
                    ['route' => 'admin.settings', 'icon' => 'cog-6-tooth', 'label' => __('Settings & rules')],
                ]) as $item)
                    <flux:navlist.item
                        wire:key="admin-nav-{{ $item['route'] }}"
                        :icon="$item['icon']"
                        :href="route($item['route'])"
                        :current="request()->routeIs($item['route'])"
                        :badge="$item['badge'] ?? null"
                        badge:color="red"
                        wire:navigate
                    >
                        {{ $item['label'] }}
                    </flux:navlist.item>
                @endforeach
            </flux:navlist>
        </div>

        <flux:separator class="lg:hidden" />

        <div class="flex w-full min-w-0 flex-1 flex-col gap-6">
            @if ($heading)
                <div>
                    <flux:heading size="lg" level="2">{{ $heading }}</flux:heading>
                    @if ($subheading)
                        <flux:text>{{ $subheading }}</flux:text>
                    @endif
                </div>
            @endif

            {{ $slot }}
        </div>
    </div>
</section>
