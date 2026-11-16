@php
    $settings = \App\Support\Settings::all();
@endphp
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="config('app.frontend_url')">
            {{ config('app.name') }} – {{ $settings['institution_name'] }} · {{ $settings['campus_name'] }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            {{ $settings['office_name'] }}, {{ $settings['institution_name'] }} – {{ $settings['campus_name'] }}
            This is an automated message from {{ config('app.name') }}. Please do not reply to this e-mail.
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
