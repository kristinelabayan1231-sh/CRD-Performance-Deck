{{-- Exclusive Lead Tracker → Ready to order: customers who replied YES and haven't ordered since; their chat, or Create order. --}}
@php
    $control = 'h-9 w-full rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $field = 'h-10 w-full rounded-[0.625rem] border border-[#d9d9d6] bg-[#fffdf3] px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $tz = config('segmentation.timezone');
    $query = fn (array $extra) => array_filter([...request()->only(['cra', 'q']), ...$extra], fn ($value) => $value !== null && $value !== '');
    $exclusiveHeaderCra = auth()->user()->can('exclusive_leads.view') ? \App\Support\SmsSettings::exclusiveCra(auth()->user()) : null;
    $peso = fn (int|float $amount) => '₱'.number_format($amount);
@endphp

<x-layouts.app title="Ready to order">
    <div class="space-y-4">
        @if ($exclusiveHeaderCra)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'ready', 'sub' => null, 'counts' => $counts])
        @else
            <header>
                <h1 class="text-xl font-semibold">Ready to order</h1>
            </header>
        @endif

        @if (session('status'))
            <div role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-3 text-sm text-teal-700">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral-300 bg-coral-50 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif

        <div class="grid rounded-2xl border border-line bg-white shadow-sm lg:grid-cols-[22.5rem_1fr]">
            {{-- Customers ready to order --}}
            <section aria-label="Customers ready to order" class="min-w-0 border-b border-line lg:border-r lg:border-b-0">
                <form method="GET" action="{{ route('sms-reminders.ready.index') }}" class="grid gap-2 border-b border-line p-3">
                    <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name or number" aria-label="Search name or number" class="{{ $control }}">
                    @if (request('cra'))<input type="hidden" name="cra" value="{{ request('cra') }}">@endif
                    <p class="text-xs text-muted">Replied YES and haven't ordered since. Newest first.</p>
                </form>
                @if ($threads->isEmpty())
                    <p class="px-4 py-10 text-center text-sm text-muted">Nobody is waiting for their order.</p>
                @else
                    <ul class="max-h-[40rem] divide-y divide-line overflow-y-auto">
                        @foreach ($threads as $row)
                            <li @class(['flex items-center', 'bg-[#fffbea]' => $row['phone_key'] === $phone])>
                                <a href="{{ route('sms-reminders.ready.index', $query(['phone' => $row['phone_key'], 'page' => $threads->currentPage() > 1 ? $threads->currentPage() : null])) }}"
                                   @if ($row['phone_key'] === $phone) aria-current="true" @endif
                                   class="flex min-w-0 flex-1 gap-2.5 px-3.5 py-3 hover:bg-brand-50/60">
                                    <span class="grid size-8.5 shrink-0 place-items-center rounded-full border border-brand-500 bg-white text-[0.6875rem] font-bold">{{ \Illuminate\Support\Str::of($row['name'] ?: '?')->explode(' ')->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->join('') }}</span>
                                    <span class="grid min-w-0 flex-1 gap-0.5">
                                        <span class="flex justify-between gap-2"><strong class="truncate text-sm">{{ $row['name'] ?: $row['number'] }}</strong>
                                            <span class="shrink-0 text-[0.6875rem] text-muted">{{ $row['last_at']->timezone($tz)->isToday() ? $row['last_at']->timezone($tz)->format('g:i A') : ($row['last_at']->timezone($tz)->isYesterday() ? 'Yesterday' : $row['last_at']->timezone($tz)->format('M j')) }}</span></span>
                                        <span class="truncate text-[0.8125rem] text-[#44443f]">“{{ $row['last_text'] }}”</span>
                                        <span class="text-[0.6875rem] text-muted">{{ $row['products'] }}@if (isset($drafts[$row['phone_key']])) · <strong class="text-brand-700">order draft saved</strong>@endif</span>
                                    </span>
                                </a>
                                {{-- Call: their number goes to the CRA's phone, which dials it --}}
                                @if ($canDial)
                                    @include('sms-reminders._call-button', ['callUrl' => route('sms-reminders.conversations.call', $row['phone_key']), 'customer' => $row['name'], 'class' => 'mr-3 shrink-0'])
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($threads->hasPages())
                        <div class="border-t border-line px-3 py-2 text-xs">{{ $threads->links() }}</div>
                    @endif
                @endif
            </section>

            @if ($form === null && ! $formError)
                {{-- Their chat, with Call, Create order and Mark reordered --}}
                @include('sms-reminders._chat', ['earlierUrl' => $phone ? request()->fullUrlWithQuery(['phone' => $phone, 'all' => 1]) : null,
                    'createOrderUrl' => $phone ? route('sms-reminders.ready.index', $query(['phone' => $phone, 'order' => 1])) : null])
            @else
                {{-- Create order: filled in first; nothing goes to Pancake until Create --}}
                @php($latest = $thread['latest'])
                <section aria-label="Create order" class="p-4 lg:p-6">
                    <div class="mx-auto flex max-w-[34rem] flex-col rounded-[1.375rem] bg-[#f6c54b] p-1.5 shadow-lg">
                        <header class="flex items-center gap-2.5 px-2.5 pt-2.5 pb-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-full bg-white text-sm font-bold">{{ \Illuminate\Support\Str::of($latest->customer_name ?: '?')->explode(' ')->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->join('') }}</span>
                            <div class="min-w-0 flex-1">
                                <h2 class="truncate text-[1.0625rem] font-extrabold">{{ $latest->customer_name ?: 'Customer' }}</h2>
                                <p class="text-xs text-[#3d3418]">{{ \App\Models\CallRecording::dialNumber($latest->phone_number) }} · CRA {{ $latest->cra?->displayName() ?? 'none' }}</p>
                            </div>
                            @if ($canDial)
                                @include('sms-reminders._call-button', ['callUrl' => route('sms-reminders.conversations.call', $phone), 'customer' => $latest->customer_name, 'onGold' => true, 'class' => 'shrink-0'])
                            @endif
                            <a href="{{ route('sms-reminders.ready.index', $query(['phone' => $phone])) }}" aria-label="Close" class="grid size-8.5 place-items-center rounded-full bg-white/55 text-sm">✕</a>
                        </header>
                        @if ($formError)
                            <p class="rounded-b-2xl bg-white p-4 text-sm text-coral-700">{{ $formError }}</p>
                        @else
                        <form method="POST" action="{{ route('sms-reminders.ready.create', $phone) }}" class="grid gap-3.5 rounded-2xl bg-white p-4"
                              onsubmit="if (event.submitter && event.submitter.value === 'create') return confirm('Create this order in Pancake POS now? It goes in as a New order under {{ $latest->cra?->pancake_name }}.');">
                            @csrf
                            @if (request('cra'))<input type="hidden" name="cra" value="{{ request('cra') }}">@endif
                            @foreach (['original_address' => $form['address'] ?? '', 'province_id' => $form['province_id'] ?? '', 'district_id' => $form['district_id'] ?? '', 'commune_id' => $form['commune_id'] ?? '', 'location' => $form['location'] ?? '', 'page_id' => $form['page_id'] ?? '', 'warehouse_id' => $form['warehouse_id'] ?? '', 'last_order' => $form['last_order'] ?? ''] as $name => $value)
                                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                            @endforeach
                            <div class="flex items-center justify-between">
                                <h3 class="text-[0.9375rem] font-bold">New order</h3>
                                <span class="text-xs text-muted">{{ $form['last_order'] ? 'Filled in from their order of '.$form['last_order'] : 'No earlier order in Pancake' }}</span>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <label class="grid gap-1 text-xs font-semibold">Customer name<input name="bill_full_name" required maxlength="120" value="{{ old('bill_full_name', $form['bill_full_name']) }}" class="{{ $field }} font-medium"></label>
                                <label class="grid gap-1 text-xs font-semibold">Contact #<input name="bill_phone_number" required maxlength="20" value="{{ old('bill_phone_number', $form['bill_phone_number']) }}" class="{{ $field }} font-medium tabular-nums"></label>
                            </div>
                            <label class="grid gap-1 text-xs font-semibold">Address
                                <input name="address" required maxlength="300" value="{{ old('address', $form['address']) }}" class="{{ $field }} font-medium">
                                <span class="font-normal text-muted">{{ $form['location'] ? $form['location'].' · from their last order. Change the address and Pancake reads the new one.' : 'Type the full address with barangay, city and province: Pancake reads it.' }}</span>
                            </label>

                            <div class="grid gap-1">
                                <span class="text-xs font-semibold">Items</span>
                                <div class="overflow-hidden rounded-xl border border-[#e7e7e4]">
                                    <div class="grid grid-cols-[minmax(0,1fr)_4.5rem_6rem_5.5rem] gap-2 bg-[#f6f6f5] px-2.5 py-2 text-[0.6875rem] font-semibold tracking-wide text-[#44443f] uppercase">
                                        <span>Product</span><span>Qty</span><span>Price</span><span class="text-right">Total</span>
                                    </div>
                                    @foreach ($form['items'] as $index => $item)
                                        <div class="grid grid-cols-[minmax(0,1fr)_4.5rem_6rem_5.5rem] items-center gap-2 px-2.5 py-2">
                                            <span class="truncate text-sm font-medium">{{ $item['name'] }}</span>
                                            @foreach (['variation_id', 'product_id', 'name'] as $key)<input type="hidden" name="items[{{ $index }}][{{ $key }}]" value="{{ $item[$key] }}">@endforeach
                                            <input type="number" name="items[{{ $index }}][quantity]" min="0" max="999" value="{{ $item['quantity'] }}" aria-label="Quantity of {{ $item['name'] }}" title="0 takes it off" class="{{ $field }} tabular-nums">
                                            <input type="number" name="items[{{ $index }}][price]" min="0" value="{{ $item['price'] }}" aria-label="Price each of {{ $item['name'] }}" class="{{ $field }} tabular-nums">
                                            <span class="text-right text-sm font-semibold tabular-nums">{{ $peso($item['quantity'] * $item['price']) }}</span>
                                        </div>
                                    @endforeach
                                    @php($newIndex = count($form['items']))
                                    <div class="grid grid-cols-[minmax(0,1fr)_4.5rem_6rem_5.5rem] items-center gap-2 border-t border-dashed border-[#e7e7e4] px-2.5 py-2">
                                        <select name="items[{{ $newIndex }}][variation_id]" aria-label="Add a product" class="{{ $field }} bg-white">
                                            <option value="">+ Add a product</option>
                                            @foreach ($products as $product)
                                                <option value="{{ $product['variation_id'] }}">{{ $product['name'] }} · {{ $peso($product['price']) }}</option>
                                            @endforeach
                                        </select>
                                        <input type="number" name="items[{{ $newIndex }}][quantity]" min="0" max="999" value="1" aria-label="Quantity of the added product" class="{{ $field }} bg-white tabular-nums">
                                        <input type="number" name="items[{{ $newIndex }}][price]" min="0" placeholder="List" aria-label="Price each of the added product" class="{{ $field }} bg-white tabular-nums">
                                        <span class="text-right text-xs text-muted">Save to add</span>
                                    </div>
                                </div>
                                <span class="text-xs text-muted">Quantity 0 takes an item off. Prices are pesos each.</span>
                            </div>

                            <div class="grid grid-cols-2 gap-3">
                                <label class="grid gap-1 text-xs font-semibold">Shipping fee (₱)<input type="number" name="shipping_fee" required min="0" value="{{ old('shipping_fee', $form['shipping_fee']) }}" class="{{ $field }} tabular-nums"></label>
                                <label class="grid gap-1 text-xs font-semibold">Payment<input value="Cash on delivery" readonly class="{{ $field }} bg-white"></label>
                            </div>
                            <label class="grid gap-1 text-xs font-semibold">Note to the order<input name="note" maxlength="500" value="{{ old('note', $form['note'] ?? '') }}" placeholder="Optional, e.g. call before delivery" class="{{ $field }} bg-white"></label>

                            @php($itemsTotal = collect($form['items'])->sum(fn ($item) => $item['quantity'] * $item['price']))
                            <dl class="grid gap-1 rounded-xl bg-canvas p-3 text-sm">
                                <div class="flex justify-between"><dt>Items</dt><dd class="tabular-nums">{{ $peso($itemsTotal) }}</dd></div>
                                <div class="flex justify-between"><dt>Shipping</dt><dd class="tabular-nums">{{ $peso($form['shipping_fee']) }}</dd></div>
                                <div class="flex justify-between border-t border-[#e0e0dc] pt-1 text-[0.9375rem] font-extrabold"><dt>COD total</dt><dd class="tabular-nums">{{ $peso($itemsTotal + $form['shipping_fee']) }}</dd></div>
                            </dl>

                            <p class="text-xs text-muted">Nothing is sent yet. Check the details with the customer, then create the order: it goes to Pancake POS as New, under {{ $latest->cra?->pancake_name ?: 'the CRA' }} with {{ $latest->cra?->exclusive_tag_name ?: 'her POS tag' }}.</p>
                            <div class="flex justify-end gap-2">
                                <button type="submit" formaction="{{ route('sms-reminders.ready.draft', $phone) }}" class="h-10.5 rounded-full border border-[#d9d9d6] bg-white px-4 text-sm font-semibold hover:border-ink">Save draft</button>
                                <button type="submit" name="action" value="create" class="h-10.5 rounded-full bg-ink px-5 text-sm font-bold text-white hover:bg-black">Create order</button>
                            </div>
                        </form>
                        @endif
                    </div>
                </section>
            @endif
        </div>
    </div>
</x-layouts.app>
