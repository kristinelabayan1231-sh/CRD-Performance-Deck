{{-- A customer's latest Pancake orders with their waybills, like Pancake's customer panel (PancakeCustomerPanel). Needs $info, $infoError, $tz and $peso. --}}
{{-- Recent orders, with their waybills --}}
<section aria-label="Recent orders" class="pb-3">
    <div class="flex items-center gap-2.5 px-4 pt-3 pb-2">
        <h2 class="text-[0.6875rem] font-semibold tracking-wide text-[#5c5c57] uppercase">Recent orders ({{ count($info['orders'] ?? []) }})</h2>
        <span class="h-px flex-1 bg-line"></span>
        <span class="text-[0.6875rem] text-muted">from Pancake</span>
    </div>
    @if ($infoError)
        <p class="mx-3 rounded-lg bg-coral-50 p-3 text-sm text-coral-700">{{ $infoError }}</p>
    @elseif (($info['orders'] ?? []) === [])
        <p class="px-4 py-6 text-center text-sm text-muted">No orders in Pancake for this number.</p>
    @endif
    @foreach ($info['orders'] ?? [] as $order)
        @php($tone = ['good' => 'bg-[#d4edbc] text-[#11734b]', 'bad' => 'bg-[#fde0e0] text-[#a3271f]', 'neutral' => 'bg-[#fff4cc] text-[#5c4100]'][$order['tone']])
        <details @if ($loop->first) open @endif class="group mx-3 mb-3 overflow-hidden rounded-[0.875rem] border border-line">
            <summary class="flex cursor-pointer list-none items-center gap-2 bg-[#f6f6f5] px-3 py-2.5">
                <strong class="text-sm tabular-nums">#{{ $order['number'] }}</strong>
                <span class="truncate text-[0.71875rem] text-[#5c5c57]">{{ $loop->first ? $order['page'] : $order['created_at']?->timezone($tz)->format('M j').' · '.collect($order['items'])->pluck('name')->join(', ').' · '.$peso($order['total']) }}</span>
                <span class="flex-1"></span>
                <span class="shrink-0 rounded-full px-2.5 py-0.5 text-[0.6875rem] font-bold {{ $tone }}">{{ $order['status'] }}</span>
                <svg class="size-3.5 shrink-0 text-muted transition group-open:rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </summary>
            @if ($order['tone'] !== 'bad')
                <p class="flex flex-wrap items-center gap-1 border-b border-[#eeeeec] px-3 py-2 text-[0.6875rem] text-[#5c5c57]">
                    @foreach ($order['steps'] as $step)
                        @if (! $loop->first)<span aria-hidden="true">›</span>@endif
                        <span @class(['font-bold text-[#11734b]' => $step['done'] && $loop->last, 'font-semibold text-ink' => $step['done'] && ! $loop->last])>{{ $step['label'] }}@if ($step['done'] && $loop->last && $step['at']) {{ $step['at']->timezone($tz)->format('M j') }}@endif</span>
                    @endforeach
                </p>
            @endif
            <div class="grid gap-2 p-3 text-[0.8125rem] leading-snug">
                <p class="flex gap-2.5"><svg class="mt-px size-4 shrink-0 text-[#6b6b66]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg><span>{{ $order['name'] }} · <span class="tabular-nums">{{ $order['phone'] }}</span></span></p>
                <p class="flex gap-2.5"><svg class="mt-px size-4 shrink-0 text-[#6b6b66]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 21s7-6 7-11a7 7 0 0 0-14 0c0 5 7 11 7 11z"/><circle cx="12" cy="10" r="2.5"/></svg><span>{{ $order['address'] ?: 'No address' }}</span></p>
                <p class="flex justify-between gap-2.5"><span class="flex gap-2.5"><svg class="mt-px size-4 shrink-0 text-[#6b6b66]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 4h2l2 11h12l2-8H6"/><circle cx="9" cy="19" r="1.5"/><circle cx="18" cy="19" r="1.5"/></svg><span>@foreach ($order['items'] as $item)<strong>{{ $item['name'] }}</strong> × {{ $item['quantity'] }}@if (! $loop->last), @endif @endforeach</span></span><strong class="shrink-0 tabular-nums">{{ $peso($order['cod'] ?: $order['total']) }}{{ $order['cod'] ? ' COD' : '' }}</strong></p>
            </div>

            @if ($waybill = $order['waybill'])
                <div class="mx-3 mb-3 grid gap-1.5 rounded-xl bg-[#fff8e1] px-3 py-2.5 text-[0.78125rem]">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-full bg-[#d9261c] px-2.5 py-0.5 text-[0.6875rem] font-bold text-white">{{ $waybill['courier'] }}</span>
                        <strong class="text-[0.84375rem] tracking-wide tabular-nums" data-tracking>{{ $waybill['tracking'] }}</strong>
                        <button type="button" aria-label="Copy tracking number" title="Copy" class="rounded p-0.5 text-[#6b6b66] hover:text-ink"
                                onclick="navigator.clipboard.writeText(this.previousElementSibling.textContent.trim()); this.title = 'Copied'">
                            <svg class="size-[0.9375rem]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/></svg>
                        </button>
                        <span class="flex-1"></span>
                        @if ($waybill['url'])
                            <a href="{{ $waybill['url'] }}" target="_blank" rel="noopener noreferrer" class="flex h-8 items-center gap-1.5 rounded-lg border border-[#d9d9d6] bg-white px-2.5 text-xs font-semibold hover:border-ink">
                                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 13h6M10 17h6"/></svg>View waybill
                            </a>
                        @endif
                    </div>
                    <dl class="grid gap-0.5">
                        @foreach (array_filter([
                            'Courier status' => $waybill['status'] ? $waybill['status'].($waybill['attempts'] ? ' · '.$waybill['attempts'].' '.\Illuminate\Support\Str::plural('attempt', $waybill['attempts']) : '') : null,
                            'Picked up' => $waybill['picked_up_at']?->timezone($tz)->format('M j, g:i A'),
                            'Delivered' => $waybill['delivered_at']?->timezone($tz)->format('M j, g:i A'),
                            'Rider · sort code' => collect([$waybill['rider'], $waybill['sort_code']])->filter()->join(' · ') ?: null,
                        ]) as $label => $value)
                            <div class="flex justify-between gap-3"><dt class="text-[#5c5c57]">{{ $label }}</dt><dd class="text-right font-medium">{{ $value }}</dd></div>
                        @endforeach
                    </dl>
                </div>
            @endif

            <dl class="grid gap-0.5 px-3 pb-3 text-[0.78125rem]">
                @foreach (array_filter([
                    'Created' => $order['created_at']?->timezone($tz)->format('M j, g:i A'),
                    'Status updated' => $order['updated_at']?->timezone($tz)->format('M j, g:i A'),
                    'Seller' => $order['seller'],
                    'Order note' => $order['note'],
                    'Print note' => $order['note_print'],
                ]) as $label => $value)
                    <div class="flex justify-between gap-3"><dt class="text-[#5c5c57]">{{ $label }}</dt><dd class="text-right">{{ $value }}</dd></div>
                @endforeach
                @if ($order['tags'])
                    <dd class="mt-1.5 flex flex-wrap gap-1">
                        @foreach ($order['tags'] as $tag)
                            <span class="rounded-full border border-[#d9d9d6] bg-white px-2 py-0.5 text-[0.6875rem] font-semibold">{{ $tag }}</span>
                        @endforeach
                    </dd>
                @endif
            </dl>
        </details>
    @endforeach
</section>
