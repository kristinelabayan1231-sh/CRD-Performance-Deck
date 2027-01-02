<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Where to work · CRD</title>
    <x-favicons />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
{{-- After sign-in, for whoever can open Pancake Chats: the sign-in page's waves and wordmark, and a card per module.
     Styles: the "login" and "workspace" sections of resources/css/app.css. --}}
<body class="login-page min-h-screen font-sans antialiased">
    @include('auth._waves')

    <main class="login-main workspace-main">
        @include('auth._brand')
        @php($hour = now(config('segmentation.timezone'))->hour)
        <h1 class="workspace-hello">Good {{ $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening') }}, {{ \Illuminate\Support\Str::before(auth()->user()->displayName(), ' ') }}.</h1>
        <p class="workspace-ask">Where do you want to work?</p>

        <div class="workspace-cards">
            @foreach ([
                ['Performance Deck', 'Sales, leads, trackers, SMS Reminders and the board.', route('home'), 'deck', false],
                ['Pancake Chats', 'Messenger chats from our pages, with the customer\'s orders beside each chat.', route('pancake-chats.index'), 'chats', true],
            ] as [$name, $about, $url, $kind, $new])
                <a href="{{ $url }}" class="workspace-card">
                    <span class="workspace-icon workspace-icon-{{ $kind }}" aria-hidden="true">
                        @if ($kind === 'deck')
                            <svg viewBox="0 0 24 24"><path d="M5 20V10M10 20V5M15 20v-7M20 20H3"/></svg>
                        @else
                            <svg viewBox="0 0 24 24"><path d="M4 5h16v11H9l-5 4z"/></svg>
                        @endif
                    </span>
                    <span class="workspace-name">{{ $name }}@if ($new)<i>New</i>@endif</span>
                    <span class="workspace-about">{{ $about }}</span>
                    <span class="workspace-open">Open {{ $name }} <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
                </a>
            @endforeach
        </div>
        <p class="workspace-note">Same customers and orders in both. Switch any time from the top left.</p>
    </main>
</body>
</html>
