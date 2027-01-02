@props(['title' => 'Pancake Chats'])

{{-- Pancake Chats' own shell: its own rail (Inbox, Ready to order, Shortcuts, Trial, Settings) and the module switcher top
     left, back to the Performance Deck. The page fills the window below the top bar. --}}
@php($user = auth()->user())
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} · Pancake Chats</title>
    <x-favicons />
    <script>try { document.documentElement.dataset.theme = localStorage.getItem('theme') === 'dark' ? 'dark' : 'light'; } catch (e) { document.documentElement.dataset.theme = 'light'; }</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if (is_file(public_path('build/assets/theme-dark.css')))
        <link rel="stylesheet" href="{{ asset('build/assets/theme-dark.css') }}?v={{ filemtime(public_path('build/assets/theme-dark.css')) }}">
    @endif
</head>
<body data-shortcut-scope class="min-h-screen bg-canvas font-sans text-ink antialiased">
    <nav class="rail fixed inset-x-0 bottom-0 z-40 flex h-[4.25rem] items-center gap-1 overflow-x-auto px-2 pb-[env(safe-area-inset-bottom)] lg:inset-x-auto lg:inset-y-0 lg:left-0 lg:h-auto lg:w-[68px] lg:flex-col lg:overflow-y-auto lg:px-0.5 lg:py-3"
         aria-label="Pancake Chats">
        <a href="{{ route('pancake-chats.index') }}" class="mb-2 hidden shrink-0 rounded-xl focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:outline-none lg:block" aria-label="Pancake Chats home">
            <x-crd-logo variant="rail" class="size-[2.375rem]" />
        </a>
        @foreach ([
            ['Deck', route('home'), false, 'overview'],
            ['Inbox', route('pancake-chats.index'), request()->routeIs('pancake-chats.index'), 'chat'],
            ['Ready to order', route('pancake-chats.ready.index'), request()->routeIs('pancake-chats.ready.*'), 'box'],
            ['Shortcuts', route('pancake-chats.shortcuts.index'), request()->routeIs('pancake-chats.shortcuts.*'), 'bolt'],
            ['Trial', route('pancake-chats.trial.index'), request()->routeIs('pancake-chats.trial.*'), 'gauge'],
            ['Settings', route('pancake-chats.settings.pages'), request()->routeIs('pancake-chats.settings.*'), 'gear'],
        ] as [$label, $href, $active, $icon])
            <a href="{{ $href }}" @if ($active) aria-current="true" @endif
               class="rail-btn flex min-h-12 min-w-16 shrink-0 flex-col items-center justify-center gap-0.5 rounded-xl px-0.5 text-[0.625rem] leading-tight font-medium tracking-[-0.01em] transition focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:outline-none lg:w-16">
                <x-shell-icon :name="$icon" class="size-[1.15rem]" />
                <span class="max-w-full text-center">{{ $label }}</span>
            </a>
        @endforeach
    </nav>

    <div class="flex min-h-screen min-w-0 flex-col pb-[calc(4.25rem+env(safe-area-inset-bottom))] lg:h-dvh lg:overflow-hidden lg:pb-0 lg:pl-[68px]">
        <header class="flex flex-wrap items-center gap-2 px-4 pt-3 sm:px-6">
            <x-module-switcher current="chats" />
            <div class="ml-auto flex items-center gap-2">
                <x-shell-user />
            </div>
        </header>
        <main class="flex-1 px-4 pt-4 pb-6 sm:px-6 lg:flex lg:min-h-0 lg:flex-col lg:overflow-hidden" data-skin="off">
            {{ $slot }}
        </main>
    </div>
</body>
</html>
