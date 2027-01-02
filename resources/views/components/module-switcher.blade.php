@props(['current' => 'deck'])

{{-- Top left, for whoever can open Pancake Chats: the module you're in, and a menu to switch to the other. --}}
@can('pancake_chats.view')
    @php($modules = ['deck' => ['Performance Deck', route('home'), 'bg-[#ffc21a] text-ink', 'M5 20V10M10 20V5M15 20v-7M20 20H3'], 'chats' => ['Pancake Chats', route('pancake-chats.index'), 'bg-[#8b5cf6] text-white', 'M4 5h16v11H9l-5 4z']])
    <div class="relative">
        <button type="button" popovertarget="module-switcher" class="flex h-9 items-center gap-2 rounded-lg bg-ink pr-2.5 pl-1.5 text-sm font-semibold text-white">
            <span class="grid size-6 place-items-center rounded-md {{ $modules[$current][2] }}" aria-hidden="true">
                <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $modules[$current][3] }}"/></svg>
            </span>
            {{ $modules[$current][0] }}
            <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
        </button>
        <div popover id="module-switcher" class="fixed top-[3.5rem] right-auto bottom-auto left-4 m-0 w-64 rounded-xl border border-line bg-white p-1.5 shadow-lg lg:left-[84px]" aria-label="Switch module">
            @foreach ($modules as $key => [$name, $url, $icon, $path])
                <a href="{{ $url }}" @if ($key === $current) aria-current="page" @endif class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm font-semibold hover:bg-canvas aria-[current=page]:bg-[#fff4cc]">
                    <span class="grid size-7 place-items-center rounded-md {{ $icon }}" aria-hidden="true">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $path }}"/></svg>
                    </span>
                    {{ $name }}
                </a>
            @endforeach
        </div>
    </div>
@endcan
