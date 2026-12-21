@props(['name'])

@switch($name)
    @case('rabbit')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M9 11V4.5a1.5 1.5 0 0 1 3 0V9" />
            <path d="M12 9V4.5a1.5 1.5 0 0 1 3 0V11" />
            <circle cx="12" cy="15" r="5" />
            <circle cx="10.2" cy="14" r="0.6" fill="currentColor" stroke="none" />
            <circle cx="13.8" cy="14" r="0.6" fill="currentColor" stroke="none" />
            <path d="M11 16.5h2" />
        </svg>
        @break

    @case('sheep')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M7.5 10.5a3.5 3.5 0 0 1 4.5-3.3 3.5 3.5 0 0 1 4.5 3.3c1.6.4 2.5 1.8 2.5 3.5 0 2-1.5 3.5-3.5 3.5h-7C6.5 17.5 5 16 5 14c0-1.7.9-3.1 2.5-3.5Z" />
            <circle cx="12" cy="14" r="3" />
            <path d="M9 17.5v2" />
            <path d="M15 17.5v2" />
            <circle cx="11" cy="13.5" r="0.5" fill="currentColor" stroke="none" />
            <circle cx="13" cy="13.5" r="0.5" fill="currentColor" stroke="none" />
        </svg>
        @break

    @case('pig')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M5 12c0-3.5 3-6 7-6s7 2.5 7 6v2c0 3-2.5 5-7 5s-7-2-7-5v-2Z" />
            <path d="M6.5 8 5 5l3.5 1.5" />
            <path d="M17.5 8 19 5l-3.5 1.5" />
            <ellipse cx="12" cy="14.5" rx="3" ry="2" />
            <circle cx="10.8" cy="14.5" r="0.5" fill="currentColor" stroke="none" />
            <circle cx="13.2" cy="14.5" r="0.5" fill="currentColor" stroke="none" />
            <circle cx="9.2" cy="11" r="0.6" fill="currentColor" stroke="none" />
            <circle cx="14.8" cy="11" r="0.6" fill="currentColor" stroke="none" />
        </svg>
        @break

    @case('cow')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M7 7 5 4.5" />
            <path d="M17 7l2-2.5" />
            <path d="M5.5 10 3.5 9l1 3" />
            <path d="M18.5 10 20.5 9l-1 3" />
            <rect x="6" y="7" width="12" height="12" rx="4" />
            <path d="M6 14h12" />
            <circle cx="9.5" cy="11" r="0.6" fill="currentColor" stroke="none" />
            <circle cx="14.5" cy="11" r="0.6" fill="currentColor" stroke="none" />
            <circle cx="10" cy="16.5" r="0.5" fill="currentColor" stroke="none" />
            <circle cx="14" cy="16.5" r="0.5" fill="currentColor" stroke="none" />
        </svg>
        @break

    @case('horse')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M8 20v-4l-1-3 2-6 3-3 1 3 5 3-1 3-3 1-1 6" />
            <circle cx="12.5" cy="9.5" r="0.6" fill="currentColor" stroke="none" />
            <path d="M9 7 7 9" />
            <path d="M8 10 6 12" />
        </svg>
        @break

    @case('small_dog')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M7 9 5.5 6.5 9 7.5" />
            <path d="M17 9 18.5 6.5 15 7.5" />
            <path d="M6.5 12c0-3 2.5-5 5.5-5s5.5 2 5.5 5v2c0 3-2.5 5-5.5 5s-5.5-2-5.5-5v-2Z" />
            <circle cx="9.8" cy="11.5" r="0.6" fill="currentColor" stroke="none" />
            <circle cx="14.2" cy="11.5" r="0.6" fill="currentColor" stroke="none" />
            <path d="M11 14.2h2l-1 1.2-1-1.2Z" fill="currentColor" stroke="none" />
            <path d="M10.5 16.5a2 2 0 0 0 3 0" />
        </svg>
        @break

    @case('big_dog')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M6 10 4 4l5 3" />
            <path d="M18 10 20 4l-5 3" />
            <path d="M6 10c0-2.5 2.5-4 6-4s6 1.5 6 4v3c0 4-3 7-6 7s-6-3-6-7v-3Z" />
            <circle cx="9.5" cy="11.5" r="0.7" fill="currentColor" stroke="none" />
            <circle cx="14.5" cy="11.5" r="0.7" fill="currentColor" stroke="none" />
            <path d="M10.8 15h2.4l-1.2 1.5-1.2-1.5Z" fill="currentColor" stroke="none" />
            <path d="M9.5 17.5h5" />
        </svg>
        @break

    @case('fox')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M5 5l3 5h8l3-5 1 7c0 4.5-4 7.5-8 7.5S4 16.5 4 12l1-7Z" />
            <circle cx="9.5" cy="12.5" r="0.6" fill="currentColor" stroke="none" />
            <circle cx="14.5" cy="12.5" r="0.6" fill="currentColor" stroke="none" />
            <path d="M10.8 15.5h2.4L12 17l-1.2-1.5Z" fill="currentColor" stroke="none" />
        </svg>
        @break

    @case('wolf')
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M5 10 4 4l5 3h6l5-3-1 6 1.5 3.5L17 16l-5 4-5-4-3.5-2.5L5 10Z" />
            <circle cx="9.5" cy="12" r="0.7" fill="currentColor" stroke="none" />
            <circle cx="14.5" cy="12" r="0.7" fill="currentColor" stroke="none" />
            <path d="M10.8 15.5h2.4L12 17l-1.2-1.5Z" fill="currentColor" stroke="none" />
        </svg>
        @break

    @default
        <svg {{ $attributes->merge(['class' => 'size-6']) }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="8" />
        </svg>
@endswitch
