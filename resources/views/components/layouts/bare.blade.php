@props(['title' => 'CRD Performance Deck'])

{{-- A page with no sidebar or top bar, for content shown inside a pop-up. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} · CRD Performance Deck</title>
    {{-- Same Light / Dark as the main window (set by the top bar's switch, remembered on this browser) --}}
    <script>try { document.documentElement.dataset.theme = localStorage.getItem('theme') === 'dark' ? 'dark' : 'light'; } catch (e) { document.documentElement.dataset.theme = 'light'; }</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if (is_file(public_path('build/assets/theme-dark.css')))
        <link rel="stylesheet" href="{{ asset('build/assets/theme-dark.css') }}?v={{ filemtime(public_path('build/assets/theme-dark.css')) }}">
    @endif
</head>
<body class="bg-white font-sans text-ink antialiased">
    {{ $slot }}
    @if (request()->boolean('embed'))
        {{-- A page shown inside the Exclusive Lead Tracker's Settings: its links and forms stay in that frame --}}
        <script>
            document.querySelectorAll('a[href^="/"], a[href^="' + location.origin + '"]').forEach((link) => {
                const url = new URL(link.href, location.href);
                if (url.origin === location.origin && !url.searchParams.has('embed')) { url.searchParams.set('embed', '1'); link.href = url; }
            });
            document.querySelectorAll('form').forEach((form) => {
                if (form.querySelector('input[name="embed"]')) return;
                const input = Object.assign(document.createElement('input'), { type: 'hidden', name: 'embed', value: '1' });
                form.append(input);
            });
        </script>
    @endif
</body>
</html>
