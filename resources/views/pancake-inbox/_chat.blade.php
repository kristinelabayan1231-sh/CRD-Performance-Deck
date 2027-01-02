{{-- One Pancake chat, read only: the latest messages from Pancake (Older messages for the ones before), Reply in Pancake. --}}
<header class="flex items-center gap-3 border-b border-line bg-white px-4 py-3">
    <div class="min-w-0 flex-1">
        <h2 class="truncate font-semibold">{{ $conversation->customer_name ?: 'Customer' }}</h2>
        <p class="truncate text-xs text-muted">{{ $pageName ?? 'Page' }} · <span class="tabular-nums">0{{ $conversation->phone_key }}</span></p>
    </div>
    @if ($conversation->openReady)
        <a href="{{ route('pancake-chats.ready.index', ['r' => $conversation->openReady->id]) }}" class="flex h-9 shrink-0 items-center rounded-lg bg-[#fff4cc] px-3 text-xs font-bold text-[#5c4100]">On Ready to Order</a>
    @else
        <form method="POST" action="{{ route('pancake-chats.ready.mark', $conversation) }}">
            @csrf
            <button type="submit" class="flex h-9 shrink-0 items-center rounded-lg bg-[#ffc21a] px-3 text-xs font-bold text-ink hover:bg-[#ffd95c]">Mark ready to order</button>
        </form>
    @endif
    <a href="{{ $pancakeUrl }}" target="_blank" rel="noopener noreferrer" class="flex h-9 shrink-0 items-center gap-1.5 rounded-lg bg-ink px-3 text-xs font-semibold text-white hover:bg-black">
        Reply in Pancake
        <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M7 17 17 7M9 7h8v8"/></svg>
    </a>
</header>
<div class="min-h-0 flex-1 overflow-y-auto px-4 py-4 [font-family:Roboto,'Segoe_UI',Helvetica,Arial,sans-serif]" data-scroll>
    @if ($error)
        <p class="mx-auto max-w-md rounded-lg bg-[#fdf1e7] px-3 py-2 text-sm text-[#3c2a1a]">{{ $error }}</p>
    @else
        <div class="mb-2 text-center" data-older-wrap @if (count($messages) < 30) hidden @endif>
            <button type="button" data-older="{{ route('pancake-chats.chat', $conversation) }}" class="rounded-lg bg-[#f1eeea] px-3 py-1 text-xs font-semibold text-[#3c4043] hover:bg-white">Older messages</button>
        </div>
        <div class="flex flex-col gap-2" data-messages>
            @include('pancake-inbox._messages')
        </div>
    @endif
</div>
<footer class="border-t border-line bg-white px-4 py-2 text-xs text-muted">Read only for now: replies are sent in Pancake.</footer>
