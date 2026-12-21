<x-layouts::auth title="Uwierzytelnianie dwuskładnikowe">
    <div class="flex flex-col gap-5">
        <div
            class="relative w-full h-auto"
            x-cloak
            x-data="{
                showRecoveryInput: @js($errors->has('recovery_code')),
                code: '',
                recovery_code: '',
                focusOtp() {
                    this.$nextTick(() => this.$refs.otp?.querySelector('input')?.focus());
                },
                init() {
                    if (! this.showRecoveryInput) {
                        this.focusOtp();
                    }
                },
                toggleInput() {
                    this.showRecoveryInput = !this.showRecoveryInput;

                    this.code = '';
                    this.recovery_code = '';

                    $nextTick(() => {
                        this.showRecoveryInput
                            ? this.$refs.recovery_code?.focus()
                            : this.focusOtp();
                    });
                },
            }"
        >
            <div x-show="!showRecoveryInput">
                <x-auth-header
                    title="Kod uwierzytelniający"
                    description="Wpisz kod z aplikacji uwierzytelniającej."
                />
            </div>

            <div x-show="showRecoveryInput">
                <x-auth-header
                    title="Kod odzyskiwania"
                    description="Potwierdź dostęp do konta, wpisując jeden z kodów odzyskiwania."
                />
            </div>

            <form method="POST" action="{{ route('two-factor.login.store') }}">
                @csrf

                <div class="space-y-5 text-center">
                    <div x-show="!showRecoveryInput">
                        <div class="flex items-center justify-center my-5 overflow-x-auto" x-ref="otp">
                            <flux:otp
                                x-model="code"
                                length="6"
                                name="code"
                                label="Kod OTP"
                                label:sr-only
                                class="mx-auto"
                             />
                        </div>
                    </div>

                    <div x-show="showRecoveryInput">
                        <div class="my-5">
                            <flux:input
                                type="text"
                                name="recovery_code"
                                x-ref="recovery_code"
                                x-bind:required="showRecoveryInput"
                                autocomplete="one-time-code"
                                x-model="recovery_code"
                            />
                        </div>

                        @error('recovery_code')
                            <flux:text color="red">
                                {{ $message }}
                            </flux:text>
                        @enderror
                    </div>

                    <flux:button
                        variant="primary"
                        type="submit"
                        class="w-full"
                    >
                        Kontynuuj
                    </flux:button>
                </div>

                <div class="mt-5 space-x-0.5 text-sm leading-5 text-center text-zinc-600 dark:text-zinc-400">
                    <span>lub możesz</span>
                    <div class="inline font-medium underline cursor-pointer text-zinc-900 dark:text-zinc-100">
                        <span x-show="!showRecoveryInput" @click="toggleInput()">zalogować się kodem odzyskiwania</span>
                        <span x-show="showRecoveryInput" @click="toggleInput()">zalogować się kodem uwierzytelniającym</span>
                    </div>
                </div>
            </form>
        </div>
    </div>
</x-layouts::auth>
