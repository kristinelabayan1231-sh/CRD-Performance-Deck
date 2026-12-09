{{-- One condition on "Promos in effect?": field, operator, value (the value input matching the field is the one sent). --}}
@php($field = $rule['field'])
<div class="flex flex-wrap items-center gap-1.5 rounded-lg border border-line p-2" data-flow-row="rules">
    <label class="sr-only">Condition</label>
    <select data-name="field" data-flow-rule-field class="{{ $control }} min-w-0 flex-1">
        @foreach (\App\Support\SmsAiFlowSettings::CONDITIONS as $key => [$conditionLabel])
            <option value="{{ $key }}" @selected($field === $key)>{{ $conditionLabel }}</option>
        @endforeach
    </select>
    <label class="sr-only">Operator</label>
    <select data-name="op" class="{{ $control }}">
        @foreach (['is' => 'is', 'is_not' => 'is not', 'before' => 'is before', 'after' => 'is from'] as $op => $opLabel)
            <option value="{{ $op }}" data-for="{{ in_array($op, ['before', 'after'], true) ? 'time' : 'area product cra' }}" @selected($rule['op'] === $op)>{{ $opLabel }}</option>
        @endforeach
    </select>
    <select data-name="value" data-for="area" class="{{ $control }} w-full" @disabled($field !== 'area')>
        @foreach ($flow['areas'] as $area)
            <option value="{{ $area['key'] }}" @selected($field === 'area' && $rule['value'] === $area['key'])>{{ $area['label'] }}</option>
        @endforeach
    </select>
    <select data-name="value" data-for="product" class="{{ $control }} w-full" @disabled($field !== 'product')>
        @foreach ($products as $product)
            <option value="{{ $product->id }}" @selected($field === 'product' && $rule['value'] === (string) $product->id)>{{ $product->name }}</option>
        @endforeach
    </select>
    <select data-name="value" data-for="cra" class="{{ $control }} w-full" @disabled($field !== 'cra')>
        @foreach ($cras as $cra)
            <option value="{{ $cra->id }}" @selected($field === 'cra' && $rule['value'] === (string) $cra->id)>{{ $cra->displayName() }}</option>
        @endforeach
    </select>
    <input type="time" data-name="value" data-for="time" value="{{ $field === 'time' ? $rule['value'] : '12:00' }}" class="{{ $control }} w-full" @disabled($field !== 'time')>
    <button type="button" class="ml-auto text-xs font-semibold text-coral-700" data-flow-row-remove aria-label="Remove condition">Remove</button>
</div>
