<?php

use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Passwords, two-factor authentication and sign-in methods are managed in the
 * Central ID system; this application only reads accounts, so there is nothing to change here.
 */
new #[Title('Security settings')] class extends Component {
    //
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Security settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Security')" :subheading="__('Password and sign-in security')">
        <div class="my-6 space-y-4" data-test="central-security">
            <flux:callout icon="shield-check" :heading="__('Security is managed in Central ID')" :text="__('Change your password and set up two-factor authentication in the Central ID system. This application signs you in with your Central ID account and never changes it.')" />

            @if (auth()->user()->must_change_password)
                <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Please change your password in Central ID')" :text="__('Central ID asks you to change your password. Sign in to Central ID to change it.')" />
            @endif
        </div>
    </x-pages::settings.layout>
</section>
