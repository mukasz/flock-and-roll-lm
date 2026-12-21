<x-layouts::auth title="Weryfikacja adresu e-mail">
    <div class="flex flex-col gap-5">
        <flux:text class="text-center">
            Zweryfikuj swój adres e-mail, klikając link, który właśnie do Ciebie wysłaliśmy.
        </flux:text>

        @if (session('status') == 'verification-link-sent')
            <flux:text class="text-center font-medium !text-green-600 dark:!text-green-400">
                Nowy link weryfikacyjny został wysłany na adres e-mail podany podczas rejestracji.
            </flux:text>
        @endif

        <div class="flex flex-col items-center gap-3">
            <form method="POST" action="{{ route('verification.send') }}" class="w-full">
                @csrf
                <flux:button type="submit" variant="primary" class="w-full">
                    Wyślij ponownie link weryfikacyjny
                </flux:button>
            </form>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <flux:button variant="ghost" type="submit" class="text-sm cursor-pointer" data-test="logout-button">
                    Wyloguj się
                </flux:button>
            </form>
        </div>
    </div>
</x-layouts::auth>
