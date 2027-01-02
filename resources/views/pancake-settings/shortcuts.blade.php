{{-- Pancake Chats → Settings → Shortcuts: which Team "/" shortcuts the AI may send, and when. --}}
@php($field = 'rounded-[0.625rem] border border-[#d9d9d6] bg-[#fffdf3] px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none')
<x-layouts.pancake title="Settings">
    <div class="rect-buttons flex flex-col gap-4 lg:min-h-0 lg:flex-1 lg:overflow-y-auto">
        @include('pancake-settings._header', ['current' => 'shortcuts'])
        <form id="settings-form" method="POST" action="{{ route('pancake-chats.settings.shortcuts.save') }}" class="overflow-x-auto rounded-2xl border border-line bg-white">
            @csrf @method('PUT')
            @if ($shortcuts->isEmpty())
                <p class="px-4 py-10 text-center text-sm text-muted">No Team shortcuts yet. Add them under <a href="{{ route('pancake-chats.shortcuts.index', ['tab' => 'team']) }}" class="font-semibold underline">Shortcuts → Team</a>.</p>
            @else
                <table class="w-full min-w-[48rem] text-sm">
                    <thead>
                        <tr class="border-b border-line text-left text-xs text-muted">
                            <th class="px-4 py-2.5 font-semibold">AI</th>
                            <th class="px-4 py-2.5 font-semibold">Shortcut</th>
                            <th class="px-4 py-2.5 font-semibold">What it says</th>
                            <th class="px-4 py-2.5 font-semibold">When the AI sends it</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($shortcuts as $shortcut)
                            <tr class="border-t border-[#f1f1ef]">
                                <td class="px-4 py-2">@include('pancake-settings._switch', ['name' => "ai[{$shortcut->id}]", 'checked' => $shortcut->ai_allowed, 'disabled' => ! $canManage, 'label' => "AI may send /{$shortcut->keyword}"])</td>
                                <td class="px-4 py-2"><code class="rounded bg-[#f1f1ef] px-1.5 py-0.5 font-mono text-xs font-bold">/{{ $shortcut->keyword }}</code></td>
                                <td class="max-w-md px-4 py-2"><span class="line-clamp-2">{{ $shortcut->text }}</span></td>
                                <td class="px-4 py-2">
                                    <input name="when[{{ $shortcut->id }}]" value="{{ $shortcut->ai_when }}" placeholder="e.g. Customer asks the price" aria-label="When the AI sends /{{ $shortcut->keyword }}" class="{{ $field }} h-9 w-full min-w-64" @disabled(! $canManage)>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <p class="border-t border-line px-4 py-3 text-xs text-muted">The AI only sends ticked shortcuts, word for word, and fills the blanks (name, address, order). When a CRA has her own version of a shortcut, the AI uses hers in her chats. Change the wording under <a href="{{ route('pancake-chats.shortcuts.index', ['tab' => 'team']) }}" class="underline">Shortcuts → Team</a>.</p>
        </form>
    </div>
</x-layouts.pancake>
