<x-layouts::app.sidebar :title="$title ?? null">
    <flux:main>
        @if (auth()->user()?->must_change_password)
            <flux:callout variant="warning" icon="exclamation-triangle" class="mb-6" data-test="change-password-reminder">
                <flux:callout.heading>{{ __('Please change your password in Central ID') }}</flux:callout.heading>
                <flux:callout.text>
                    {{ __('Central ID asks you to change your password. Sign in to Central ID to change it.') }}
                    <flux:link :href="route('security.edit')" wire:navigate>{{ __('More details') }}</flux:link>
                </flux:callout.text>
            </flux:callout>
        @endif

        {{ $slot }}
    </flux:main>
</x-layouts::app.sidebar>
