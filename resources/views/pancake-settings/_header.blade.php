{{-- Pancake Chats → Settings header: tabs Pages / Shortcuts / Rules and Save (for the page's form#settings-form). --}}
<header class="flex flex-wrap items-center gap-3">
    <h1 class="font-display text-2xl font-bold tracking-tight">Settings</h1>
    @if ($canManage)
        <button type="submit" form="settings-form" class="ml-auto h-9 rounded-lg bg-ink px-4 text-sm font-semibold text-white hover:bg-black">Save</button>
    @else
        <span class="ml-auto text-xs text-muted">View only: a CRA Supervisor or Team Lead changes these.</span>
    @endif
</header>
<nav class="flex gap-1" aria-label="Settings">
    @foreach (['pages' => 'Pages', 'shortcuts' => 'Shortcuts', 'rules' => 'Rules'] as $key => $label)
        <a href="{{ route('pancake-chats.settings.'.$key) }}" aria-selected="{{ $current === $key ? 'true' : 'false' }}"
           class="inbox-tab flex h-9 items-center rounded-lg px-3 text-sm font-semibold text-muted hover:bg-white aria-selected:bg-ink aria-selected:text-white">{{ $label }}</a>
    @endforeach
</nav>
@if (session('status'))
    <p role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-2.5 text-sm text-teal-700">{{ session('status') }}</p>
@endif
@if ($errors->any())
    <div role="alert" class="rounded-lg bg-coral-50 px-4 py-2.5 text-sm text-coral-700">{{ $errors->first() }}</div>
@endif
<p class="text-xs text-muted">The AI agent isn't connected yet: these take effect once it is.</p>
