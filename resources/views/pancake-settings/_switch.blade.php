{{-- A gold-on-black switch for a checkbox. Params: name, checked, disabled (optional), label (screen readers). --}}
<label class="relative inline-flex shrink-0 cursor-pointer items-center {{ ($disabled ?? false) ? 'cursor-not-allowed opacity-60' : '' }}">
    <input type="checkbox" name="{{ $name }}" value="1" class="peer sr-only" @checked($checked) @disabled($disabled ?? false) aria-label="{{ $label }}">
    <span class="switch-track h-6 w-11 rounded-full bg-[#d9d9d6] transition peer-checked:bg-ink peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500"></span>
    <span class="switch-knob absolute top-0.5 left-0.5 size-5 rounded-full bg-white shadow transition peer-checked:translate-x-5 peer-checked:bg-[#ffc21a]"></span>
</label>
