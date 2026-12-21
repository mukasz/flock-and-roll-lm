<x-layouts::auth title="Rejestracja">
    <div class="flex flex-col gap-5">
        <x-auth-header title="Utwórz konto" description="Uzupełnij dane poniżej, aby się zarejestrować" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('register.store') }}" class="flex flex-col gap-4">
            @csrf
            <!-- Name -->
            <flux:input
                name="name"
                label="Imię i nazwisko"
                :value="old('name')"
                type="text"
                required
                autofocus
                autocomplete="name"
                placeholder="Jan Kowalski"
            />

            <!-- Email Address -->
            <flux:input
                name="email"
                label="Adres e-mail"
                :value="old('email')"
                type="email"
                required
                autocomplete="email"
                placeholder="email@example.com"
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

            <!-- Registration Key -->
            <flux:input
                name="registration_key"
                label="Klucz rejestracji (UUID)"
                :value="old('registration_key')"
                type="text"
                required
                autocomplete="off"
                placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
            />

            <div class="flex items-center justify-end pt-1">
                <flux:button type="submit" variant="primary" class="w-full" data-test="register-user-button">
                    Utwórz konto
                </flux:button>
            </div>
        </form>
    </div>

    <x-slot:footer>
        <div class="space-x-1 rtl:space-x-reverse">
            <span>Masz już konto?</span>
            <flux:link :href="route('login')" wire:navigate data-test="login-link">Zaloguj się</flux:link>
        </div>
    </x-slot:footer>
</x-layouts::auth>
