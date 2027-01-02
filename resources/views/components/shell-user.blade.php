{{-- The top bar's right end in both modules: Light / Dark, who is signed in, Sign out. --}}
@php($user = auth()->user())
<div class="flex rounded-full border border-line bg-white p-0.5" role="group" aria-label="Theme" data-theme-switch>
    @foreach (['light' => ['Light', 'M12 3v1.5M12 19.5V21M4.6 4.6l1.1 1.1M18.3 18.3l1.1 1.1M3 12h1.5M19.5 12H21M4.6 19.4l1.1-1.1M18.3 5.7l1.1-1.1M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z'], 'dark' => ['Dark', 'M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5Z']] as $theme => [$themeLabel, $path])
        <button type="button" data-theme-set="{{ $theme }}" aria-pressed="false" title="{{ $themeLabel }} theme" aria-label="{{ $themeLabel }} theme"
                class="grid size-8 place-items-center rounded-full text-muted transition hover:text-ink aria-pressed:bg-brand-600 aria-pressed:text-white">
            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $path }}"/></svg>
        </button>
    @endforeach
</div>
<span class="flex items-center gap-2" title="{{ $user->roleLabel() }}">
    <span class="hidden text-sm font-semibold sm:inline">{{ $user->displayName() }}</span>
    <x-avatar :user="$user" class="size-8" />
</span>
<form method="POST" action="{{ route('logout') }}">
    @csrf
    <button type="submit" class="grid size-9 place-items-center rounded-full border border-line bg-white text-muted transition hover:text-ink" title="Sign out" aria-label="Sign out">
        <svg class="size-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v9m6.4-5.4a9 9 0 1 1-12.8 0"/></svg>
    </button>
</form>
