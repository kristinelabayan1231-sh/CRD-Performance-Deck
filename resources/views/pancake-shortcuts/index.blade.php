{{-- Pancake Chats → Shortcuts: "/" saved replies. Mine (everyone edits their own) and Team (supervisors edit); a
     person's own wins over the Team one with the same keyword. Power Text's export can be pasted in. --}}
@php
    $field = 'w-full rounded-[0.625rem] border border-[#d9d9d6] bg-[#fffdf3] px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $editable = $tab === 'mine' || $canEditTeam;
    $scope = $tab === 'team' ? 'team' : 'mine';
@endphp
<x-layouts.pancake title="Shortcuts">
    <div class="rect-buttons flex flex-col gap-4 lg:min-h-0 lg:flex-1">
        <header>
            <h1 class="font-display text-2xl font-bold tracking-tight">Shortcuts</h1>
            <p class="text-sm text-muted">Type <b class="font-mono text-ink">/</b> and the shortcut in a reply box on this site to put in its text. Your own shortcut wins over the Team one with the same name.</p>
        </header>

        @if (session('status'))
            <p role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-2.5 text-sm text-teal-700">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-lg bg-coral-50 px-4 py-2.5 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        <div class="grid gap-4 lg:min-h-0 lg:flex-1 {{ $editable ? 'lg:grid-cols-[minmax(0,1fr)_23rem]' : '' }}">
            <section class="flex min-h-0 flex-col overflow-hidden rounded-2xl border border-line bg-white">
                <div class="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2.5">
                    <nav class="flex gap-1" aria-label="Whose shortcuts">
                        @foreach (['mine' => 'Mine', 'team' => 'Team'] as $key => $label)
                            <a href="{{ route('pancake-chats.shortcuts.index', $key === 'team' ? ['tab' => 'team'] : []) }}" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                               class="inbox-tab flex h-9 items-center gap-1.5 rounded-lg px-3 text-sm font-semibold text-muted hover:bg-[#f6f6f5] aria-selected:bg-ink aria-selected:text-white">
                                {{ $label }} <span class="tabular-nums opacity-70">{{ $counts[$key] }}</span>
                            </a>
                        @endforeach
                    </nav>
                    <form method="GET" class="ml-auto w-full sm:w-64">
                        @if ($tab === 'team') <input type="hidden" name="tab" value="team"> @endif
                        <input type="search" name="q" value="{{ $search }}" placeholder="Search shortcuts" aria-label="Search shortcuts" class="{{ $field }} h-9">
                    </form>
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto">
                    @forelse ($shortcuts as $shortcut)
                        <div class="border-t border-[#f1f1ef] px-4 py-3 first:border-t-0">
                            <div class="flex items-start gap-3">
                                <div class="min-w-0 flex-1">
                                    <p class="flex flex-wrap items-center gap-2">
                                        <span class="font-mono text-sm font-bold">/{{ $shortcut->keyword }}</span>
                                        @if (isset($teamKeywords[$shortcut->keyword]))
                                            <span class="rounded-md bg-[#fff4cc] px-1.5 py-0.5 text-[0.6875rem] font-semibold text-[#5c4100]">Used instead of Team /{{ $shortcut->keyword }}</span>
                                        @endif
                                    </p>
                                    <p class="mt-1 text-sm whitespace-pre-line text-[#3c3c38]">{{ $shortcut->text }}</p>
                                    @if ($tab === 'team' && $shortcut->editor)
                                        <p class="mt-1 text-xs text-muted">Last changed by {{ $shortcut->editor->displayName() }} · {{ $shortcut->updated_at->timezone(config('segmentation.timezone'))->format('M j') }}</p>
                                    @endif
                                </div>
                                @if ($editable)
                                    <div class="flex shrink-0 gap-1">
                                        <button type="button" class="h-8 rounded-lg border border-line px-2.5 text-xs font-semibold hover:bg-[#f6f6f5]" data-edit-toggle="edit-{{ $shortcut->id }}">Edit</button>
                                        <form method="POST" action="{{ route('pancake-chats.shortcuts.destroy', $shortcut) }}" onsubmit="return confirm('Delete /{{ $shortcut->keyword }}?')">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="h-8 rounded-lg border border-line px-2.5 text-xs font-semibold text-coral-700 hover:bg-coral-50">Delete</button>
                                        </form>
                                    </div>
                                @endif
                            </div>
                            @if ($editable)
                                <form id="edit-{{ $shortcut->id }}" method="POST" action="{{ route('pancake-chats.shortcuts.update', $shortcut) }}" class="mt-3 flex flex-col gap-2" hidden>
                                    @csrf @method('PUT')
                                    <input name="keyword" value="{{ $shortcut->keyword }}" aria-label="Shortcut" class="{{ $field }} h-9 font-mono sm:w-56" required>
                                    <textarea name="text" rows="4" aria-label="Text" class="{{ $field }} py-2" required>{{ $shortcut->text }}</textarea>
                                    <div><button type="submit" class="h-9 rounded-lg bg-ink px-3 text-xs font-semibold text-white hover:bg-black">Save</button></div>
                                </form>
                            @endif
                        </div>
                    @empty
                        <p class="px-4 py-10 text-center text-sm text-muted">
                            @if ($search !== '')
                                No shortcut matches "{{ $search }}".
                            @elseif ($tab === 'team')
                                No Team shortcuts yet.{{ $canEditTeam ? ' Add one or paste Power Text\'s export on the right.' : ' Your supervisor adds them.' }}
                            @else
                                No shortcuts of your own yet. Add one, or bring your Power Text hotkeys over on the right.
                            @endif
                        </p>
                    @endforelse
                </div>
            </section>

            @if ($editable)
                <aside class="flex flex-col gap-4 lg:min-h-0 lg:overflow-y-auto">
                    <form method="POST" action="{{ route('pancake-chats.shortcuts.store') }}" class="flex flex-col gap-2 rounded-2xl border border-line bg-white p-4">
                        @csrf
                        <input type="hidden" name="scope" value="{{ $scope }}">
                        <h2 class="font-semibold">Add a {{ $tab === 'team' ? 'Team' : '' }} shortcut</h2>
                        <label class="text-xs font-semibold text-muted" for="new-keyword">Shortcut (one word)</label>
                        <div class="flex items-center gap-1">
                            <span class="font-mono text-sm font-bold">/</span>
                            <input id="new-keyword" name="keyword" value="{{ old('keyword') }}" placeholder="e.g. yes" class="{{ $field }} h-9 font-mono" required>
                        </div>
                        <label class="text-xs font-semibold text-muted" for="new-text">Text</label>
                        <textarea id="new-text" name="text" rows="4" placeholder="Pa reply po ng YES" class="{{ $field }} py-2" required>{{ old('text') }}</textarea>
                        <div><button type="submit" class="h-9 rounded-lg bg-[#ffc21a] px-3 text-xs font-bold text-ink hover:bg-[#ffd95c]">Add shortcut</button></div>
                    </form>

                    <form method="POST" action="{{ route('pancake-chats.shortcuts.import') }}" class="flex flex-col gap-2 rounded-2xl border border-line bg-white p-4">
                        @csrf
                        <input type="hidden" name="scope" value="{{ $scope }}">
                        <h2 class="font-semibold">Bring over from Power Text</h2>
                        <ol class="list-decimal pl-4 text-xs leading-relaxed text-muted">
                            <li>In Chrome, right-click the Power Text icon → <b>Options</b>.</li>
                            <li>Click <b>Import / Export</b>, select everything in the box (Ctrl+A) and copy (Ctrl+C).</li>
                            <li>Paste it below (Ctrl+V).</li>
                        </ol>
                        <textarea name="pasted" rows="5" aria-label="Power Text export" placeholder='{"aaa": "…", "cc": "Pa reply po ng YES"}' class="{{ $field }} py-2 font-mono text-xs" required></textarea>
                        <fieldset class="flex flex-col gap-1 text-xs">
                            <legend class="mb-1 font-semibold text-muted">If a shortcut is already here</legend>
                            <label class="flex items-center gap-2"><input type="radio" name="existing" value="keep" checked> Keep the one here</label>
                            <label class="flex items-center gap-2"><input type="radio" name="existing" value="replace"> Replace it with Power Text's</label>
                        </fieldset>
                        <div><button type="submit" class="h-9 rounded-lg bg-ink px-3 text-xs font-semibold text-white hover:bg-black">Import to {{ $tab === 'team' ? 'Team' : 'Mine' }}</button></div>
                        <p class="text-xs text-muted">Power Text keeps working in Chrome as before, on this site too.</p>
                    </form>
                </aside>
            @endif
        </div>
    </div>
</x-layouts.pancake>
