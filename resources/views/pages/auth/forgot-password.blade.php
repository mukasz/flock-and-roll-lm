<x-layouts::auth title="Resetowanie hasła">
    <div class="flex flex-col gap-5">
        <x-auth-header title="Nie pamiętasz hasła?" description="Wpisz swój adres e-mail, aby otrzymać link do resetowania hasła" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('password.email') }}" class="flex flex-col gap-5">
            @csrf

            <!-- Email Address -->
            <flux:input
                name="email"
                label="Adres e-mail"
                type="email"
                required
                autofocus
                placeholder="email@example.com"
            />

            <flux:button variant="primary" type="submit" class="w-full" data-test="email-password-reset-link-button">
                Wyślij link do resetowania
            </flux:button>
        </form>
    </div>

    <x-slot:footer>
        <div class="space-x-1 rtl:space-x-reverse">
            <span>Wróć do</span>
            <flux:link :href="route('login')" wire:navigate>logowania</flux:link>
        </div>
    </x-slot:footer>
</x-layouts::auth>
