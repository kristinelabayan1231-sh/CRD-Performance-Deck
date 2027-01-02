{{-- Pancake Chats → Trial: a page's AI trial. Today = the day's AI figures and the supervisor's daily checks (a Facebook
     warning or complaints at the limit turn the AI off); Review drafts = Right / Wrong on what the AI would send,
     toward 90% right before going live. The AI agent isn't connected yet. --}}
@php
    $field = 'rounded-[0.625rem] border border-[#d9d9d6] bg-[#fffdf3] px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $tz = config('segmentation.timezone');
    $pageName = fn ($trial) => $trial->page?->name ?? $trial->page_id;
@endphp
<x-layouts.pancake title="Trial">
    <div class="rect-buttons flex flex-col gap-4 lg:min-h-0 lg:flex-1 lg:overflow-y-auto">
        <header class="flex flex-wrap items-center gap-3">
            <h1 class="font-display text-2xl font-bold tracking-tight">Trial{{ $trial ? ' · '.$pageName($trial) : '' }}</h1>
            @if ($trial)
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    @if ($trials->count() > 1)
                        <form method="GET">
                            <select name="trial" onchange="this.form.submit()" aria-label="Pick a trial" class="{{ $field }} h-9">
                                @foreach ($trials as $option)
                                    <option value="{{ $option->id }}" @selected($option->id === $trial->id)>{{ $pageName($option) }} · {{ $option->starts_on->format('M j') }}</option>
                                @endforeach
                            </select>
                        </form>
                    @endif
                    <span class="text-sm text-muted">
                        @switch($status)
                            @case('running') Day {{ $dayNumber }} of {{ $trial->days }} @break
                            @case('not_started') Starts {{ $trial->starts_on->format('M j') }} @break
                            @case('ended') Ended {{ $trial->endsOn()->format('M j') }} @break
                            @default AI turned off {{ $trial->stopped_at->timezone($tz)->format('M j') }}
                        @endswitch
                    </span>
                    @if ($canManage && in_array($status, ['running', 'not_started'], true))
                        <form method="POST" action="{{ route('pancake-chats.trial.off', $trial) }}" onsubmit="return confirm('Turn the AI off for {{ $pageName($trial) }}? This ends the trial.')">
                            @csrf
                            <button type="submit" class="flex h-9 items-center gap-1.5 rounded-lg bg-[#dc2626] px-3 text-sm font-bold text-white hover:bg-[#b91c1c]">
                                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M12 3v9M6.3 6.3a8 8 0 1 0 11.4 0"/></svg>
                                Turn the AI off
                            </button>
                        </form>
                    @endif
                </div>
            @endif
        </header>

        @if (session('status'))
            <p role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-2.5 text-sm text-teal-700">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-lg bg-coral-50 px-4 py-2.5 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif
        <p class="text-xs text-muted">The AI agent isn't connected yet: the figures and drafts below start once it is.</p>

        @if ($trial && $status === 'stopped')
            <p class="rounded-lg bg-[#fee2e2] px-4 py-2.5 text-sm text-[#7f1d1d]"><b>AI off</b> · {{ $trial->stop_reason }} · {{ $trial->stopped_at->timezone($tz)->format('M j, g:i A') }}</p>
        @endif

        @if (! $trial || $canManage)
            <details class="rounded-2xl border border-line bg-white" @if (! $trial) open @endif>
                <summary class="cursor-pointer px-4 py-3 text-sm font-semibold">{{ $trial ? 'Start another trial' : 'Start a trial' }}</summary>
                @if ($canManage)
                    <form method="POST" action="{{ route('pancake-chats.trial.start') }}" class="flex flex-wrap items-end gap-3 border-t border-line px-4 py-3">
                        @csrf
                        <label class="flex flex-col gap-1 text-xs font-semibold text-muted">Page
                            <select name="page_id" class="{{ $field }} h-9 font-normal text-ink" required>
                                @foreach ($pages as $page)
                                    <option value="{{ $page->page_id }}" @selected(old('page_id') === $page->page_id)>{{ $page->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="flex flex-col gap-1 text-xs font-semibold text-muted">Day 1
                            <input type="date" name="starts_on" value="{{ old('starts_on', $today->toDateString()) }}" min="{{ $today->toDateString() }}" class="{{ $field }} h-9 font-normal text-ink" required>
                        </label>
                        <label class="flex flex-col gap-1 text-xs font-semibold text-muted">Days
                            <input type="number" name="days" value="{{ old('days', 7) }}" min="1" max="30" class="{{ $field }} h-9 w-20 font-normal text-ink" required>
                        </label>
                        <label class="flex flex-col gap-1 text-xs font-semibold text-muted">Stop at complaints
                            <input type="number" name="complaint_limit" value="{{ old('complaint_limit', 2) }}" min="1" max="20" class="{{ $field }} h-9 w-24 font-normal text-ink" required>
                        </label>
                        <button type="submit" class="h-9 rounded-lg bg-[#ffc21a] px-3 text-sm font-bold text-ink hover:bg-[#ffd95c]">Start trial</button>
                        <p class="basis-full text-xs text-muted">Days 1–2 run as Drafts only (set in Settings → Pages); switch to Live when Review drafts is at {{ $goal }}% right.</p>
                    </form>
                @else
                    <p class="border-t border-line px-4 py-3 text-sm text-muted">No trial yet. A CRA Supervisor or Team Lead starts one.</p>
                @endif
            </details>
        @endif

        @if ($trial)
            <nav class="flex gap-1" aria-label="Trial">
                @foreach (['today' => 'Today', 'review' => 'Review drafts'] as $key => $label)
                    <a href="{{ route('pancake-chats.trial.index', ['trial' => $trial->id] + ($key === 'review' ? ['tab' => 'review'] : [])) }}" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                       class="inbox-tab flex h-9 items-center gap-1.5 rounded-lg px-3 text-sm font-semibold text-muted hover:bg-white aria-selected:bg-ink aria-selected:text-white">
                        {{ $label }} @if ($key === 'review' && $marks['todo']) <span class="rounded-md bg-[#ffc21a] px-1.5 text-[0.6875rem] font-bold text-ink">{{ $marks['todo'] }}</span> @endif
                    </a>
                @endforeach
            </nav>

            @if ($tab === 'today')
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach ([
                        ['AI replies today', $figures['replies'], 'of '.$dailyLimit.' a day'],
                        ['Handed to CRA', $figures['handed'], 'questions, complaints'],
                        ['Orders the AI took', $figures['orders'], 'went to Ready to order'],
                        ['Facebook warnings', $figures['warnings'], 'any one stops the AI'],
                    ] as [$label, $value, $note])
                        <div class="rounded-2xl border border-line bg-white px-4 py-3">
                            <p class="text-xs font-semibold text-muted">{{ $label }}</p>
                            <p class="mt-1 font-display text-2xl font-bold tabular-nums {{ $label === 'Facebook warnings' && $value ? 'text-[#dc2626]' : '' }}">{{ number_format($value) }}</p>
                            <p class="text-xs text-muted">{{ $note }}</p>
                        </div>
                    @endforeach
                </div>

                <section class="rounded-2xl border border-line bg-white">
                    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
                        <h2 class="font-semibold">Today's checks</h2>
                        <span class="text-xs text-muted">{{ $check ? 'Checked '.$check->updated_at->timezone($tz)->format('g:i A').' by '.($check->checker?->displayName() ?? 'someone') : 'Not checked yet today' }}</span>
                    </div>
                    @if ($canManage && $status === 'running')
                        <form method="POST" action="{{ route('pancake-chats.trial.checks', $trial) }}" class="flex flex-col">
                            @csrf
                            @foreach (\App\Models\PancakeAiTrialCheck::ITEMS as $key => $label)
                                @php($saved = $check?->results[$key] ?? null)
                                <div class="flex flex-wrap items-center gap-3 border-t border-[#f1f1ef] px-4 py-2.5 first:border-t-0">
                                    <span class="min-w-56 flex-1 text-sm">{{ $label }}@if (in_array($key, \App\Models\PancakeAiTrialCheck::FACEBOOK_ITEMS, true)) <span class="text-xs text-muted">· a problem turns the AI off</span>@endif</span>
                                    <div class="flex overflow-hidden rounded-lg border border-line text-xs font-semibold" role="radiogroup" aria-label="{{ $label }}">
                                        @foreach (['ok' => 'OK', 'problem' => 'Problem'] as $value => $text)
                                            <label class="cursor-pointer">
                                                <input type="radio" name="results[{{ $key }}]" value="{{ $value }}" class="peer sr-only" @checked(old("results.$key", $saved === null ? null : ($saved['ok'] ? 'ok' : 'problem')) === $value) required>
                                                <span class="block px-3 py-1.5 peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500 {{ $value === 'ok' ? 'peer-checked:bg-teal-700 peer-checked:text-white' : 'peer-checked:bg-[#dc2626] peer-checked:text-white' }}">{{ $text }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    <input name="notes[{{ $key }}]" value="{{ old("notes.$key", $saved['note'] ?? '') }}" placeholder="{{ $key === 'tinytask' ? 'e.g. 120 sent at 8:30 AM' : 'Note (optional)' }}" aria-label="Note for {{ $label }}" class="{{ $field }} h-8 w-full sm:w-64">
                                </div>
                            @endforeach
                            <div class="flex flex-wrap items-center gap-3 border-t border-[#f1f1ef] px-4 py-2.5">
                                <label for="complaints" class="min-w-56 flex-1 text-sm">Complaints about the AI <span class="text-xs text-muted">· stop at {{ $trial->complaint_limit }}</span></label>
                                <input id="complaints" type="number" name="complaints" min="0" value="{{ old('complaints', $check?->complaints ?? 0) }}" class="{{ $field }} h-8 w-24" required>
                            </div>
                            <div class="border-t border-line px-4 py-3"><button type="submit" class="h-9 rounded-lg bg-ink px-3 text-sm font-semibold text-white hover:bg-black">Save today's checks</button></div>
                        </form>
                    @elseif ($check)
                        <ul class="flex flex-col gap-2 px-4 py-3 text-sm">
                            @foreach (\App\Models\PancakeAiTrialCheck::ITEMS as $key => $label)
                                @php($ok = $check->results[$key]['ok'] ?? true)
                                <li class="flex items-center gap-2.5">
                                    <span class="grid size-5 place-items-center rounded-md text-xs font-bold {{ $ok ? 'bg-teal/15 text-teal-700' : 'bg-[#fee2e2] text-[#b91c1c]' }}">{{ $ok ? '✓' : '!' }}</span>
                                    {{ $label }}@if ($check->results[$key]['note'] ?? null) <span class="text-muted">· {{ $check->results[$key]['note'] }}</span>@endif
                                </li>
                            @endforeach
                            <li class="flex items-center gap-2.5">
                                <span class="grid size-5 place-items-center rounded-md text-xs font-bold {{ $check->complaints ? 'bg-[#ffedd5] text-[#9a3412]' : 'bg-teal/15 text-teal-700' }}">{{ $check->complaints ? '!' : '✓' }}</span>
                                Complaints about the AI: {{ $check->complaints }} (stop at {{ $trial->complaint_limit }})
                            </li>
                        </ul>
                    @else
                        <p class="px-4 py-6 text-center text-sm text-muted">{{ $status === 'running' ? 'A supervisor ticks these each morning.' : 'Checks are only for the days the trial runs.' }}</p>
                    @endif
                </section>
            @else
                @php($reviewed = $marks['right'] + $marks['wrong'])
                @php($percent = $reviewed ? (int) floor($marks['right'] * 100 / $reviewed) : null)
                <div class="flex flex-wrap items-center gap-3">
                    <nav class="flex gap-1" aria-label="Drafts">
                        @foreach (['todo' => 'To review', 'right' => 'Right', 'wrong' => 'Wrong'] as $key => $label)
                            <a href="{{ route('pancake-chats.trial.index', ['trial' => $trial->id, 'tab' => 'review'] + ($key === 'todo' ? [] : ['f' => $key])) }}" aria-selected="{{ $filter === $key ? 'true' : 'false' }}"
                               class="inbox-tab flex h-8 items-center gap-1.5 rounded-lg border border-line bg-white px-2.5 text-xs font-semibold aria-selected:bg-ink aria-selected:text-white">
                                {{ $label }} <span class="tabular-nums opacity-70">{{ $marks[$key] }}</span>
                            </a>
                        @endforeach
                    </nav>
                    <p class="text-sm">
                        @if ($percent === null)
                            <span class="text-muted">Nothing reviewed yet · goal {{ $goal }}% right before going live</span>
                        @else
                            <b>{{ $marks['right'] }} of {{ $reviewed }} right ({{ $percent }}%)</b> · goal {{ $goal }}% before going live ·
                            <b class="{{ $percent >= $goal ? 'text-teal-700' : 'text-[#b91c1c]' }}">{{ $percent >= $goal ? 'on track' : 'below goal' }}</b>
                        @endif
                        @if ($marks['todo']) · {{ $marks['todo'] }} left to review @endif
                    </p>
                </div>

                <div class="flex flex-col gap-3">
                    @forelse ($drafts as $draft)
                        <article class="rounded-2xl border border-line bg-white p-4" id="draft-{{ $draft->id }}">
                            <p class="mb-2 flex items-center gap-2 font-semibold">
                                {{ $draft->customer_name ?: 'Customer' }}
                                @if ($draft->mark === 'right') <span class="rounded-md bg-teal/15 px-1.5 py-0.5 text-[0.6875rem] font-bold text-teal-700">✓ Right</span> @endif
                                @if ($draft->mark === 'wrong') <span class="rounded-md bg-[#fee2e2] px-1.5 py-0.5 text-[0.6875rem] font-bold text-[#b91c1c]">Wrong</span> @endif
                                <span class="ml-auto text-xs font-normal text-muted">{{ $draft->created_at->timezone($tz)->format('M j, g:i A') }}</span>
                            </p>
                            <div class="grid gap-3 lg:grid-cols-2">
                                <p class="rounded-xl bg-ink px-3 py-2.5 text-sm whitespace-pre-line text-white">{{ $draft->customer_message }}</p>
                                <div>
                                    <p class="mb-1 flex items-center gap-2 text-xs text-muted">AI would send @if ($draft->shortcut)<code class="rounded bg-[#f1f1ef] px-1.5 py-0.5 font-mono text-[0.6875rem] font-bold text-ink">/{{ $draft->shortcut }}</code>@endif</p>
                                    <p class="rounded-xl border border-[#ddd6fe] bg-[#f6f3ff] px-3 py-2.5 text-sm whitespace-pre-line text-[#3b0764]">{{ $draft->actionLabel() ?? $draft->draft }}</p>
                                </div>
                            </div>
                            <div class="mt-3">
                                @if ($draft->mark === null)
                                    <div class="flex flex-wrap items-start gap-2">
                                        <form method="POST" action="{{ route('pancake-chats.drafts.right', $draft) }}">
                                            @csrf
                                            <button type="submit" class="h-8 rounded-lg border border-teal/50 bg-teal/10 px-3 text-xs font-bold text-teal-700 hover:bg-teal/20">✓ Right</button>
                                        </form>
                                        <details class="group">
                                            <summary class="flex h-8 cursor-pointer list-none items-center rounded-lg border border-line px-3 text-xs font-bold hover:bg-[#f6f6f5]">✕ Wrong</summary>
                                            <form method="POST" action="{{ route('pancake-chats.drafts.wrong', $draft) }}" class="mt-2 flex max-w-xl flex-col gap-2 rounded-xl bg-[#fafaf9] p-3">
                                                @csrf
                                                <p class="text-xs font-semibold text-muted">What was wrong?</p>
                                                <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                                                    @foreach (\App\Models\PancakeAiDraft::WRONG_REASONS as $reason)
                                                        <label class="flex items-center gap-1.5"><input type="radio" name="reason" value="{{ $reason }}" required @checked($loop->first)> {{ $reason }}</label>
                                                    @endforeach
                                                </div>
                                                <input name="should_have" placeholder="What should the AI have done?" class="{{ $field }} h-9" required>
                                                <input name="note" placeholder="Note (optional)" class="{{ $field }} h-9">
                                                <div><button type="submit" class="h-8 rounded-lg bg-ink px-3 text-xs font-semibold text-white hover:bg-black">Save as wrong</button></div>
                                            </form>
                                        </details>
                                    </div>
                                @else
                                    <div class="flex flex-wrap items-start gap-2 rounded-xl px-3 py-2 text-sm {{ $draft->mark === 'right' ? 'bg-teal/10' : 'bg-[#fff1f0]' }}">
                                        <div class="min-w-0 flex-1">
                                            @if ($draft->mark === 'right')
                                                Marked right · {{ $draft->marker?->displayName() ?? 'someone' }}. Counts toward the {{ $goal }}% goal.
                                            @else
                                                <b>Wrong · {{ $draft->reason }}</b><br>Should have: {{ $draft->should_have }}
                                                @if ($draft->note)<br><span class="text-muted">“{{ $draft->note }}”</span>@endif
                                                <br><span class="text-xs text-muted">{{ $draft->marker?->displayName() ?? 'someone' }} · for the supervisor to fix the shortcut's "when" note before going live</span>
                                            @endif
                                        </div>
                                        @if ($draft->marked_by === auth()->id() || $canManage)
                                            <form method="POST" action="{{ route('pancake-chats.drafts.undo', $draft) }}">
                                                @csrf
                                                <button type="submit" class="text-xs font-semibold underline">Undo</button>
                                            </form>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </article>
                    @empty
                        <p class="rounded-2xl border border-line bg-white px-4 py-10 text-center text-sm text-muted">
                            {{ $filter === 'todo' ? 'Nothing to review. Drafts show here while the page is on Drafts only, once the AI agent is connected.' : 'None yet.' }}
                        </p>
                    @endforelse
                </div>
            @endif
        @endif
    </div>
</x-layouts.pancake>
