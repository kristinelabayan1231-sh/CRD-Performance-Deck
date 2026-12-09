{{-- One delivery area: name, min / max days, its provinces as chips (NCR / Luzon takes every province in no other area). --}}
@php($rest = $area['key'] === \App\Support\SmsAiFlowSettings::REST_AREA)
<tr data-flow-row="areas" data-area-row>
    <td class="px-3 py-2 align-top">
        <input type="hidden" data-name="key" value="{{ $area['key'] }}">
        <input data-name="label" maxlength="40" required value="{{ $area['label'] }}" aria-label="Area name" placeholder="Area name" class="{{ $control }} w-36 font-semibold">
    </td>
    <td class="px-3 py-2 align-top"><input type="number" data-name="min" min="1" max="60" required value="{{ $area['min'] }}" aria-label="Minimum days" class="{{ $control }} w-16"></td>
    <td class="px-3 py-2 align-top"><input type="number" data-name="max" min="1" max="60" required value="{{ $area['max'] }}" aria-label="Maximum days" class="{{ $control }} w-16"></td>
    <td class="px-3 py-2 align-top">
        @if ($rest)
            <span class="text-muted">Every province not in another area</span>
        @else
            <input type="hidden" data-name="provinces" value="{{ implode(',', $area['provinces']) }}" data-area-provinces>
            <div class="flex max-w-md flex-wrap gap-1" data-area-chips></div>
            <label class="sr-only">Add a province</label>
            <input list="flow-provinces" placeholder="Add a province…" class="{{ $control }} mt-1.5 w-48" data-area-add>
        @endif
    </td>
    <td class="px-3 py-2 align-top">
        @unless ($rest)
            <button type="button" class="text-xs font-semibold text-coral-700" data-flow-row-remove aria-label="Remove area">×</button>
        @endunless
    </td>
</tr>
