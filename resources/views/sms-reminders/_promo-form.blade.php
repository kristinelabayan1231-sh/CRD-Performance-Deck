{{-- Add or edit one promo (SMS Templates → Promos by product). Old input fills only the form that was sent. --}}
@php($isSent = $promo ? (int) old('promo_id') === $promo->id : ! old('promo_id') && (int) old('product_id') === $productId)
<form method="POST" action="{{ $action }}" class="flex flex-wrap items-end gap-2.5 rounded-xl border border-line bg-canvas/50 p-3">
    @csrf
    @if ($method !== 'POST') @method($method) @endif
    <input type="hidden" name="product_id" value="{{ $productId }}">
    @if ($promo)
        <input type="hidden" name="promo_id" value="{{ $promo->id }}">
    @endif
    <label class="flex min-w-60 flex-1 flex-col gap-1.5 text-xs font-semibold">
        Promo
        <input type="text" name="name" required maxlength="100" placeholder="e.g. 2 bottles + 1 free" value="{{ $isSent ? old('name') : $promo?->name }}" class="{{ $field }}">
    </label>
    <label class="flex w-36 flex-col gap-1.5 text-xs font-semibold">
        Price
        <span class="relative block">
            <span class="pointer-events-none absolute top-2.5 left-3 text-sm font-semibold text-muted" aria-hidden="true">₱</span>
            <input type="number" name="price" required min="1" max="1000000" step="1" inputmode="numeric" placeholder="899" value="{{ $isSent ? old('price') : $promo?->price }}" class="{{ $field }} pl-7">
        </span>
    </label>
    <label class="flex w-32 flex-col gap-1.5 text-xs font-semibold">
        Bottles in the order
        <input type="number" name="quantity" required min="1" max="100" step="1" inputmode="numeric" placeholder="3" value="{{ $isSent ? old('quantity') : $promo?->quantity }}" class="{{ $field }}">
    </label>
    <label class="flex h-10 items-center gap-2 text-sm">
        <input type="hidden" name="is_active" value="0">
        <input type="checkbox" name="is_active" value="1" @checked($isSent ? old('is_active') : ($promo?->is_active ?? true)) class="size-4 rounded accent-brand-600">
        In effect
    </label>
    <div class="ml-auto flex gap-2">
        <button type="button" data-promo-toggle="{{ $formId }}" class="h-10 rounded-lg border border-line bg-white px-4 text-sm font-semibold hover:border-brand-400">Cancel</button>
        <button type="submit" class="h-10 rounded-lg bg-brand-600 px-5 text-sm font-semibold text-white hover:bg-brand-700">Save promo</button>
    </div>
</form>
