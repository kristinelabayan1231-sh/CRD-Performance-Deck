{{-- The Exclusive Lead Tracker's header, the same on every one of its screens: the title (Settings and My schedule on
     the right), the tabs under it (Leads and goals · Conversations · Opted out · Ready to order · Orders Confirmed · AI Performance), then the open tab's sub-tabs with the
     CRA picker. Pass $headerCra (the exclusive CRA shown), $tab ('leads' | 'conversations' | 'optedout' | 'ready' | 'confirmed' | 'ai' | 'none') and $sub ('day' | 'month' |
     'texts' | 'replies' | 'followups' | 'noresponse' | 'reasons' | 'simulation' | 'stop' | 'asked' | null); on the tracker page also $goalView and $readOnly, on
     Conversations $counts (reply, follow_ups, no_response), on Opted out $optedOutCounts (all, stop, asked). $headerCra is null for All CRAs;
     pass $allCras on pages that can show every CRA at once. --}}
@php
    $headerUser = auth()->user();
    $headerCra ??= null;
    $sub ??= null;
    $onTracker = request()->routeIs('exclusive-leads.index');
    $viewAllTexts = $headerUser->can('sms_reminders.view_all');
    $craQuery = $headerCra && ! $headerCra->is($headerUser) ? ['cra' => $headerCra->id] : [];
    $canSms = $headerUser->can('sms_reminders.view') && ! ($readOnly ?? false)
        && (! $headerCra || $headerCra->is($headerUser) || $viewAllTexts);
    $toAnswer = $canSms ? ($counts['reply'] ?? app(\App\Services\SmsConversations::class)->toAnswerCount(! $viewAllTexts ? $headerUser->id : $headerCra?->id)) : 0;

    $tabs = [
        ['Leads and goals', route('exclusive-leads.index', $craQuery), $tab === 'leads', null, 'M12 3l2.7 5.6 6.1.8-4.5 4.2 1.1 6.1L12 16.8l-5.4 2.9 1.1-6.1-4.5-4.2 6.1-.8z'],
    ];
    if ($canSms) {
        $tabs[] = ['Conversations', route('sms-reminders.conversations.index', $craQuery), $tab === 'conversations', $toAnswer, 'M4 5h16v11H9l-5 4z'];
        $optedOutCounts ??= app(\App\Services\SmsConversations::class)->optedOutCounts(! $viewAllTexts ? $headerUser->id : $headerCra?->id);
        $tabs[] = ['Opted out', route('sms-reminders.opted-out.index', $craQuery), $tab === 'optedout', $optedOutCounts['all'], 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18M5.6 5.6l12.8 12.8'];
        $readyCount = $counts['ready'] ?? app(\App\Services\SmsConversations::class)->readyCount(! $viewAllTexts ? $headerUser->id : $headerCra?->id);
        $tabs[] = ['Ready to order', route('sms-reminders.ready.index', $craQuery), $tab === 'ready', $readyCount, 'M6 6h15l-1.5 9h-12zM6 6 5 3H2'];
        // Orders from our texts this month (kept 10 minutes).
        $tabs[] = ['Orders Confirmed', route('sms-reminders.orders-confirmed.index', $craQuery), $tab === 'confirmed', app(\App\Services\SmsOrdersFromTexts::class)->monthCount(! $viewAllTexts ? $headerUser->id : $headerCra?->id), 'M5 12l4 4L19 6'];
        $tabs[] = ['AI Performance', route('sms-reminders.ai-performance.index', $craQuery), $tab === 'ai', null, 'M12 3v3M12 18v3M3 12h3M18 12h3M6 6l2 2M16 16l2 2M6 18l2-2M16 8l2-2M9 12a3 3 0 1 0 6 0a3 3 0 1 0-6 0'];
    }

    // [label, href (null = a Day / Month switch on the tracker page), active, count]
    $subs = match ($tab) {
        'leads' => array_values(array_filter([
            ['Day', $onTracker ? null : route('exclusive-leads.index', $craQuery), $sub === 'day', null, 'day'],
            ['Month', $onTracker ? null : route('exclusive-leads.index', [...$craQuery, 'goals' => 'month']), $sub === 'month', null, 'month'],
            $canSms ? ['Texts', route('sms-reminders.index', $craQuery), $sub === 'texts', null, null] : null,
            $headerCra?->is($headerUser) && $headerUser->can('segmentation.view') ? ['Weekly Segmentation', route('segmentation.weekly'), false, null, null] : null,
        ])),
        'conversations' => array_values(array_filter([
            ['Replies', route('sms-reminders.conversations.index', $craQuery), $sub === 'replies', $counts['reply'] ?? null, null],
            ['Follow-ups', route('sms-reminders.follow-ups.index', $craQuery), $sub === 'followups', $counts['follow_ups'] ?? null, null],
            ['No response', route('sms-reminders.no-response', $craQuery), $sub === 'noresponse', $counts['no_response'] ?? null, null],
            ['Reasons', route('sms-reminders.reasons.index', $craQuery), $sub === 'reasons', null, null],
            // A made-up chat with the AI follow-up agent, for super admins and CRA supervisors.
            $headerUser->canSimulateAi() ? ['Simulation', route('sms-reminders.simulation.index', $craQuery), $sub === 'simulation', null, null] : null,
        ])),
        'optedout' => [
            ['All', route('sms-reminders.opted-out.index', $craQuery), $sub === null, $optedOutCounts['all'] ?? null, null],
            ['Replied STOP', route('sms-reminders.opted-out.index', [...$craQuery, 'how' => 'stop']), $sub === 'stop', $optedOutCounts['stop'] ?? null, null],
            ['Asked their CRA', route('sms-reminders.opted-out.index', [...$craQuery, 'how' => 'asked']), $sub === 'asked', $optedOutCounts['asked'] ?? null, null],
        ],
        default => [],
    };

    // The CRA picker: every exclusive CRA on the tracker; on the texting pages only for those who see every CRA's texts,
    // with All CRAs on the pages that show every CRA at once ($allCras), and a CRA picked who isn't exclusive kept in it.
    $allCras = ($allCras ?? false) || ($viewAllTexts && ! $headerCra);
    $pickerCras = $headerCra && $tab === 'leads' && $onTracker || $viewAllTexts ? app(\App\Services\ExclusiveLeads::class)->cras() : collect();
    if ($headerCra && $pickerCras->isNotEmpty() && ! $pickerCras->contains($headerCra)) {
        $pickerCras = $pickerCras->push($headerCra);
    }
    // A CRA opens Settings for their own buddy accounts too.
    $canOpenSettings = $headerUser->can('exclusive_leads.manage') || $headerUser->can('exclusive_leads.limits') || $canSms
        || ($headerUser->is_active && $headerUser->role?->slug === \App\Models\Role::CRA && $headerUser->can('exclusive_leads.view'));
@endphp
<header class="mb-3 flex shrink-0 flex-col gap-3">
    <div class="flex items-center gap-3">
        <h1 class="font-display text-[1.75rem] leading-tight font-extrabold tracking-tight">Exclusive Lead Tracker</h1>
        <div class="ml-auto flex items-center gap-1.5">
            @if ($headerUser->role?->slug === \App\Models\Role::CRA)
                {{-- Opens the on-duty pop-up: log in for today, and the calendar to set days off ahead --}}
                <button type="button" data-schedule-open title="My schedule" aria-label="My schedule" class="grid size-10 place-items-center rounded-full border border-line bg-white text-ink transition hover:border-ink">
                    <svg class="size-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>
                </button>
            @endif
            @if ($canOpenSettings && $headerCra)
                @php($settingsIcon = '<svg class="size-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/></svg>')
                @if ($onTracker)
                    <button type="button" data-settings-open aria-haspopup="dialog" class="flex h-10 items-center gap-2 rounded-full border border-line bg-white px-4 text-sm font-semibold text-ink transition hover:border-ink">{!! $settingsIcon !!} Settings</button>
                @else
                    <a href="{{ route('exclusive-leads.index', [...$craQuery, 'settings' => 1]) }}" class="flex h-10 items-center gap-2 rounded-full border border-line bg-white px-4 text-sm font-semibold text-ink transition hover:border-ink">{!! $settingsIcon !!} Settings</a>
                @endif
            @endif
        </div>
    </div>

    {{-- The tabs, right under the title: the four used every day, Opted out and AI Performance under More --}}
    @php([$moreTabs, $mainTabs] = collect($tabs)->partition(fn (array $tab) => in_array($tab[0], ['Opted out', 'AI Performance'], true)))
    @php($moreActive = $moreTabs->first(fn (array $tab) => $tab[2]))
    <nav class="flex flex-wrap items-center self-start rounded-full border border-line bg-white p-1" aria-label="Tracker sections">
        @foreach ($mainTabs as [$label, $href, $active, $badge, $icon])
            <a href="{{ $href }}" @if ($active) aria-current="page" @endif
               @class(['flex h-9 items-center gap-2 rounded-full px-4 text-sm font-semibold whitespace-nowrap transition-colors',
                   'bg-ink text-white' => $active, 'text-ink hover:bg-canvas' => ! $active])>
                {{ $label }}
                @if ($badge)
                    <span title="{{ match ($label) { 'Ready to order' => 'Customers waiting for their order', 'Opted out' => 'Customers who get no texts', 'Orders Confirmed' => 'Orders from our texts this month', default => 'Replies to answer' } }}" @class(['grid min-w-5 place-items-center rounded-full px-1.5 text-xs font-bold tabular-nums',
                        'bg-coral-700 text-white' => $label === 'Conversations', 'bg-brand-500 text-ink' => $label === 'Ready to order',
                        'bg-[#ececea] text-ink' => $label === 'Opted out', 'bg-[#16a34a] text-white' => $label === 'Orders Confirmed'])>{{ number_format($badge) }}</span>
                @endif
            </a>
        @endforeach
        @if ($moreTabs->isNotEmpty())
            <details class="relative" data-more-tabs>
                <summary @class(['flex h-9 cursor-pointer list-none items-center gap-1.5 rounded-full px-4 text-sm font-semibold whitespace-nowrap transition-colors [&::-webkit-details-marker]:hidden',
                    'bg-ink text-white' => $moreActive, 'text-ink hover:bg-canvas' => ! $moreActive])>
                    {{ $moreActive[0] ?? 'More' }}
                    <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6"/></svg>
                </summary>
                <div class="absolute left-0 z-40 mt-2 grid w-56 gap-0.5 rounded-2xl border border-line bg-white p-1.5 shadow-xl">
                    @foreach ($moreTabs as [$label, $href, $active, $badge, $icon])
                        <a href="{{ $href }}" @if ($active) aria-current="page" @endif
                           @class(['flex h-10 items-center gap-2.5 rounded-xl px-3 text-sm font-semibold', 'bg-canvas' => $active, 'hover:bg-canvas' => ! $active])>
                            <svg class="size-4 text-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icon }}"/></svg>
                            {{ $label }}
                            @if ($badge)
                                <span class="ml-auto rounded-full bg-[#ececea] px-1.5 text-xs font-bold tabular-nums">{{ number_format($badge) }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            </details>
        @endif
    </nav>

    {{-- The open tab's sub-tabs, and the CRA picker always on the right --}}
    <div class="flex flex-wrap items-end gap-x-3 gap-y-2 border-b border-line">
        <nav class="-mb-px flex flex-wrap gap-1" aria-label="Views">
            @foreach ($subs as [$label, $href, $active, $count, $goal])
                @php($subClass = 'flex h-10 items-center gap-1.5 border-b-[3px] px-3 text-sm font-semibold whitespace-nowrap transition-colors')
                @if ($href === null)
                    <button type="button" data-goal-view="{{ $goal }}" aria-pressed="{{ ($goalView ?? 'day') === $goal ? 'true' : 'false' }}"
                            class="{{ $subClass }} border-transparent text-muted hover:text-ink aria-pressed:border-brand-500 aria-pressed:text-ink">{{ $label }}</button>
                @else
                    <a href="{{ $href }}" @if ($active) aria-current="page" @endif
                       @class([$subClass, 'border-brand-500 text-ink' => $active, 'border-transparent text-muted hover:text-ink' => ! $active])>
                        {{ $label }}@if ($count !== null)<span class="font-medium text-muted tabular-nums">· {{ number_format($count) }}</span>@endif
                    </a>
                @endif
            @endforeach
        </nav>
        @if ($headerCra || $pickerCras->isNotEmpty())
            <label @class(['mb-1.5 ml-auto flex h-9 items-center gap-2 rounded-lg border border-line bg-white pr-2', 'pl-1.5' => $headerCra, 'pl-3' => ! $headerCra])>
                @if ($headerCra)<x-avatar :user="$headerCra" class="size-6 text-[0.625rem]" />@endif
                <span class="text-xs text-muted">CRA</span>
                @if ($pickerCras->count() > 1 || $allCras)
                    <select aria-label="CRA" onchange="window.location = this.value" class="border-0 bg-transparent py-0 pr-7 pl-0 text-sm font-semibold text-ink focus:ring-0">
                        @if ($allCras)
                            <option value="{{ request()->fullUrlWithQuery(['cra' => '', 'page' => null, 'processed_page' => null, 'phone' => null]) }}" @selected(! $headerCra)>All CRAs</option>
                        @endif
                        @foreach ($pickerCras as $pickerCra)
                            <option value="{{ request()->fullUrlWithQuery(['cra' => $pickerCra->id, 'page' => null, 'processed_page' => null, 'phone' => null]) }}" @selected($pickerCra->is($headerCra))>{{ $pickerCra->displayName() }}{{ $pickerCra->is($headerUser) ? ' (you)' : '' }}</option>
                        @endforeach
                    </select>
                @else
                    <span class="pr-1 text-sm font-semibold whitespace-nowrap">{{ $headerCra->displayName() }}</span>
                @endif
            </label>
        @endif
    </div>
</header>
