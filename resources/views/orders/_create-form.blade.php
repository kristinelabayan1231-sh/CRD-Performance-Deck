{{-- Create order, like Pancake's: customer, products, payment and other information, filled in first (a saved draft or
     the customer's last order); nothing goes to Pancake until Create. Used by SMS Reminders → Ready to order and Pancake
     Chats → Ready to Order. Needs $form, $products, $field, $peso, $createUrl, $draftUrl, $clearUrl, $sourceLabel,
     $sellerName and $sellerTag; $hidden for extra fields; with $sellers (and $sellerId) the seller is picked. --}}
<form method="POST" action="{{ $createUrl }}" class="flex flex-col"
      onsubmit="if (event.submitter && event.submitter.value === 'create') return confirm(@js('Create this order in Pancake POS now? It goes in as a New order under '.($sellerName ?: 'the CRA picked').'.'));">
    @csrf
    @foreach ($hidden ?? [] as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    @foreach (['original_address' => $form['address'] ?? '', 'province_id' => $form['province_id'] ?? '', 'district_id' => $form['district_id'] ?? '', 'commune_id' => $form['commune_id'] ?? '', 'location' => $form['location'] ?? '', 'page_id' => $form['page_id'] ?? '', 'warehouse_id' => $form['warehouse_id'] ?? '', 'last_order' => $form['last_order'] ?? ''] as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach

    @php($section = 'flex items-center gap-2 border-b border-[#eeeeec] px-4 py-3 text-[0.84375rem] font-bold')
    @php($amountField = str_replace(['w-full', 'h-10'], ['w-24', 'h-8'], $field))
    @php($noteField = str_replace(['w-full', 'h-10'], ['w-56', 'h-8'], $field))
    <h2 class="{{ $section }}">
        <svg class="size-[1.125rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M3 20c0-3.5 3-5.5 6-5.5s6 2 6 5.5M16 8h5M16 12h5M18 16h3"/></svg>Customer
        <span class="flex-1"></span><span class="text-[0.6875rem] font-medium text-muted">{{ $form['last_order'] ? 'from their order of '.$form['last_order'] : 'no earlier order in Pancake' }}</span>
    </h2>
    <div class="grid gap-2 border-b-[6px] border-canvas px-4 py-3">
        <div class="grid grid-cols-2 gap-2">
            <label class="grid gap-1 text-[0.6875rem] font-semibold text-[#5c5c57]">Customer name<input name="bill_full_name" required maxlength="120" value="{{ old('bill_full_name', $form['bill_full_name']) }}" class="{{ $field }} font-medium text-ink"></label>
            <label class="grid gap-1 text-[0.6875rem] font-semibold text-[#5c5c57]">Contact #<input name="bill_phone_number" required maxlength="20" value="{{ old('bill_phone_number', $form['bill_phone_number']) }}" class="{{ $field }} font-medium text-ink tabular-nums"></label>
        </div>
        <label class="grid gap-1 text-[0.6875rem] font-semibold text-[#5c5c57]">Address
            <input name="address" required maxlength="300" value="{{ old('address', $form['address']) }}" class="{{ $field }} font-medium text-ink">
            <span class="font-normal text-muted">{{ $form['location'] ? $form['location'].' · from their last order. Change the address and Pancake reads the new one.' : 'Type the full address with barangay, city and province: Pancake reads it.' }}</span>
        </label>
    </div>

    <h2 class="{{ $section }}">
        <svg class="size-[1.125rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 4h2l2 11h12l2-8H6"/><circle cx="9" cy="19" r="1.5"/><circle cx="18" cy="19" r="1.5"/></svg>Product
    </h2>
    <div class="grid gap-1.5 border-b-[6px] border-canvas px-4 py-3">
        <div class="overflow-hidden rounded-[0.625rem] border border-line">
            <div class="grid grid-cols-[minmax(0,1fr)_3.5rem_4.75rem_4.25rem] gap-1.5 bg-[#f6f6f5] px-2.5 py-2 text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">
                <span>Product</span><span>Qty</span><span>Price</span><span class="text-right">Total</span>
            </div>
            @foreach ($form['items'] as $index => $item)
                <div class="grid grid-cols-[minmax(0,1fr)_3.5rem_4.75rem_4.25rem] items-center gap-1.5 px-2.5 py-2">
                    <span class="truncate text-[0.8125rem] font-semibold">{{ $item['name'] }}</span>
                    @foreach (['variation_id', 'product_id', 'name'] as $key)<input type="hidden" name="items[{{ $index }}][{{ $key }}]" value="{{ $item[$key] }}">@endforeach
                    <input type="number" name="items[{{ $index }}][quantity]" min="0" max="999" value="{{ $item['quantity'] }}" aria-label="Quantity of {{ $item['name'] }}" title="0 takes it off" class="{{ $field }} px-2 tabular-nums">
                    <input type="number" name="items[{{ $index }}][price]" min="0" value="{{ $item['price'] }}" aria-label="Price each of {{ $item['name'] }}" class="{{ $field }} px-2 tabular-nums">
                    <span class="text-right text-[0.8125rem] font-semibold tabular-nums">{{ $peso($item['quantity'] * $item['price']) }}</span>
                </div>
            @endforeach
        </div>
        @php($newIndex = count($form['items']))
        <div class="grid grid-cols-[minmax(0,1fr)_3.5rem_4.75rem] gap-1.5">
            <select name="items[{{ $newIndex }}][variation_id]" aria-label="Add a product" class="{{ $field }}">
                <option value="">+ Add a product</option>
                @foreach (collect($products)->groupBy('name') as $productName => $variations)
                    <optgroup label="{{ $productName }}">
                        @foreach ($variations as $product)
                            <option value="{{ $product['variation_id'] }}">{{ $product['label'] ?? $product['name'] }} · {{ $peso($product['price']) }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            <input type="number" name="items[{{ $newIndex }}][quantity]" min="0" max="999" value="1" aria-label="Quantity of the added product" class="{{ $field }} px-2 tabular-nums">
            <input type="number" name="items[{{ $newIndex }}][price]" min="0" placeholder="List" aria-label="Price each of the added product" class="{{ $field }} px-2 tabular-nums">
        </div>
        <span class="text-[0.6875rem] text-muted">Each product is a bundle from Pancake ("2 AudiCure" = 2 bottles): Qty is how many of that bundle. Quantity 0 takes an item off. An added product shows after Save draft.</span>
    </div>

    @php($itemsTotal = collect($form['items'])->sum(fn ($item) => $item['quantity'] * $item['price']))
    <h2 class="{{ $section }}">
        <svg class="size-[1.125rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M16 15h2"/></svg>Payment
        <span class="flex-1"></span><span class="text-[0.6875rem] font-medium text-muted">Cash on delivery</span>
    </h2>
    <div class="grid gap-1.5 border-b-[6px] border-canvas px-4 py-3 text-[0.8125rem]">
        <label class="flex items-center gap-2"><input type="checkbox" name="free_shipping" value="1" @checked(old('free_shipping', $form['free_shipping'] ?? false)) class="rounded border-[#d9d9d6]">Free shipping</label>
        <div class="flex justify-between"><span class="text-[#5c5c57]">Subtotal</span><strong class="tabular-nums">{{ $peso($itemsTotal) }}</strong></div>
        <label class="flex items-center justify-between"><span class="whitespace-nowrap text-[#5c5c57]">Shipping fee (₱)</span><input type="number" name="shipping_fee" required min="0" value="{{ old('shipping_fee', $form['shipping_fee']) }}" class="{{ $amountField }} text-right tabular-nums"></label>
        <label class="flex items-center justify-between"><span class="whitespace-nowrap text-[#5c5c57]">Discount (₱)</span><input type="number" name="discount" min="0" value="{{ old('discount', $form['discount'] ?? 0) }}" class="{{ $amountField }} text-right tabular-nums"></label>
    </div>

    <h2 class="{{ $section }}">
        <svg class="size-[1.125rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10"/></svg>Other information
    </h2>
    <div class="grid gap-1.5 px-4 py-3 text-[0.8125rem]">
        <div class="flex justify-between gap-3"><span class="text-[#5c5c57]">Order source</span><span class="text-right">{{ $sourceLabel }}</span></div>
        @isset($sellers)
            {{-- Pancake Chats: the CRA the order goes in under --}}
            <label class="flex items-center justify-between gap-3"><span class="shrink-0 text-[#5c5c57]">Seller (CRA)</span>
                <select name="cra_id" required class="{{ $noteField }} min-w-0">
                    <option value="">Pick the CRA</option>
                    @foreach ($sellers as $seller)
                        <option value="{{ $seller->id }}" @selected((int) old('cra_id', $sellerId) === $seller->id)>{{ $seller->displayName() }} · {{ $seller->pancake_name }}</option>
                    @endforeach
                </select>
            </label>
        @else
            <div class="flex justify-between gap-3"><span class="text-[#5c5c57]">Seller · tag</span><span class="text-right">{{ $sellerName ?: 'the CRA' }} · {{ $sellerTag ?: 'her POS tag' }}</span></div>
        @endisset
        @php($crdTag = old('crd_tag', $form['crd_tag'] ?? null))
        <fieldset class="flex items-center justify-between gap-3">
            <legend class="float-left text-[#5c5c57]">CRD tag</legend>
            <div class="grid grid-cols-2 gap-1.5">
                @foreach (['segmentation' => 'Segmentation', 'broadcast' => 'Broadcast'] as $value => $label)
                    <label class="cursor-pointer rounded-lg border border-[#d9d9d6] bg-white px-3 py-1.5 text-center text-xs font-semibold hover:border-ink has-[:checked]:border-ink has-[:checked]:bg-ink has-[:checked]:text-white has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-brand-400">
                        <input type="radio" name="crd_tag" value="{{ $value }}" @checked($crdTag === $value) class="sr-only">{{ $label }}
                    </label>
                @endforeach
            </div>
        </fieldset>
        @if (! $crdTag)
            <p class="text-right text-[0.6875rem] text-muted">Pick one before Create order</p>
        @endif
        <label class="flex items-center justify-between gap-3"><span class="shrink-0 text-[#5c5c57]">Note order</span><input name="note" maxlength="500" value="{{ old('note', $form['note'] ?? '') }}" placeholder="e.g. call before delivery" class="{{ $noteField }} min-w-0"></label>
        <label class="flex items-center justify-between gap-3"><span class="shrink-0 text-[#5c5c57]">Note print order</span><input name="note_print" maxlength="300" value="{{ old('note_print', $form['note_print'] ?? '') }}" placeholder="Printed on the waybill" class="{{ $noteField }} min-w-0"></label>
    </div>

    @php($shipping = ($form['free_shipping'] ?? false) ? 0 : $form['shipping_fee'])
    <div class="grid gap-2.5 border-t border-line px-4 py-3">
        <div class="flex items-baseline justify-between"><span class="font-semibold">COD total</span><strong class="text-lg tabular-nums">{{ $peso(max(0, $itemsTotal + $shipping - ($form['discount'] ?? 0))) }}</strong></div>
        <div class="grid grid-cols-[1fr_1fr_1.4fr] gap-2">
            <a href="{{ $clearUrl }}" class="grid h-10 place-items-center rounded-lg border border-[#d9d9d6] bg-white text-xs font-semibold hover:border-ink">Clear</a>
            <button type="submit" formaction="{{ $draftUrl }}" class="h-10 rounded-lg border border-[#d9d9d6] bg-white text-xs font-semibold hover:border-ink">Save draft</button>
            <button type="submit" name="action" value="create" class="h-10 rounded-lg bg-ink text-[0.8125rem] font-bold text-white hover:bg-black">Create order</button>
        </div>
        <p class="text-[0.6875rem] text-muted">Totals update after Save draft. Nothing is sent until Create: it goes to Pancake POS as New, under {{ $sellerName ?: 'the CRA picked' }} with {{ $sellerTag ? $sellerTag.' + ' : '' }}{{ \App\Services\PancakeOrderCreator::CRD_TAGS[$crdTag] ?? 'the CRD tag you pick' }}.</p>
    </div>
</form>
