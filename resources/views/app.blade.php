<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ config('app.name', 'Slotwise') }}</title>

        {{-- The Inertia page bundle is built by the frontend toolchain. Until
             `vite build` has produced public/build/manifest.json (first frontend
             build), render without the script tags instead of failing the page. --}}
        @if (file_exists(public_path('build/manifest.json')))
            @vite(['resources/js/app.js'])
        @endif
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
