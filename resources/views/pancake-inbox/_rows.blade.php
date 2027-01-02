{{-- Pancake Chats → Inbox list: newest first; unread (not yet opened in Pancake) in bold with a gold dot. --}}
@php
    $tz = config('segmentation.timezone');
    $when = function (?\Carbon\CarbonImmutable $at) use ($tz) {
        if (! $at) {
            return '';
        }
        $local = $at->timezone($tz);

        return match (true) {
            $local->isToday() => $local->format('g:i A'),
            $local->greaterThan(now($tz)->subDays(6)->startOfDay()) => $local->format('D'),
            default => $local->format('M j'),
        };
    };
@endphp
<div hidden data-unread-count="{{ $unread }}"></div>
@if ($filters['tab'] === 'ai')
    <p class="px-6 py-10 text-center text-sm text-muted">The AI agent doesn't answer Pancake chats yet. Chats it handles will show here once it's on.</p>
@elseif ($filters['tab'] === 'ready')
    <p class="px-6 py-10 text-center text-sm text-muted">Customers who reply YES to the order request in Pancake will wait here once the AI is on.</p>
@elseif ($rows->isEmpty())
    <p class="px-6 py-10 text-center text-sm text-muted">{{ filled($filters['q']) || $filters['page'] || $filters['unread'] || $filters['customer'] ? 'No chats match.' : 'No chats yet. They come in from Pancake while this page is open.' }}</p>
@else
    @foreach ($rows as $row)
        @php($unreadRow = $row->isUnread())
        {{-- Unread chats come first under their own heading, then the read ones --}}
        @if ($loop->first && $unreadRow)
            <p class="sticky top-0 z-10 bg-[#fff4cc] px-3 py-1.5 text-[0.6875rem] font-bold tracking-wide text-[#5c4100] uppercase">Unread · {{ $unread }}</p>
        @endif
        @if (! $unreadRow && ($loop->first || $rows[$loop->index - 1]->isUnread()))
            <p class="sticky top-0 z-10 bg-[#f6f6f5] px-3 py-1.5 text-[0.6875rem] font-bold tracking-wide text-[#5c5c57] uppercase">Read</p>
        @endif
        @php($initials = collect(preg_split('/\s+/', trim((string) $row->customer_name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->join('') ?: '?')
        <button type="button" data-row="{{ $row->id }}" data-chat-url="{{ route('pancake-chats.chat', $row) }}" data-info-url="{{ route('pancake-chats.info', $row) }}"
                aria-current="{{ $open === $row->id ? 'true' : 'false' }}"
                @class(['flex w-full gap-2.5 border-t border-[#f1f1ef] px-3 py-3 text-left aria-[current=true]:bg-[#ececea]', 'bg-[#fffbeb] hover:bg-[#fff4cc]' => $unreadRow, 'bg-white hover:bg-[#fafaf9]' => ! $unreadRow])>
            <span @class(['grid size-10 shrink-0 place-items-center rounded-full text-xs font-bold', 'bg-[#ffc21a] text-ink' => $unreadRow, 'bg-[#f1f1ef]' => ! $unreadRow])>{{ $initials }}</span>
            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                <span class="flex items-center gap-2">
                    <b @class(['min-w-0 flex-1 truncate text-[0.9375rem]', 'font-extrabold' => $unreadRow, 'font-medium' => ! $unreadRow])>{{ $row->customer_name ?: 'Customer' }}</b>
                    @if ($unreadRow)<span class="shrink-0 rounded-md bg-[#ffc21a] px-1.5 text-[0.625rem] font-bold text-ink">Unread</span>@endif
                    <time @class(['shrink-0 text-[0.6875rem]', 'font-bold text-ink' => $unreadRow, 'text-muted' => ! $unreadRow])>{{ $when($row->last_message_at) }}</time>
                </span>
                <span class="flex items-center gap-1.5 text-[0.8125rem]">
                    <span @class(['min-w-0 flex-1 truncate', 'font-bold text-ink' => $unreadRow, 'text-[#8a8985]' => ! $unreadRow])>{{ $row->last_from_customer ? '' : 'Page: ' }}{{ $row->snippet ?: '…' }}</span>
                </span>
                <span class="flex items-center gap-1 truncate text-[0.71875rem] text-muted">
                    {{ $pageNames[$row->page_id] ?? 'Page' }}
                    @foreach (array_slice($row->tags ?? [], 0, 2) as $tag)
                        <span class="rounded border border-[#e5e5e2] px-1 text-[0.625rem] font-semibold text-[#5c5c57]">{{ $tag }}</span>
                    @endforeach
                </span>
            </span>
        </button>
    @endforeach
    @if ($rows->count() >= \App\Services\PancakeInbox::LIST_LIMIT)
        <p class="px-4 py-3 text-center text-xs text-muted">Showing the newest {{ \App\Services\PancakeInbox::LIST_LIMIT }}. Search or pick a page to find others.</p>
    @endif
@endif
