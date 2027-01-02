{{-- Pancake Chats → Inbox (read only for now): every active page's chats with customers who have a phone number and a delivered order. The list opens from our database and syncs with Pancake every 30 seconds while open; a chat's messages and the customer's orders load when it is opened. --}}
<x-layouts.pancake title="Inbox">
    <div class="rect-buttons flex flex-col gap-4 lg:min-h-0 lg:flex-1" data-pancake-inbox
         data-rows-url="{{ route('pancake-chats.rows') }}" data-sync-url="{{ route('pancake-chats.sync') }}" data-open="{{ $open }}">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="font-display text-2xl font-bold tracking-tight">Inbox</h1>
                <p class="text-sm text-muted">Chats from every active page with a phone number and a delivered order. Read only for now: reply in Pancake.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs text-muted" data-synced>{{ $syncedAt ? 'Updated '.\Carbon\CarbonImmutable::createFromTimestamp($syncedAt)->timezone(config('segmentation.timezone'))->format('g:i A') : 'Fetching chats from Pancake…' }}</span>
                <label class="flex h-9 items-center gap-2 rounded-lg border border-line bg-white pl-3 text-sm">
                    <span class="text-muted">Page</span>
                    <select data-filter="page" class="h-full rounded-lg border-0 bg-transparent pr-8 text-sm font-semibold focus:ring-2 focus:ring-brand-200">
                        <option value="">All pages</option>
                        @foreach ($pages as $page)
                            <option value="{{ $page->page_id }}" @selected($filters['page'] === $page->page_id)>{{ $page->name }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
        </header>

        <p data-failed @class(['rounded-lg bg-[#fff4cc] px-3 py-2 text-sm text-[#5c4100]', 'hidden' => $failed === []])>
            Pancake didn't send these pages at the last check: <strong data-failed-names>{{ implode(', ', $failed) }}</strong>. Usually an expired token: copy a fresh one in Settings → Pancake Pages.
        </p>

        <div class="grid overflow-hidden rounded-2xl border border-line bg-white lg:min-h-0 lg:flex-1 lg:grid-cols-[22rem_minmax(0,1fr)_21rem]">
            {{-- The list: tabs, Pancake's filters and search --}}
            <aside class="flex min-h-0 flex-col border-b border-line lg:border-r lg:border-b-0">
                <div class="flex gap-1 border-b border-line p-2" role="tablist">
                    @foreach (['all' => 'All', 'ai' => 'AI', 'ready' => 'Ready to Order'] as $key => $label)
                        <button type="button" role="tab" data-tab="{{ $key }}" aria-selected="{{ $filters['tab'] === $key ? 'true' : 'false' }}"
                                class="inbox-tab flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-[0.8125rem] font-semibold whitespace-nowrap text-[#3f3f3b] hover:bg-[#f6f6f5] aria-selected:bg-ink aria-selected:text-white">
                            {{ $label }}
                            @if ($key === 'ready' && $readyCount)<i class="rounded-md bg-[#f1f1ef] px-1.5 text-[0.6875rem] font-bold text-ink not-italic">{{ $readyCount }}</i>@endif
                            @if ($key === 'all')<i class="rounded-md bg-[#ffc21a] px-1.5 text-[0.6875rem] font-bold text-ink not-italic" data-unread-badge @if (! $unread) hidden @endif><span data-unread-n>{{ $unread }}</span> unread</i>@endif
                        </button>
                    @endforeach
                </div>
                <div class="flex flex-wrap items-center gap-1.5 px-3 pt-2.5 text-xs">
                    <span class="text-muted">Filters</span>
                    @foreach (['Has phone number', 'Order status: Delivered'] as $chip)
                        <span class="inline-flex h-7 items-center gap-1 rounded-lg bg-ink px-2.5 font-bold text-white" title="Always on: only our customers, so FSD's new leads stay out">
                            <svg class="size-3 text-[#ffc21a]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg>{{ $chip }}
                        </span>
                    @endforeach
                    @foreach (['unread' => 'Unread only', 'customer' => 'Customer wrote last'] as $key => $label)
                        <button type="button" data-toggle="{{ $key }}" aria-pressed="{{ $filters[$key] ? 'true' : 'false' }}"
                                class="inline-flex h-7 items-center rounded-lg border border-[#d9d9d6] bg-white px-2.5 font-bold text-[#3f3f3b] aria-pressed:border-[#ffc21a] aria-pressed:bg-[#fff4cc]">{{ $label }}</button>
                    @endforeach
                </div>
                <div class="p-3">
                    <label class="flex h-9 items-center gap-2 rounded-lg border border-line bg-white px-3 focus-within:border-brand-500">
                        <svg class="size-4 text-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                        <input type="search" data-filter="q" value="{{ $filters['q'] }}" placeholder="Search name or number" aria-label="Search chats" class="h-full w-full border-0 bg-transparent p-0 text-sm focus:ring-0">
                    </label>
                </div>
                <div class="max-h-[60vh] min-h-0 flex-1 overflow-y-auto lg:max-h-none" data-rows>
                    @include('pancake-inbox._rows')
                </div>
            </aside>

            {{-- The chat, like Pancake's --}}
            <section class="flex min-h-[32rem] min-w-0 flex-col bg-[#e4dfd9] lg:min-h-0" data-chat aria-live="polite">
                <p class="m-auto rounded-lg bg-[#f1eeea] px-4 py-2 text-sm text-[#3c4043]">Pick a chat to read it.</p>
            </section>

            {{-- The customer: their tags, notes, orders and waybills --}}
            <aside class="min-h-0 overflow-y-auto border-t border-line bg-white lg:border-t-0 lg:border-l" data-info>
                <p class="p-6 text-center text-sm text-muted">The customer's orders and waybills show here.</p>
            </aside>
        </div>
    </div>
</x-layouts.pancake>
