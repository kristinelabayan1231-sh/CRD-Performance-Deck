{{-- Pancake Chats → Settings → Pages: each active page's Pancake connection and AI agent mode. --}}
<x-layouts.pancake title="Settings">
    <div class="rect-buttons flex flex-col gap-4 lg:min-h-0 lg:flex-1 lg:overflow-y-auto">
        @include('pancake-settings._header', ['current' => 'pages'])
        <form id="settings-form" method="POST" action="{{ route('pancake-chats.settings.pages.save') }}" class="overflow-x-auto rounded-2xl border border-line bg-white">
            @csrf @method('PUT')
            <table class="w-full min-w-[36rem] text-sm">
                <thead>
                    <tr class="border-b border-line text-left text-xs text-muted">
                        <th class="px-4 py-2.5 font-semibold">Page</th>
                        <th class="px-4 py-2.5 font-semibold">Pancake</th>
                        <th class="px-4 py-2.5 font-semibold">AI agent</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($pages as ['page' => $page, 'connected' => $connected])
                        <tr class="border-t border-[#f1f1ef]">
                            <td class="px-4 py-2.5 font-semibold">{{ $page->name }}</td>
                            <td class="px-4 py-2.5">
                                @if ($connected)
                                    <span class="font-semibold text-teal-700">✓ Connected</span>
                                @else
                                    <span class="font-semibold text-[#b91c1c]">{{ blank($page->access_token) ? 'No token' : 'Expired' }}</span>
                                    @can('pancake_pages.manage')
                                        <a href="{{ route('settings.pancake-pages.index') }}" class="ml-1.5 rounded-lg bg-ink px-2.5 py-1 text-xs font-semibold text-white hover:bg-black">Renew</a>
                                    @endcan
                                @endif
                            </td>
                            <td class="px-4 py-2.5">
                                <div class="inline-flex overflow-hidden rounded-lg border border-line text-xs font-semibold" role="radiogroup" aria-label="AI agent on {{ $page->name }}">
                                    @foreach (\App\Models\PancakePage::AI_MODES as $mode => $label)
                                        <label class="{{ $canManage ? 'cursor-pointer' : '' }}">
                                            <input type="radio" name="modes[{{ $page->page_id }}]" value="{{ $mode }}" class="peer sr-only" @checked($page->ai_mode === $mode) @disabled(! $canManage)>
                                            <span class="block px-3 py-1.5 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500 {{ $mode === 'live' ? 'peer-checked:bg-[#8b5cf6] peer-checked:text-white' : 'peer-checked:bg-ink peer-checked:text-white' }}">{{ $label }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p class="border-t border-line px-4 py-3 text-xs text-muted">Drafts only = the AI writes replies for review in Trial and sends nothing. Unpublished pages aren't in Pancake; their leads go to SMS Reminders.</p>
        </form>
    </div>
</x-layouts.pancake>
