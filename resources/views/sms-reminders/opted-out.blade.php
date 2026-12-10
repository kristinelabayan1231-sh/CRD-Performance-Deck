{{-- Exclusive Lead Tracker → Opted out: customers who get no texts (replied STOP, or asked their CRA), newest first; their chat with Allow texts again. --}}
@php
    $control = 'h-9 w-full rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $tz = config('segmentation.timezone');
    $query = fn (array $extra) => array_filter([...request()->only(['cra', 'how', 'q']), ...$extra], fn ($value) => $value !== null && $value !== '');
    $exclusiveHeaderCra = ($onExclusiveTracker = \App\Support\SmsSettings::onExclusiveTracker(auth()->user())) ? \App\Support\SmsSettings::shownCra(auth()->user()) : null;
    // The stop word they replied (HINTO, AYAW…), else STOP; their whole reply is in the chat.
    $stopWords = config('sms_reminders.stop_words');
    $badge = function (array $row) use ($stopWords): array {
        if ($row['how'] !== 'stop') {
            return ['Asked their CRA', 'bg-[#ececea] text-ink'];
        }
        $said = preg_split('/[^\p{L}]+/u', mb_strtoupper($row['reason']), -1, PREG_SPLIT_NO_EMPTY);

        return ['Replied '.(collect($said)->first(fn (string $word) => in_array($word, $stopWords, true)) ?? 'STOP'), 'bg-[#fde0e0] text-[#a3271f]'];
    };
@endphp

<x-layouts.app title="Opted out">
    <div class="space-y-4">
        @if ($onExclusiveTracker)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'optedout', 'sub' => $how, 'counts' => $counts, 'optedOutCounts' => $optedOutCounts])
        @else
            <header>
                <h1 class="text-xl font-semibold">Opted out</h1>
            </header>
        @endif

        @if (session('status'))
            <div role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-3 text-sm text-teal-700">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral-300 bg-coral-50 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        <div class="grid rounded-2xl border border-line bg-white shadow-sm lg:grid-cols-[22rem_minmax(0,1fr)]">
            {{-- Customers who opted out --}}
            <section aria-label="Customers who opted out" class="min-w-0 border-b border-line lg:border-r lg:border-b-0">
                <form method="GET" action="{{ route('sms-reminders.opted-out.index') }}" class="grid gap-2 border-b border-line p-3">
                    <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name or number" aria-label="Search name or number" class="{{ $control }}">
                    @foreach (['cra', 'how'] as $keep)
                        @if (request($keep))<input type="hidden" name="{{ $keep }}" value="{{ request($keep) }}">@endif
                    @endforeach
                    <p class="text-xs text-muted">They get no reminder texts. Calls still go on as usual. Newest first.</p>
                </form>
                @if ($rows->isEmpty())
                    <p class="px-4 py-10 text-center text-sm text-muted">{{ request('q') ? 'No one matches that search.' : 'Nobody has opted out.' }}</p>
                @else
                    <ul class="max-h-[40rem] divide-y divide-line overflow-y-auto">
                        @foreach ($rows as $row)
                            @php([$label, $classes] = $badge($row))
                            <li @class(['bg-[#fffbea]' => $row['phone_key'] === $phone])>
                                <a href="{{ route('sms-reminders.opted-out.index', $query(['phone' => $row['phone_key'], 'page' => $rows->currentPage() > 1 ? $rows->currentPage() : null])) }}"
                                   @if ($row['phone_key'] === $phone) aria-current="true" @endif
                                   class="flex gap-2.5 px-3.5 py-3 hover:bg-brand-50/60">
                                    <span class="grid size-8.5 shrink-0 place-items-center rounded-full border border-brand-500 bg-white text-[0.6875rem] font-bold">{{ \Illuminate\Support\Str::of($row['name'] ?: '?')->explode(' ')->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->join('') }}</span>
                                    <span class="grid min-w-0 flex-1 gap-1">
                                        <span class="flex justify-between gap-2"><strong class="truncate text-sm">{{ $row['name'] ?: $row['number'] }}</strong>
                                            <span class="shrink-0 text-[0.6875rem] text-muted">{{ $row['at']->timezone($tz)->format('M j') }}</span></span>
                                        <span class="flex flex-wrap items-center gap-1.5 text-[0.6875rem] text-muted">
                                            <span class="rounded-full px-2 py-px font-bold {{ $classes }}">{{ $label }}</span>
                                            <span class="truncate">{{ $row['products'] }}</span>
                                        </span>
                                    </span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    @if ($rows->hasPages())
                        <div class="border-t border-line px-3 py-2 text-xs">{{ $rows->links() }}</div>
                    @endif
                @endif
            </section>

            {{-- Their chat, with Call and Allow texts again --}}
            <div class="min-w-0">
                @include('sms-reminders._chat', [
                    'earlierUrl' => $phone ? request()->fullUrlWithQuery(['phone' => $phone, 'all' => 1]) : null,
                    'allowButton' => true,
                    'optOutFacts' => $selected ? array_filter([
                        'How' => ($selected['how'] === 'stop' ? $badge($selected)[0] : 'Asked their CRA').' on '.$selected['at']->timezone($tz)->format('M j'),
                        'Last texted' => $selected['last_texted']?->timezone($tz)->format('M j') ?? 'Not texted',
                    ]) : null,
                ])
            </div>
        </div>
    </div>
</x-layouts.app>
