<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-dvh bg-zinc-50 antialiased dark:bg-zinc-950">
        <div class="flex min-h-dvh flex-col items-center justify-center gap-4 px-4 py-8">
            <div class="flex w-full max-w-[360px] flex-col gap-4">
                <a href="{{ route('home') }}" class="flex flex-col items-center gap-3 text-center" wire:navigate>
                    <x-app-logo-icon class="size-12 shadow-xs" />
                    <span class="text-xl font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                        Flock &amp; Roll
                    </span>
                </a>

                <div class="rounded-xl border border-zinc-200 bg-white px-6 py-6 text-zinc-900 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">
                    {{ $slot }}
                </div>

                @isset($footer)
                    <div class="rounded-xl border border-zinc-200 bg-white px-6 py-4 text-center text-sm text-zinc-600 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400">
                        {{ $footer }}
                    </div>
                @endisset
            </div>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
