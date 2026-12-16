{{-- The tracker's Filters pop-up (in exclusive-leads._toolbar's form): type, product, the whole month, or a range of days. --}}
@php($field = 'h-10 w-full rounded-xl border border-line bg-white px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none')
<div class="grid gap-3">
    <label class="grid gap-1">
        <span class="text-xs font-semibold text-muted">Priority</span>
        <select name="type" class="{{ $field }}" onchange="this.form.submit()">
            <option value="">All types</option>
            @foreach (\App\Models\Lead::TYPES as $value => $label)
                <option value="{{ $value }}" @selected(($filters['type'] ?? '') === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label class="grid gap-1">
        <span class="text-xs font-semibold text-muted">Product</span>
        <select name="product" class="{{ $field }}" onchange="this.form.submit()">
            <option value="">All products</option>
            @foreach ($products as $product)
                <option value="{{ $product }}" @selected(($filters['product'] ?? '') === $product)>{{ $product }}</option>
            @endforeach
        </select>
    </label>
    <div class="grid gap-2 border-t border-line pt-3">
        <p class="text-xs font-semibold text-muted">Days</p>
        <p class="text-xs text-muted">{{ $rangeHint ?? 'Leads on the lists of every day in this range.' }}</p>
        <div class="grid grid-cols-2 gap-2">
            <label class="grid gap-1"><span class="text-xs text-muted">From</span><input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="{{ $field }} px-2"></label>
            <label class="grid gap-1"><span class="text-xs text-muted">To</span><input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="{{ $field }} px-2"></label>
        </div>
        <button type="submit" class="h-10 rounded-xl bg-ink px-3 text-sm font-semibold text-white hover:bg-black"
                onclick="if (!this.form.from.value || !this.form.to.value) { alert('Pick both a From and a To date.'); return false; }">Apply range</button>
    </div>
</div>
