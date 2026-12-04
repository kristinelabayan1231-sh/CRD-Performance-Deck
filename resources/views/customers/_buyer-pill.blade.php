{{-- Reseller / Personal Use, from the customer's CRD - RESELLER / CRD - PERSONAL USE order tags (BuyerTypes); nothing when untagged --}}
@if (($type ?? null) === \App\Services\BuyerTypes::RESELLER)
    <span class="{{ $class ?? '' }} inline-flex items-center gap-1 rounded-full border border-[#d9d9d6] bg-white px-2 py-px align-middle text-[0.6875rem] font-bold tracking-wide whitespace-nowrap text-ink"
          title="Tagged CRD - RESELLER in Pancake"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" class="size-3 text-[#0f766e]"><path d="M4 9l1.5-5h13L20 9M4 9h16M4 9v11h16V9M9 20v-6h6v6"/></svg>RESELLER</span>
@elseif (($type ?? null) === \App\Services\BuyerTypes::PERSONAL)
    <span class="{{ $class ?? '' }} inline-flex items-center gap-1 rounded-full border border-[#d9d9d6] bg-white px-2 py-px align-middle text-[0.6875rem] font-bold tracking-wide whitespace-nowrap text-ink"
          title="Tagged CRD - PERSONAL USE in Pancake"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" class="size-3 text-[#6d28d9]"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/></svg>PERSONAL USE</span>
@endif
