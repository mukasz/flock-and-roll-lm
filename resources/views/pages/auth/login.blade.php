<x-layouts::auth title="Logowanie">
    <div class="flex flex-col gap-5">
        <x-auth-header title="Zaloguj się" description="Wpisz swój adres e-mail i hasło, aby kontynuować" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        {{-- @chisel-passkeys --}}
        <x-passkey-verify />
        {{-- @end-chisel-passkeys --}}

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-5">
            @csrf

            <!-- Email Address -->
            <flux:input
                name="email"
                label="Adres e-mail"
                :value="old('email')"
                type="email"
                required
                autofocus
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <div class="relative">
                <flux:input
                    name="password"
                    label="Hasło"
                    type="password"
                    required
                    autocomplete="current-password"
                    placeholder="Hasło"
                    viewable
                />

                @if (Route::has('password.request'))
                    <flux:link class="absolute top-0 text-sm end-0" :href="route('password.request')" wire:navigate>
                        Zapomniałeś hasła?
                    </flux:link>
                @endif
            </div>

            <!-- Remember Me -->
            <flux:checkbox name="remember" label="Zapamiętaj mnie" :checked="old('remember')" />

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    Zaloguj się
                </flux:button>
            </div>
        </form>
    </div>

    {{-- @chisel-registration --}}
    <x-slot:footer>
        <div class="space-x-1 rtl:space-x-reverse">
            <span>Nie masz jeszcze konta?</span>
            <flux:link :href="route('register')" wire:navigate data-test="register-link">Zarejestruj się</flux:link>
        </div>
    </x-slot:footer>
    {{-- @end-chisel-registration --}}
</x-layouts::auth>
