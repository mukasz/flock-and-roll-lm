@props([
    'sidebar' => false,
])

@if($sidebar)
    <flux:sidebar.brand :name="config('app.name') === 'Laravel' ? 'Flock & Roll' : config('app.name', 'Flock & Roll')" {{ $attributes }}>
        <x-slot name="logo" class="flex aspect-square size-8 items-center justify-center overflow-hidden rounded-full">
            <x-app-logo-icon class="size-8" />
        </x-slot>
    </flux:sidebar.brand>
@else
    <flux:brand :name="config('app.name') === 'Laravel' ? 'Flock & Roll' : config('app.name', 'Flock & Roll')" {{ $attributes }}>
        <x-slot name="logo" class="flex aspect-square size-8 items-center justify-center overflow-hidden rounded-full">
            <x-app-logo-icon class="size-8" />
        </x-slot>
    </flux:brand>
@endif
