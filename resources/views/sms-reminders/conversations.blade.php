@php
    use App\Models\SmsReply;

    $control = 'h-9 rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $tz = config('segmentation.timezone');
    $query = fn (array $extra) => array_filter([...request()->only(['cra', 'show', 'group', 'filter', 'day', 'q']), ...$extra], fn ($value) => $value !== null && $value !== '');
    $replyGroups = \App\Services\SmsConversations::GROUPS;
    $group ??= null;
    $groupCounts ??= [];
@endphp

<x-dynamic-component :component="request()->boolean('embed') ? 'layouts.bare' : 'layouts.app'" title="SMS Conversations">
    <div @class(['rect-buttons space-y-4', 'p-5' => request()->boolean('embed')])>
        {{-- The Exclusive Lead Tracker's own header for an exclusive CRA's texts; nothing inside its Settings (embed) --}}
        @php($exclusiveHeaderCra = ($onExclusiveTracker = \App\Support\SmsSettings::onExclusiveTracker(auth()->user())) ? \App\Support\SmsSettings::shownCra(auth()->user()) : null)
        @if (request()->boolean('embed'))
        @elseif ($onExclusiveTracker)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'conversations', 'sub' => $box === 'follow-ups' ? 'followups' : ($box === 'no-response' ? 'noresponse' : 'replies'), 'counts' => $counts])
        @else
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-xl font-semibold">Segmentation Tracker <span class="text-sm font-normal text-muted">· SMS Conversations</span></h1>
                <p class="text-sm text-muted">Answer replies, and see the follow-ups still to go and who never responded.</p>
            </div>
        </header>
        @include('segmentation._tabs', ['openReplies' => $counts['reply']])
        @endif

        @if ($onExclusiveTracker && ! request()->boolean('embed'))
            {{-- The tracker's toolbar (Replies: the day and search) and texts strip, as on its other screens --}}
            @if ($box === 'replies')
                @include('exclusive-leads._toolbar', ['bar' => [
                    'action' => route('sms-reminders.conversations.index'), 'dayParam' => 'day', 'day' => $listDay, 'today' => now($tz)->startOfDay()->toImmutable(),
                    'min' => now($tz)->subDays(\App\Services\SmsConversations::DAYS)->startOfDay()->toImmutable(), 'dayLabel' => $listDay ? null : 'All days',
                    'searchName' => 'q', 'search' => request('q'), 'placeholder' => 'Search name or number',
                    'hidden' => ['cra' => request('cra'), 'filter' => request('filter'), 'day' => $listDay && ! $isToday ? $day->toDateString() : null],
                ]])
            @endif
            @php($strip = $exclusiveHeaderCra ? \App\Support\SmsTextsStrip::for(auth()->user(), $exclusiveHeaderCra, $box === 'replies' && $listDay ? $listDay->toImmutable() : \App\Support\WorkingDate::realToday()) : null)
            @if ($strip)
                @include('exclusive-leads._texts-strip')
            @endif
        @endif
        @include('sms-reminders._waiting', ['clocks' => $clocks ?? collect()])

        @if (session('status'))
            <div role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-3 text-sm text-teal-700">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral-300 bg-coral-50 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        <div data-keep-scroll class="grid rounded-xl border border-line bg-white shadow-sm lg:grid-cols-[24rem_1fr]">
            {{-- Customers --}}
            <section aria-label="Customers" class="min-w-0 border-b border-line lg:border-r lg:border-b-0">
                {{-- On the Exclusive Lead Tracker the lists and the CRA are in its header --}}
                @unless ($onExclusiveTracker)
                <div class="grid gap-2 border-b border-line p-3">
                    <nav @class(['grid gap-1.5', 'grid-cols-3' => ! auth()->user()->canSimulateAi(), 'grid-cols-2' => auth()->user()->canSimulateAi()]) aria-label="Lists">
                        @foreach (['replies' => ['Replies', 'sms-reminders.conversations.index', $counts['reply']], 'follow-ups' => ['Follow-ups', 'sms-reminders.follow-ups.index', $counts['follow_ups']], 'no-response' => ['No response', 'sms-reminders.no-response', $counts['no_response']]] as $key => [$name, $route, $count])
                            <a href="{{ route($route, array_filter(['cra' => request('cra')])) }}" @if ($box === $key) aria-current="page" @endif
                               @class(['grid h-9 place-items-center rounded-lg border px-1 text-xs font-semibold tabular-nums', 'border-brand-500 bg-brand-50 text-brand-700' => $box === $key, 'border-line text-muted hover:border-brand-400 hover:text-brand-600' => $box !== $key])>{{ $name }} · {{ number_format($count) }}</a>
                        @endforeach
                        @if (auth()->user()->canSimulateAi())
                            <a href="{{ route('sms-reminders.simulation.index') }}" class="grid h-9 place-items-center rounded-lg border border-line px-1 text-xs font-semibold text-muted hover:border-brand-400 hover:text-brand-600">Simulation</a>
                        @endif
                    </nav>
                    @if ($box !== 'replies' && auth()->user()->can('sms_reminders.view_all'))
                        <form method="GET">
                            <select name="cra" onchange="this.form.submit()" aria-label="CRA" class="{{ $control }} w-full">
                                <option value="">All CRAs</option>
                                @foreach ($cras as $option)
                                    <option value="{{ $option->id }}" @selected($craId === $option->id)>{{ $option->displayName() }}</option>
                                @endforeach
                            </select>
                        </form>
                    @endif
                </div>
                @endunless
                @if ($box === 'follow-ups')
                    <div class="max-h-[44rem] overflow-y-auto">@include('sms-reminders._follow-ups')</div>
                @elseif ($box === 'no-response')
                    @include('sms-reminders._no-response')
                @else
                @if ($onExclusiveTracker)
                {{-- The day and search are in the toolbar above; the Show dropdown here --}}
                <form method="GET" action="{{ route('sms-reminders.conversations.index') }}" class="grid gap-2 border-b border-line p-3">
                    @foreach (['cra' => request('cra'), 'q' => request('q'), 'day' => $listDay && ! $isToday ? $day->toDateString() : null] as $name => $value)
                        @if (filled($value))<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
                    @endforeach
                    <label class="flex h-11 items-center gap-2 rounded-xl border border-[#d9d9d6] bg-white pr-1.5 pl-3.5 focus-within:border-brand-500 focus-within:ring-2 focus-within:ring-brand-200">
                        <span class="text-xs font-bold text-muted">Show</span>
                        <select name="filter" onchange="this.form.submit()" class="h-full min-w-0 flex-1 cursor-pointer border-0 bg-transparent pl-1 text-sm font-semibold text-ink focus:ring-0">
                            <option value="" @selected($show === 'grouped' && ! $group)>All replies</option>
                            @foreach ($replyGroups as $value => [$name])
                                <option value="{{ $value }}" @selected($group === $value)>{{ $name }}@if ($show === 'grouped') · {{ $groupCounts[$value] ?? 0 }}@endif</option>
                            @endforeach
                            <option value="all" @selected($show === 'all')>All texted</option>
                        </select>
                    </label>
                    <p class="px-1 text-[0.6875rem] text-muted">
                        {{ ! $listDay ? 'Searching every day.' : $day->format('M j').' · latest first.' }}
                        @if ($show === 'grouped') The dot shows each customer's group.@endif
                    </p>
                </form>
                @else
                <form method="GET" action="{{ route('sms-reminders.conversations.index') }}" class="grid gap-2 border-b border-line p-3">
                    <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name or number" aria-label="Search conversations" class="{{ $control }}">
                    @can('sms_reminders.view_all')
                        <select name="cra" onchange="this.form.submit()" aria-label="CRA" class="{{ $control }}">
                            <option value="">All CRAs</option>
                            @foreach ($cras as $option)
                                <option value="{{ $option->id }}" @selected($craId === $option->id)>{{ $option->displayName() }}</option>
                            @endforeach
                        </select>
                    @endcan
                    {{-- One day at a time (today unless picked); the groups in one dropdown --}}
                    <div class="grid grid-cols-2 gap-2">
                        <label class="grid gap-1">
                            <span class="text-[0.6875rem] font-semibold text-muted">Date</span>
                            <input type="date" name="day" value="{{ $day->toDateString() }}" max="{{ now($tz)->toDateString() }}" min="{{ now($tz)->subDays(\App\Services\SmsConversations::DAYS)->toDateString() }}"
                                   onchange="this.form.submit()" class="{{ $control }} w-full">
                        </label>
                        <label class="grid gap-1">
                            <span class="text-[0.6875rem] font-semibold text-muted">Show</span>
                            <select name="filter" onchange="this.form.submit()" class="{{ $control }} w-full">
                                <option value="" @selected($show === 'grouped' && ! $group)>All replies</option>
                                @foreach ($replyGroups as $value => [$name])
                                    <option value="{{ $value }}" @selected($group === $value)>{{ $name }}@if ($show === 'grouped') · {{ $groupCounts[$value] ?? 0 }}@endif</option>
                                @endforeach
                                <option value="all" @selected($show === 'all')>All texted</option>
                            </select>
                        </label>
                    </div>
                    <p class="text-[0.6875rem] text-muted">
                        @if (! $listDay)
                            Searching every day.
                        @elseif ($isToday && $show === 'grouped')
                            Latest first. Replies still waiting from earlier days stay on today.
                        @else
                            {{ $day->format('M j') }} · latest first.
                        @endif
                        @if ($show === 'grouped') The dot shows each customer's group.@endif
                    </p>
                </form>
                @endif
                @if ($reorderedOnDay > 0)
                    {{-- Customers who reordered leave the list: they're in Orders Confirmed until their next restock text --}}
                    <a href="{{ route('sms-reminders.orders-confirmed.index', array_filter(['from' => $day->toDateString(), 'to' => $day->toDateString(), 'cra' => request('cra')])) }}"
                       class="flex items-center justify-between gap-2 border-b border-line bg-canvas px-4 py-2 text-xs text-muted hover:text-brand-600">
                        <span><b class="text-ink tabular-nums">{{ number_format($reorderedOnDay) }}</b> reordered {{ $isToday ? 'today' : 'on '.$day->format('M j') }} · now in Orders Confirmed</span>
                        <span aria-hidden="true">→</span>
                    </a>
                @endif
                @if ($threads->isEmpty())
                    <p class="px-4 py-10 text-center text-sm text-muted">{{ match ($show) { 'grouped' => $group ? 'Nobody in this group'.($listDay ? ' on '.$day->format('M j') : '').'.' : ($listDay ? 'No replies on '.$day->format('M j').'.' : 'No replies in the last '.\App\Services\SmsConversations::DAYS.' days.'), 'reply' => 'No replies waiting for an answer.', 'reorder' => 'Nobody is waiting for a reorder call.', 'ai' => 'The AI isn\'t in the middle of any chat.', default => $listDay ? 'No texts on '.$day->format('M j').'.' : 'No texts in the last '.\App\Services\SmsConversations::DAYS.' days.' } }}</p>
                @else
                    {{-- The tracker on today: the day's replies, then the replies still waiting from earlier days in their own group --}}
                    @php($splitWaiting = $onExclusiveTracker && $isToday && $listDay && $show === 'grouped')
                    @php([$earlierRows, $dayRows] = $splitWaiting
                        ? $threads->getCollection()->partition(fn (array $row) => $row['waiting_since'] && $row['waiting_since']->timezone($tz)->lt($day))->all()
                        : [collect(), $threads->getCollection()])
                    @php($listParts = array_filter([['day', $dayRows], $earlierRows->isNotEmpty() ? ['earlier', $earlierRows] : null]))
                    <div data-keep-scroll-list class="max-h-[36rem] overflow-y-auto">
                    @foreach ($listParts as [$part, $partRows])
                    @if ($onExclusiveTracker && $part === 'day')
                        <p class="flex items-center justify-between px-4 pt-3 pb-1 text-xs font-bold text-muted"><span>{{ $isToday ? 'Today · ' : '' }}{{ $day->format('D, M j') }}</span><span class="tabular-nums">{{ $partRows->count() }}</span></p>
                    @elseif ($part === 'earlier')
                        <p class="mt-2 flex items-center justify-between border-t border-dashed border-line px-4 pt-3 pb-1 text-xs font-bold text-ink"><span>Still waiting from earlier days</span><span class="tabular-nums">{{ $partRows->count() }}</span></p>
                    @endif
                    @if ($partRows->isEmpty())
                        <p class="px-4 py-3 text-xs text-muted">No replies yet today.</p>
                    @endif
                    <ul class="divide-y divide-line">
                        @foreach ($partRows as $row)
                            <li>
                                <a href="{{ route('sms-reminders.conversations.index', $query(['phone' => $row['phone_key'], 'page' => $threads->currentPage() > 1 ? $threads->currentPage() : null])) }}"
                                   @if ($row['phone_key'] === $phone) aria-current="true" @endif
                                   @class(['grid gap-1 px-4 py-3 hover:bg-brand-50/60', 'bg-brand-50' => $row['phone_key'] === $phone])>
                                    <span class="flex items-center justify-between gap-2">
                                        <span class="flex min-w-0 items-center gap-2 font-semibold">
                                            @if ($row['group'])
                                                <span title="{{ $replyGroups[$row['group']][0] }}" aria-label="{{ $replyGroups[$row['group']][0] }}" class="size-2 shrink-0 rounded-full {{ $replyGroups[$row['group']][1] }}"></span>
                                            @elseif ($row['open'])
                                                <span aria-label="Needs reply" class="size-2 shrink-0 rounded-full bg-brand-600"></span>
                                            @endif
                                            <span class="truncate">{{ $row['name'] ?: $row['number'] }}</span>
                                        </span>
                                        @if ($row['waiting_since'] && $part === 'earlier')
                                            <span class="shrink-0 text-xs text-muted">{{ $row['waiting_since']->timezone($tz)->format('M j') }}</span>
                                        @elseif ($row['waiting_since'] && isset($clocks[$row['phone_key']]))
                                            @include('sms-reminders._clock', ['minutes' => $clocks[$row['phone_key']]['minutes']])
                                        @elseif ($row['waiting_since'])
                                            <span class="shrink-0 text-xs font-bold text-coral-700">waiting {{ $row['waiting_since']->diffForHumans(now(), \Carbon\CarbonInterface::DIFF_ABSOLUTE, true) }}</span>
                                        @else
                                            <span class="shrink-0 text-xs text-muted">{{ $row['last_at']->timezone($tz)->isSameDay($day) ? $row['last_at']->timezone($tz)->format('g:i A') : $row['last_at']->timezone($tz)->format('M j') }}</span>
                                        @endif
                                    </span>
                                    <span class="truncate text-xs text-muted">{{ $row['last_text'] }}</span>
                                    @if ($part === 'earlier')
                                        <span class="text-xs font-bold text-coral-700">Waiting since {{ $row['waiting_since']->timezone($tz)->format('M j, g:i A') }}</span>
                                    @endif
                                    <span class="flex flex-wrap gap-1">
                                        @if ($row['ai'])
                                            <span class="rounded-full px-2 py-0.5 text-[0.6875rem] font-semibold {{ $row['ai'][1] }}">{{ $row['ai'][0] }}</span>
                                        @elseif ($row['kind'])
                                            <span class="rounded-full px-2 py-0.5 text-[0.6875rem] font-semibold {{ $row['kind']->kindClasses() }}">{{ $row['kind']->kindLabel() }}</span>
                                        @endif
                                        <span class="rounded-full bg-canvas px-2 py-0.5 text-[0.6875rem] text-muted">{{ $row['products'] }}</span>
                                    </span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    @endforeach
                    </div>
                    @if ($threads->hasPages())
                        <div class="border-t border-line px-3 py-2 text-xs">{{ $threads->links() }}</div>
                    @endif
                @endif
                @endif
            </section>

            {{-- Chat --}}
            @include('sms-reminders._chat', ['earlierUrl' => $phone ? request()->fullUrlWithQuery(['phone' => $phone, 'all' => 1]) : null])
        </div>
    </div>
</x-dynamic-component>
