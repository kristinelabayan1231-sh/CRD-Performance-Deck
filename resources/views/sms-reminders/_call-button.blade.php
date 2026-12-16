{{-- Call button: sends the customer's number to the signed-in CRA's phone, which dials it (segmentation.js initCallButtons).
     Needs: $callUrl, $customer (name or null); optional $onGold (white, for the gold Create order card), $solid (black pill,
     the Conversations chat header) and $class. --}}
<button type="button" data-call-url="{{ $callUrl }}" aria-label="Call {{ $customer ?: 'customer' }} from your phone"
        @class(['flex h-9 items-center gap-1.5 px-3 text-xs font-semibold select-none disabled:opacity-60', $class ?? '',
            'rounded-full bg-ink px-4 text-white hover:bg-black' => $solid ?? false,
            'rounded-lg text-teal-700 bg-teal/15 hover:bg-teal/25' => ! ($onGold ?? false) && ! ($solid ?? false), 'rounded-lg text-teal-700 bg-white/80 hover:bg-white' => $onGold ?? false])>
    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg>
    <span data-call-label>Call</span>
</button>
