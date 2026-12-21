<x-layouts::auth title="Potwierdź hasło">
    <div class="flex flex-col gap-5">
        <x-auth-header
            title="Potwierdź hasło"
            description="To chroniony obszar aplikacji. Potwierdź swoje hasło, aby kontynuować."
        />

        <x-auth-session-status class="text-center" :status="session('status')" />

        {{-- @chisel-passkeys --}}
        <x-passkey-verify
            options-route="passkey.confirm-options"
            submit-route="passkey.confirm"
            label="Potwierdź za pomocą klucza dostępu"
            loading-label="Potwierdzanie..."
            separator="Lub potwierdź hasłem"
        />
        {{-- @end-chisel-passkeys --}}

        <form method="POST" action="{{ route('password.confirm.store') }}" class="flex flex-col gap-5">
            @csrf

            <flux:input
                name="password"
                label="Hasło"
                type="password"
                required
                autocomplete="current-password"
                placeholder="Hasło"
                viewable
            />

            <flux:button variant="primary" type="submit" class="w-full" data-test="confirm-password-button">
                Potwierdź
            </flux:button>
        </form>
    </div>
</x-layouts::auth>
