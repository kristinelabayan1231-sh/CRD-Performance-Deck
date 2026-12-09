{{-- One message of the AI conversation flow: the text, variables to click in, its length and a preview with sample values.
     $name: the field; $value; $default (Reset to default); $label; $vars: variables it may use. --}}
@php($fieldId = 'flow-'.\Illuminate\Support\Str::slug($name))
<div class="grid gap-1.5" data-flow-text>
    <label for="{{ $fieldId }}" class="text-[0.8125rem] font-bold">{{ $label ?? 'Message' }}</label>
    <textarea id="{{ $fieldId }}" name="{{ $name }}" rows="4" maxlength="480" required data-flow-body data-default="{{ $default }}"
              class="w-full rounded-lg border border-line bg-white px-2.5 py-2 text-[0.8125rem] leading-snug focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ $value }}</textarea>
    <div class="flex flex-wrap items-center gap-1.5">
        <span class="text-[0.6875rem] text-muted">Click to add:</span>
        @foreach ($vars as $var)
            <button type="button" data-flow-var="{{ $var }}" class="h-6 rounded-md bg-canvas px-2 font-mono text-[0.6875rem] text-ink hover:bg-brand-100">{{ $var }}</button>
        @endforeach
    </div>
    <span class="text-xs font-semibold" data-flow-count></span>
    <span class="text-[0.6875rem] font-bold tracking-wider text-muted uppercase">Preview</span>
    <div class="flex flex-col rounded-xl bg-canvas p-2.5">
        <span class="max-w-[90%] self-end rounded-2xl bg-[#e3e2df] px-3 py-2 text-[0.8125rem] leading-snug whitespace-pre-line" data-flow-preview></span>
    </div>
</div>
