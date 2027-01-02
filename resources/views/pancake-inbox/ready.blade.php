{{-- Pancake Chats → Ready to Order: chats marked ready in the Inbox. Check before creating (the chat beside the last waybill), then Create order under the CRA picked; Not interested or Remove take a customer off. --}}
@php
    $tz = config('segmentation.timezone');
    $peso = fn (int|float $amount) => '₱'.number_format($amount);
    $field = 'h-10 w-full rounded-[0.625rem] border border-[#d9d9d6] bg-[#fffdf3] px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $initials = fn (?string $name) => collect(preg_split('/\s+/', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->join('') ?: '?';
    $last = $info['orders'][0] ?? null;
@endphp
<x-layouts.pancake title="Ready to Order">
    <div class="rect-buttons flex flex-col gap-4 lg:min-h-0 lg:flex-1">
        <header>
            <h1 class="font-display text-2xl font-bold tracking-tight">Ready to Order</h1>
            <p class="text-sm text-muted">Chats marked ready in the Inbox. Check the chat against their last waybill, then create the order.</p>
        </header>

        @if (session('status'))
            <p role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-2.5 text-sm text-teal-700">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-lg bg-coral-50 px-4 py-2.5 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        <div class="grid overflow-hidden rounded-2xl border border-line bg-white lg:min-h-0 lg:flex-1 lg:grid-cols-[19rem_minmax(0,1fr)_25rem]">
            {{-- Who is waiting, oldest first --}}
            <aside class="flex min-h-0 flex-col border-b border-line lg:border-r lg:border-b-0">
                <p class="flex items-center gap-1.5 border-b border-line px-3 py-2.5 text-[0.8125rem] font-semibold">
                    To process <i class="rounded-md bg-[#ffc21a] px-1.5 text-[0.6875rem] font-bold text-ink not-italic">{{ $list->count() }}</i>
                </p>
                <div class="max-h-[40vh] min-h-0 flex-1 overflow-y-auto lg:max-h-none">
                    @forelse ($list as $row)
                        <a href="{{ route('pancake-chats.ready.index', ['r' => $row->id]) }}" aria-current="{{ $ready?->id === $row->id ? 'true' : 'false' }}"
                           class="flex gap-2.5 border-t border-[#f1f1ef] px-3 py-3 first:border-t-0 hover:bg-[#fafaf9] aria-[current=true]:bg-[#fffbeb] ready-row">
                            <span class="grid size-10 shrink-0 place-items-center rounded-full bg-[#f1f1ef] text-xs font-bold">{{ $initials($row->chat->customer_name) }}</span>
                            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                <b class="truncate text-[0.9375rem] font-semibold">{{ $row->chat->customer_name ?: 'Customer' }}</b>
                                <span class="truncate text-xs text-muted">{{ $pageNames[$row->chat->page_id] ?? 'Page' }}</span>
                                <span class="truncate text-[0.6875rem] text-muted">Marked {{ $row->created_at->diffForHumans(short: true) }}{{ $row->marker ? ' by '.$row->marker->displayName() : '' }}</span>
                            </span>
                        </a>
                    @empty
                        <p class="px-5 py-10 text-center text-sm text-muted">No one is waiting. In the Inbox, open a chat and press <strong>Mark ready to order</strong>.</p>
                    @endforelse
                </div>
            </aside>

            @if ($ready)
                {{-- Check before creating: the chat beside the last waybill --}}
                <section class="flex min-h-0 min-w-0 flex-col border-b border-line lg:border-b-0">
                    <header class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
                        <div class="min-w-0 flex-1">
                            <h2 class="truncate font-semibold">{{ $ready->chat->customer_name ?: 'Customer' }}</h2>
                            <p class="truncate text-xs text-muted">{{ $pageNames[$ready->chat->page_id] ?? 'Page' }} · <span class="tabular-nums">0{{ $ready->phone_key }}</span></p>
                        </div>
                        <a href="{{ route('pancake-chats.index', ['c' => $ready->chat->id]) }}" class="flex h-9 items-center rounded-lg border border-[#d9d9d6] bg-white px-3 text-xs font-semibold hover:border-ink">Open in Inbox</a>
                        <a href="{{ $pancakeUrl }}" target="_blank" rel="noopener noreferrer" class="flex h-9 items-center gap-1.5 rounded-lg bg-ink px-3 text-xs font-semibold text-white hover:bg-black">
                            Reply in Pancake <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M7 17 17 7M9 7h8v8"/></svg>
                        </a>
                    </header>

                    <div class="min-h-0 flex-1 overflow-y-auto p-4">
                        <h3 class="mb-2 text-[0.8125rem] font-bold">Check before creating <span class="font-normal text-muted">· compare the name, numbers and address in the chat with their last waybill</span></h3>
                        <div class="grid gap-3 xl:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)]">
                            <div class="overflow-hidden rounded-xl border border-line">
                                <p class="border-b border-line bg-[#f6f6f5] px-3 py-2 text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">In the chat · latest messages</p>
                                <div class="flex max-h-[28rem] flex-col gap-2 overflow-y-auto bg-[#e4dfd9] p-3 [font-family:Roboto,'Segoe_UI',Helvetica,Arial,sans-serif]" data-scroll-end>
                                    @if ($chatError)
                                        <p class="rounded-lg bg-[#fdf1e7] px-3 py-2 text-sm">{{ $chatError }}</p>
                                    @else
                                        @include('pancake-inbox._messages', ['loaded' => 0, 'error' => null])
                                    @endif
                                </div>
                            </div>
                            <div class="overflow-hidden rounded-xl border border-line">
                                <p class="border-b border-line bg-[#f6f6f5] px-3 py-2 text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">Last waybill{{ $last ? ' · #'.$last['number'] : '' }}</p>
                                @if ($infoError)
                                    <p class="m-3 rounded-lg bg-coral-50 p-3 text-sm text-coral-700">{{ $infoError }}</p>
                                @elseif (! $last)
                                    <p class="p-4 text-sm text-muted">No earlier order in Pancake for this number.</p>
                                @else
                                    <dl class="grid gap-2 p-3 text-[0.8125rem]">
                                        @foreach (['Receiver' => $last['name'], 'Contact' => $last['phone'], 'Address' => $last['address'] ?: '—', 'Items' => collect($last['items'])->map(fn ($item) => $item['name'].' × '.$item['quantity'])->join(', '), 'Status' => $last['status'].' · '.$last['created_at']?->timezone($tz)->format('M j, Y')] as $label => $value)
                                            <div><dt class="text-[0.6875rem] font-semibold text-[#5c5c57]">{{ $label }}</dt><dd class="font-medium">{{ $value }}</dd></div>
                                        @endforeach
                                        @if ($last['waybill'])
                                            <div class="flex items-center gap-2 rounded-lg bg-[#fff8e1] px-2.5 py-2">
                                                <span class="rounded-full bg-[#d9261c] px-2 py-0.5 text-[0.6875rem] font-bold text-white">{{ $last['waybill']['courier'] }}</span>
                                                <strong class="tabular-nums">{{ $last['waybill']['tracking'] }}</strong>
                                            </div>
                                        @endif
                                    </dl>
                                @endif
                            </div>
                        </div>

                        {{-- Take the customer off --}}
                        <div class="mt-4 flex flex-wrap items-start gap-2">
                            <details class="group">
                                <summary class="flex h-9 cursor-pointer list-none items-center rounded-lg border border-[#d9d9d6] bg-white px-3 text-xs font-semibold hover:border-ink">Not interested</summary>
                                <form method="POST" action="{{ route('pancake-chats.ready.not-interested', $ready) }}" class="mt-2 grid w-72 gap-2 rounded-xl border border-line bg-white p-3 text-sm shadow-lg">
                                    @csrf
                                    @foreach ($reasons as $value => $label)
                                        <label class="flex items-center gap-2"><input type="radio" name="reason" value="{{ $value }}" required @checked(old('reason') === $value)>{{ $label }}</label>
                                    @endforeach
                                    <input name="note" maxlength="200" value="{{ old('note') }}" placeholder="Reason (for Other)" class="h-9 rounded-lg border border-line px-2.5 text-sm">
                                    <button type="submit" class="h-9 rounded-lg bg-ink text-xs font-semibold text-white hover:bg-black">Take off Ready to Order</button>
                                </form>
                            </details>
                            <form method="POST" action="{{ route('pancake-chats.ready.remove', $ready) }}" onsubmit="return confirm('Take this customer off Ready to Order? Use it when they were marked by mistake.');">
                                @csrf
                                <button type="submit" class="h-9 rounded-lg border border-[#d9d9d6] bg-white px-3 text-xs font-semibold text-muted hover:border-ink hover:text-ink">Remove (marked by mistake)</button>
                            </form>
                        </div>
                    </div>
                </section>

                {{-- Create order --}}
                <aside class="min-h-0 overflow-y-auto border-t border-line lg:border-t-0 lg:border-l">
                    @if ($formError)
                        <p class="m-4 rounded-lg bg-coral-50 p-4 text-sm text-coral-700">{{ $formError }}</p>
                    @else
                        @include('orders._create-form', [
                            'createUrl' => route('pancake-chats.ready.create', $ready),
                            'draftUrl' => route('pancake-chats.ready.draft', $ready),
                            'clearUrl' => route('pancake-chats.ready.index', ['r' => $ready->id]),
                            'hidden' => [],
                            'sourceLabel' => 'This chat ('.($pageNames[$ready->chat->page_id] ?? 'its page').')',
                            'sellerName' => $sellers->firstWhere('id', $sellerId)?->pancake_name,
                            'sellerTag' => null,
                        ])
                    @endif
                </aside>
            @else
                <p class="m-auto p-10 text-center text-sm text-muted lg:col-span-2">Pick a customer on the left.</p>
            @endif
        </div>
    </div>
</x-layouts.pancake>
