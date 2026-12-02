<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Log in to your account')" :description="__('Sign in with your Central ID username or email and password')" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
            @csrf

            <!-- Central ID username or email -->
            <flux:input
                name="login"
                :label="__('Username or email')"
                :value="old('login')"
                type="text"
                required
                autofocus
                autocomplete="username"
                :placeholder="__('Central ID username or email')"
            />

            <!-- Password -->
            <flux:input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="current-password"
                :placeholder="__('Password')"
                viewable
            />

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    {{ __('Log in') }}
                </flux:button>
            </div>
        </form>

        <p class="text-center text-sm text-zinc-600 dark:text-zinc-400">
            {{ __('Accounts and passwords are managed in the Central ID system.') }}
        </p>
    </div>
</x-layouts::auth>
