{{-- One line of the Final order request: switch, label, its source (or own text for an added line), move up / down. --}}
@php($custom = str_starts_with((string) $line['key'], 'custom'))
@php($sources = ['name' => 'Name on their last order', 'address' => 'Address on their last order', 'landmark' => 'From “LM:” or brackets in the address', 'contact' => 'Their number', 'order' => 'What they picked', 'total' => 'Promo price, or the line for no promo'])
<div class="flex items-center gap-2 rounded-lg border border-line px-2 py-1.5 has-[[data-name=on]:not(:checked)]:opacity-55" data-flow-row="lines">
    <input type="hidden" data-name="key" value="{{ $line['key'] }}">
    <label class="flex items-center"><input type="checkbox" data-name="on" value="1" @checked($line['on'] ?? true) class="size-4 accent-brand-600" data-fmt-line-on><span class="sr-only">Show this line</span></label>
    <div class="grid min-w-0 flex-1 gap-1">
        <label class="sr-only">Label</label>
        <input data-name="label" maxlength="40" required value="{{ $line['label'] }}" class="h-8 rounded-md border border-line bg-white px-2 text-[0.8125rem] font-semibold" data-fmt-line-label>
        @if ($custom)
            <label class="sr-only">Text</label>
            <input data-name="text" maxlength="160" value="{{ $line['text'] ?? '' }}" placeholder="Your own text" class="h-8 rounded-md border border-line bg-white px-2 text-[0.8125rem]" data-fmt-line-text>
        @else
            <span class="text-[0.7rem] text-muted" data-fmt-line-source="{{ $line['key'] }}">{{ $sources[$line['key']] ?? '' }}</span>
        @endif
    </div>
    <button type="button" class="size-7 rounded-md border border-line text-xs" aria-label="Move up" data-fmt-move="-1">↑</button>
    <button type="button" class="size-7 rounded-md border border-line text-xs" aria-label="Move down" data-fmt-move="1">↓</button>
    @if ($custom)
        <button type="button" class="size-7 rounded-md border border-line text-xs text-coral-700" aria-label="Remove line" data-flow-row-remove>×</button>
    @endif
</div>
