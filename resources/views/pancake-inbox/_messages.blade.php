{{-- A batch of Pancake messages, oldest first, in Pancake's look: customer on the left in white, the page on the right in green, a day line between days, phone numbers as chips. --}}
@php
    $tz = config('segmentation.timezone');
    $phoneChip = fn (string $text) => preg_replace('/(?<![\d])((?:\+?63|0)9\d{2}[\s-]?\d{3}[\s-]?\d{4})(?![\d])/', '<span class="rounded-md bg-[#56a8e6] px-1.5 font-medium text-white">$1</span>', e($text));
    $labels = ['template' => 'Buttons message', 'ad_click' => 'Came from an ad', 'replied_message' => 'Replied to a message', 'file' => 'File', 'audio' => 'Voice message', 'video' => 'Video'];
    $lastDay = null;
@endphp
<div class="contents" data-batch data-loaded="{{ $loaded }}" data-more="{{ count($messages) >= 30 ? 1 : 0 }}">
    @foreach ($messages as $message)
        @php($at = $message['at'] ? \Carbon\CarbonImmutable::parse($message['at'], 'UTC')->timezone($tz) : null)
        @if ($at && $at->toDateString() !== $lastDay)
            @php($lastDay = $at->toDateString())
            <p class="my-1.5 self-center rounded-lg bg-[#f1eeea] px-3 py-1 text-[0.8125rem] text-[#3c4043]">{{ $at->isToday() ? 'Today' : $at->format('M j, Y') }}</p>
        @endif
        <div @class(['flex items-end gap-2', 'justify-end' => $message['from_page']])>
            @if ($message['from_page'])
                <span class="flex shrink-0 flex-col items-end text-[0.6875rem] whitespace-nowrap text-[#8a8d91]"><b class="font-medium text-[#6b7075]">{{ $message['by'] ?? 'Page' }}</b>{{ $at?->format('g:i a') }}</span>
            @endif
            <div @class(['flex max-w-[32rem] min-w-0 flex-col gap-1.5 rounded-[18px] px-3.5 py-2 text-[0.9375rem] leading-normal text-[#111] shadow-[0_1px_1px_rgb(0_0_0/0.12)]', 'bg-[#e1f5c8]' => $message['from_page'], 'bg-white' => ! $message['from_page']])>
                @if ($message['text'] !== '')
                    <p class="break-words whitespace-pre-line">{!! $phoneChip($message['text']) !!}</p>
                @endif
                @foreach ($message['attachments'] as $attachment)
                    @if (in_array($attachment['type'], ['photo', 'sticker'], true) && $attachment['url'])
                        <a href="{{ $attachment['url'] }}" target="_blank" rel="noopener noreferrer"><img src="{{ $attachment['url'] }}" alt="{{ $attachment['type'] === 'sticker' ? 'Sticker' : 'Photo' }}" loading="lazy" @class(['rounded-lg', 'max-h-24' => $attachment['type'] === 'sticker', 'max-h-60' => $attachment['type'] === 'photo'])></a>
                    @elseif ($attachment['url'])
                        <a href="{{ $attachment['url'] }}" target="_blank" rel="noopener noreferrer" class="text-xs font-semibold underline">{{ $labels[$attachment['type']] ?? ucfirst($attachment['type']) }}</a>
                    @else
                        <span class="text-xs text-[#6b7075] italic">{{ $labels[$attachment['type']] ?? ucfirst(str_replace('_', ' ', $attachment['type'])) }}</span>
                    @endif
                @endforeach
            </div>
            @unless ($message['from_page'])
                <span class="shrink-0 text-[0.6875rem] whitespace-nowrap text-[#8a8d91]">{{ $at?->format('g:i a') }}</span>
            @endunless
        </div>
    @endforeach
    @if ($messages === [] && ! ($error ?? null))
        <p class="self-center text-sm text-[#3c4043]">No messages.</p>
    @endif
</div>
