<?php

use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The signed-in person's details from the Central ID system. Read only: accounts
 * are managed in Central ID, so nothing here can be changed or deleted.
 */
new #[Title('Profile settings')] class extends Component {
    //
}; ?>

@php
    $user = auth()->user();
    $employee = $user->employee;
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Your details from the Central ID system')">
        <dl class="my-6 grid gap-4 sm:grid-cols-2" data-test="central-profile">
            @foreach ([
                __('Name') => $user->name,
                __('Username') => $user->username,
                __('Email') => $user->email ?? '-',
                __('Employee code') => $employee?->employee_code ?? '-',
                __('Department/Section') => $employee?->department ?? '-',
                __('Position') => $employee?->position ?? '-',
                __('Phone') => $employee?->mobile ?? '-',
            ] as $label => $value)
                <div wire:key="profile-{{ $loop->index }}">
                    <dt class="text-sm text-zinc-500">{{ $label }}</dt>
                    <dd class="font-medium text-zinc-900 dark:text-white">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>

        <flux:callout icon="information-circle" :heading="__('Your account is managed in Central ID')" :text="__('To change your name, email or password, use the Central ID system. This application only reads your account.')" />
    </x-pages::settings.layout>
</section>
