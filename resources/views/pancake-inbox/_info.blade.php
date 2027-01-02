{{-- Pancake Chats → the customer beside a chat: chat tags, Pancake notes, latest orders with waybills (PancakeCustomerPanel). --}}
@php
    $tz = config('segmentation.timezone');
    $peso = fn (int|float $amount) => '₱'.number_format($amount);
@endphp
<section class="border-b border-line bg-[#fffdf7] px-4 py-4">
    <h2 class="text-lg font-medium">{{ $conversation->customer_name ?: 'Customer' }}</h2>
    <p class="text-xs text-muted">{{ $pageName ?? 'Page' }}</p>
    <div class="mt-2 flex flex-wrap items-center gap-1.5">
        <span class="rounded-md border border-line bg-white px-2 py-0.5 text-xs font-semibold tabular-nums">0{{ $conversation->phone_key }}</span>
        <span class="rounded-md bg-[#d4edbc] px-2 py-0.5 text-xs font-bold text-[#11734b]">Delivered before</span>
    </div>
    @if ($conversation->tags)
        <p class="mt-3 mb-1 text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">Chat tags</p>
        @php($tagChip = 'rounded-full border border-[#d9d9d6] bg-white px-2 py-0.5 text-[0.6875rem] font-semibold')
        <div class="flex flex-wrap gap-1">
            @foreach (array_slice($conversation->tags, 0, 10) as $tag)
                <span class="{{ $tagChip }}">{{ $tag }}</span>
            @endforeach
        </div>
        @if (count($conversation->tags) > 10)
            <details class="mt-1">
                <summary class="cursor-pointer text-xs font-semibold text-[#5c5c57]">{{ count($conversation->tags) - 10 }} more tags</summary>
                <div class="mt-1 flex flex-wrap gap-1">
                    @foreach (array_slice($conversation->tags, 10) as $tag)
                        <span class="{{ $tagChip }}">{{ $tag }}</span>
                    @endforeach
                </div>
            </details>
        @endif
    @endif
</section>
@if ($info && $info['notes'] !== [])
    <section class="border-b border-line px-4 py-3">
        <p class="mb-2 text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">Notes ({{ count($info['notes']) }})</p>
        @foreach (array_slice($info['notes'], 0, 3) as $note)
            <div class="mb-2 rounded-lg border border-line p-2.5 text-[0.8125rem]">
                <p class="text-[0.6875rem] text-muted">{{ $note['at']?->timezone($tz)->format('M j') }} · {{ $note['by'] }}</p>
                <p class="whitespace-pre-line">{{ $note['message'] }}</p>
            </div>
        @endforeach
    </section>
@endif
@include('pancake-inbox._orders')
