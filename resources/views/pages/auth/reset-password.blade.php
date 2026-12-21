<x-layouts::auth title="Ustaw nowe hasło">
    <div class="flex flex-col gap-5">
        <x-auth-header title="Ustaw nowe hasło" description="Wprowadź nowe hasło poniżej" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('password.update') }}" class="flex flex-col gap-4">
            @csrf
            <!-- Token -->
            <input type="hidden" name="token" value="{{ request()->route('token') }}">

            <!-- Email Address -->
            <flux:input
                name="email"
                value="{{ request('email') }}"
                label="Adres e-mail"
                type="email"
                required
                autocomplete="email"
            />

            <!-- Password -->
            <flux:input
                name="password"
                label="Hasło"
                type="password"
                required
                autocomplete="new-password"
                placeholder="Hasło"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <!-- Confirm Password -->
            <flux:input
                name="password_confirmation"
                label="Potwierdź hasło"
                type="password"
                required
                autocomplete="new-password"
                placeholder="Potwierdź hasło"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <div class="flex items-center justify-end pt-1">
                <flux:button type="submit" variant="primary" class="w-full" data-test="reset-password-button">
                    Zresetuj hasło
                </flux:button>
            </div>
        </form>
    </div>
</x-layouts::auth>
