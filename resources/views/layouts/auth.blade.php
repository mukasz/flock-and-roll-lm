<x-layouts::auth.card :title="$title ?? null">
    {{ $slot }}

    @isset($footer)
        <x-slot:footer>
            {{ $footer }}
        </x-slot:footer>
    @endisset
</x-layouts::auth.card>
