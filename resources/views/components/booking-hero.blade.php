@props([
    'badge',
    'badgeIcon' => 'truck',
    'heading',
    'description',
])

{{-- Page banner used by the booking pages. The slot holds the page's main actions. --}}
<div {{ $attributes->class('flex flex-col gap-6 overflow-hidden rounded-2xl border border-zinc-200 bg-zinc-50 p-6 md:flex-row md:items-center dark:border-zinc-700 dark:bg-zinc-900') }}>
    <div class="flex-1 space-y-2">
        <flux:badge size="sm" :icon="$badgeIcon" color="zinc">{{ $badge }}</flux:badge>
        <flux:heading size="xl" level="1">{{ $heading }}</flux:heading>
        <flux:text class="max-w-prose">{{ $description }}</flux:text>
        @if ($slot->isNotEmpty())
            <div class="flex flex-wrap gap-2 pt-2">{{ $slot }}</div>
        @endif
    </div>
    <img src="{{ asset('images/booker-hero.svg') }}" alt="" class="hidden w-full max-w-sm rounded-xl md:block" />
</div>
