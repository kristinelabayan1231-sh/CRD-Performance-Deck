{{-- One customer's chat: header actions, steps, messages and the reply box. Conversations and the tracker's conversation panel.
     Needs: $thread, $phone, $optedOut, $canDial, $templates, $counts, $earlierUrl; optional $createOrderUrl (Ready to order),
     $optOutFacts (label => value) and $allowButton (Opted out). --}}
@php($tz = config('segmentation.timezone'))
{{-- $compact (the tracker's customer panel, whose header already has the customer and Call): small steps, and Follow-up /
     Answered / Mark reordered under the reply box --}}
@php($compact = $compact ?? false)
{{-- Compact (the customer panel's frame): as tall as its texts, up to a scroll; the frame follows its height --}}
<section aria-label="Conversation" class="flex min-w-0 flex-col">
    @if (! $thread)
        <p class="px-4 py-16 text-center text-sm text-muted">Pick a customer to see their texts.</p>
    @else
        @php($latest = $thread['latest'])
        @unless ($compact)
        @php($chatButton = 'flex h-9 items-center gap-1.5 rounded-full border border-[#d9d9d6] bg-white px-3.5 text-xs font-semibold text-ink hover:border-ink')
        {{-- The customer, with Call beside the name --}}
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3">
            @php($chatInitials = collect(preg_split('/\s+/', trim((string) $latest->customer_name)))->filter()->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('') ?: '?')
            <div class="flex min-w-0 items-center gap-3">
                <span class="grid size-11 shrink-0 place-items-center rounded-full border border-[#ffe08a] bg-[#fff4cc] text-sm font-extrabold" aria-hidden="true">{{ $chatInitials }}</span>
                <div class="min-w-0">
                    <h2 class="text-base font-bold">{{ $latest->customer_name ?: 'Customer' }}</h2>
                    <p class="mt-[3px] flex flex-wrap items-center gap-1.5 text-xs text-muted">
                        <span class="tabular-nums">{{ \App\Models\CallRecording::dialNumber($latest->phone_number) }}</span>
                        <span class="rounded-md bg-[#effcf9] px-2 py-0.5 font-bold text-[#0f766e]">{{ $latest->products }}</span>
                        <span class="rounded-md bg-[#f4f4f3] px-2 py-0.5 font-semibold">CRA {{ $latest->cra?->displayName() ?? 'none' }}</span>
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($canDial)
                    @include('sms-reminders._call-button', ['callUrl' => route('sms-reminders.conversations.call', $phone), 'customer' => $latest->customer_name, 'solid' => true])
                @endif
                {{-- Ready to order: the order, filled in from their last Pancake order --}}
                @isset($createOrderUrl)
                    <a href="{{ $createOrderUrl }}" class="flex h-9 items-center gap-1.5 rounded-full bg-brand-500 px-3.5 text-xs font-semibold text-ink hover:bg-brand-400">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M6 6h15l-1.5 9h-12zM6 6 5 3H2M9 20h.01M18 20h.01"/></svg>
                        Create order
                    </a>
                @endisset
            </div>
        </div>
        {{-- One row under it: the AI's state on the left, the customer actions on the right --}}
        @php($aiWorks = ! $optedOut && \App\Support\SmsAiSettings::worksFor($latest->cra))
        @if ($aiWorks || ! $optedOut)
        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 border-b border-line px-4 py-2.5">
            <div class="flex items-center gap-2 text-xs text-muted">
                {{-- The AI follow-up agent answers this customer until the CRA takes the chat over; never once a CRA touched it --}}
                @if ($aiWorks && \App\Services\SmsAiAgent::chatTouchedByCra($phone))
                    <span>The CRA answers this chat (she texted or answered them before)</span>
                @elseif ($aiWorks)
                    @php($takenOver = \App\Models\SmsAiTakeover::has($phone))
                    <form method="POST" action="{{ route('sms-reminders.conversations.ai-takeover', $phone) }}" class="flex items-center gap-2">
                        @csrf
                        @if ($takenOver)
                            <input type="hidden" name="back" value="1">
                            <span>You answer this chat</span>
                            <button type="submit" class="{{ $chatButton }} !border-[#c4b5fd] !bg-[#f3efff] !text-[#5b21b6]">Hand back to AI</button>
                        @else
                            <span class="rounded-lg bg-[#f3efff] px-2.5 py-1 font-bold text-[#5b21b6]">AI is handling this chat</span>
                            <button type="submit" class="{{ $chatButton }} !border-[#c4b5fd] !bg-[#f3efff] !text-[#5b21b6]">Take over</button>
                        @endif
                    </form>
                @endif
            </div>
            @unless ($optedOut)
            <div class="flex flex-wrap items-center gap-1.5">
                @if ($latest->reordered_at)
                    <form method="POST" action="{{ route('sms-reminders.conversations.reordered.undo', $phone) }}">
                        @csrf @method('DELETE')
                        <button type="submit" title="Wrong click, or the order was cancelled: their cancelled texts come back" class="{{ $chatButton }} !border-[#99e6da] !bg-[#effcf9] !text-[#0f766e]">Undo reordered</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('sms-reminders.conversations.reordered', $phone) }}">
                        @csrf
                        <button type="submit" class="{{ $chatButton }} !border-[#99e6da] !bg-[#effcf9] !text-[#0f766e]">Mark reordered</button>
                    </form>
                @endif
                @if ($thread['can_mark_ready'] && ! request()->routeIs('sms-reminders.ready.*'))
                    <form method="POST" action="{{ route('sms-reminders.conversations.ready', $phone) }}">
                        @csrf
                        <input type="hidden" name="cra" value="{{ request('cra') }}">
                        <button type="submit" title="Their reply means yes (e.g. “yes po tama po”, a Loved reaction): read it as YES so they show in Ready to order" class="{{ $chatButton }} !border-[#ffc21a] !bg-[#ffc21a] !text-[#111]"><svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M6 6h15l-1.5 9h-12zM6 6 5 3H2M9 20h.01M18 20h.01"/></svg>Mark ready to order</button>
                    </form>
                @endif
                {{-- Reserve: they'll order on a later day (Ready to order has Change day on its card instead) --}}
                @unless (request()->routeIs('sms-reminders.ready.*'))
                    @include('sms-reminders._reserve', ['latest' => $latest, 'idSuffix' => 'chat'])
                @endunless
                @include('sms-reminders._schedule-follow-up', ['phoneKey' => $phone, 'templates' => $templates, 'idSuffix' => 'chat'])
            </div>
            @endunless
        </div>
        @endif
        @endunless

        {{-- Opted out: how and when they asked to get no texts, their CRA, products and last text --}}
        @isset($optOutFacts)
            <p class="flex flex-wrap gap-x-5 gap-y-1 border-b border-line px-4 py-2.5 text-xs text-muted">
                @foreach ($optOutFacts as $label => $value)
                    <span>{{ $label }}: <b class="font-semibold text-ink">{{ $value }}</b></span>
                @endforeach
            </p>
        @endisset

        {{-- The reminder and its follow-ups, each with why it didn't bring a reorder --}}
        @if ($thread['steps'] && $compact)
            <ol class="grid grid-cols-2 gap-2 border-b border-line bg-white px-3 py-2.5 text-xs">
                @foreach ($thread['steps'] as $step)
                    <li @class(['flex items-start gap-2', 'hidden' => $loop->index > 1])>
                        <span aria-hidden="true" class="grid size-7 shrink-0 place-items-center rounded-full bg-canvas">
                            <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $loop->first ? 'M4 12 20 4l-6 16-2-6z' : 'M17 2l4 4-4 4M3 11V9a3 3 0 0 1 3-3h15M7 22l-4-4 4-4M21 13v2a3 3 0 0 1-3 3H3' }}"/></svg>
                        </span>
                        <span class="min-w-0 leading-tight"><b class="block font-semibold">{{ $step['label'] }} <span class="tabular-nums">{{ $step['day'] }}</span></b><span class="text-muted">{{ $step['state'] }}</span></span>
                    </li>
                @endforeach
            </ol>
        @elseif ($thread['steps'])
            <dl class="grid gap-2 border-b border-line bg-canvas/50 px-4 py-3 text-xs sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($thread['steps'] as $step)
                    <div class="rounded-lg bg-white px-3 py-2 shadow-sm">
                        <dt class="font-semibold">{{ $step['label'] }}: <span class="tabular-nums">{{ $step['day'] }}</span></dt>
                        @if ($step['state'] === 'Sent')
                            <dd><span class="mt-[3px] inline-flex items-center gap-[5px] rounded-md bg-[#effcf9] px-2 py-0.5 font-bold text-[#0f766e]"><svg class="size-[11px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 13 4 4L19 7"/></svg>Sent</span></dd>
                        @elseif ($step['state'] === 'Will be texted')
                            <dd><span class="mt-[3px] inline-flex items-center gap-[5px] rounded-md bg-[#fff4cc] px-2 py-0.5 font-bold text-[#8a6100]"><svg class="size-[11px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>Will be texted</span></dd>
                        @else
                            <dd class="text-muted">{{ $step['state'] }}</dd>
                        @endif
                        @if ($step['id'])
                            <dd class="mt-1">
                                <form method="POST" action="{{ route('sms-reminders.conversations.reason', $step['id']) }}" class="flex items-center gap-1">
                                    @csrf @method('PATCH')
                                    <label class="sr-only" for="reason-{{ $step['id'] }}">No reorder reason for {{ $step['label'] }}</label>
                                    <input id="reason-{{ $step['id'] }}" name="reason" value="{{ $step['reason_from'] === 'CRA' ? $step['reason'] : '' }}" maxlength="200"
                                           placeholder="{{ $step['reason'] ? 'Reply: '.$step['reason'] : 'No reorder reason' }}"
                                           onchange="this.form.submit()" class="h-7 w-full min-w-0 rounded-md border border-line px-2 text-xs">
                                </form>
                                @if ($step['reason'])
                                    <span class="mt-0.5 block text-[0.6875rem] text-muted">No reorder reason: {{ $step['reason'] }}{{ $step['reason_from'] === 'Customer' ? ' (their reply)' : '' }}</span>
                                @endif
                            </dd>
                        @endif
                    </div>
                @endforeach
            </dl>
        @endif

        <div @class(['flex flex-col gap-2.5 overflow-y-auto bg-canvas/60 px-4 py-4', 'max-h-[28rem] min-h-64' => ! $compact, 'max-h-[26rem]' => $compact]) data-chat-scroll>
            @if ($thread['earlier'])
                <a href="{{ $earlierUrl }}" class="self-center rounded-full bg-white px-3 py-1 text-xs font-semibold text-brand-700 shadow-sm hover:underline">Show earlier messages ({{ $thread['earlier'] }})</a>
            @endif
            @php($day = null)
            @foreach ($thread['items'] as $item)
                @php($itemDay = $item['at']->timezone($tz)->format('D, M j'))
                @if ($itemDay !== $day)
                    <span class="self-center rounded-full bg-white px-2.5 py-0.5 text-[0.6875rem] text-muted">{{ $itemDay }}</span>
                    @php($day = $itemDay)
                @endif
                @if ($item['type'] === 'event' && ($item['ai'] ?? false))
                    {{-- What the AI follow-up agent made of the reply --}}
                    <p class="self-center rounded-xl border border-dashed border-[#c4b5fd] bg-[#f6f3ff] px-3 py-1.5 text-center text-xs text-[#4c1d95]">{{ $item['body'] }}</p>
                @elseif ($item['type'] === 'event')
                    <p class="self-center text-center text-xs text-muted">● {{ $item['body'] }}</p>
                @else
                    <div @class(['max-w-[78%] rounded-2xl px-3 py-2 text-sm', 'self-start rounded-bl-sm bg-ink font-semibold text-white' => $item['type'] === 'in', 'self-end rounded-br-sm text-ink' => $item['type'] === 'out', 'border border-[#ddd6fe] bg-[#f3efff]' => $item['type'] === 'out' && ($item['ai'] ?? false), 'bg-[#efefec]' => $item['type'] === 'out' && ! ($item['ai'] ?? false)])>
                        <p class="whitespace-pre-line">{{ $item['body'] }}</p>
                        <p @class(['mt-1 flex items-center gap-1.5 text-[0.6875rem] font-normal', 'text-white/75' => $item['type'] === 'in', 'text-muted' => $item['type'] === 'out'])>
                            @if ($item['ai'] ?? false)<span class="rounded-full bg-brand-500 px-1.5 font-bold text-ink">AI</span>@endif
                            {{ $item['meta'] }}
                        </p>
                    </div>
                @endif
            @endforeach
        </div>

        <div @class(['border-t border-line', 'px-4 py-3' => ! $compact, 'shrink-0 px-3 py-2.5' => $compact])>
            @if ($optedOut && ($allowButton ?? false))
                {{-- Opted out tab: a plain button, confirmed first --}}
                <form method="POST" action="{{ route('sms-reminders.conversations.allow', $phone) }}" class="flex flex-wrap items-center gap-3 rounded-xl border border-[#d9d9d6] px-3.5 py-3"
                      onsubmit="return confirm(@js(($latest->customer_name ?: 'This customer').' asked not to be texted. Text them again? Their reminders for today or later go back on Today\'s texts.'))">
                    @csrf
                    <p class="min-w-56 flex-1 text-sm">Only allow texts again if the customer asked for them, for example on a call.</p>
                    <button type="submit" class="h-9 rounded-full bg-ink px-4 text-xs font-semibold text-white hover:bg-black">Allow texts again</button>
                </form>
            @elseif ($optedOut)
                <form method="POST" action="{{ route('sms-reminders.conversations.allow', $phone) }}" class="flex flex-wrap items-center justify-between gap-2">
                    @csrf
                    <p class="text-sm text-coral-700">This customer asked not to be texted: they get no texts.</p>
                    <label class="flex items-center gap-2 text-sm font-semibold">
                        <input type="checkbox" data-sms-allow="{{ $latest->customer_name }}" class="size-4.5 cursor-pointer rounded accent-brand-600">
                        Text them again
                    </label>
                </form>
            @else
                @if ($compact)
                    <form method="POST" action="{{ route('sms-reminders.conversations.text', $phone) }}" class="grid gap-2">
                        @csrf
                        @if ($templates->isNotEmpty())
                            {{-- A template fills the reply box (filled in for this customer); Write my own leaves it as typed --}}
                            <select aria-label="Template" onchange="if (this.value) { this.form.message.value = this.selectedOptions[0].dataset.body; this.form.message.focus(); }"
                                    class="h-10 w-full rounded-[0.625rem] border-0 bg-canvas px-3 text-sm focus:ring-2 focus:ring-brand-200 focus:outline-none">
                                <option value="">Write my own</option>
                                @foreach ($templates as $template)
                                    <option value="{{ $template->id }}" data-body="{{ app(\App\Services\RestockReminders::class)->fill($template->body, $latest, $latest->cra, false) }}">{{ $template->name }}</option>
                                @endforeach
                            </select>
                        @endif
                        <div class="flex items-end gap-2">
                            <label for="chat-message" class="sr-only">Reply to {{ $latest->firstName() ?: 'the customer' }}</label>
                            <textarea id="chat-message" name="message" rows="2" maxlength="480" required title="Enter sends · Shift+Enter for a new line · not counted in the daily limit"
                                      placeholder="Reply from {{ $latest->cra?->displayName() ?? 'their CRA' }}'s phone"
                                      onkeydown="if (event.key === 'Enter' && ! event.shiftKey) { event.preventDefault(); if (this.value.trim()) this.form.requestSubmit(); }"
                                      class="field-sizing-content min-h-16 max-h-72 min-w-0 flex-1 resize-y rounded-xl border border-[#d9d9d6] px-3 py-2 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ old('message') }}</textarea>
                            <button type="submit" aria-label="Send reply" title="Send" class="grid size-10 shrink-0 place-items-center rounded-full bg-brand-500 text-ink hover:bg-brand-400">
                                <svg class="size-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M4 12 20 4l-6 16-2-6z"/></svg>
                            </button>
                        </div>
                    </form>
                    <div class="mt-2 flex flex-wrap items-center gap-1.5 [&_summary]:h-9 [&_summary]:rounded-full [&_summary]:border-[#d9d9d6] [&_summary]:bg-white [&_summary]:text-ink">
                        @include('sms-reminders._schedule-follow-up', ['phoneKey' => $phone, 'templates' => $templates, 'idSuffix' => 'chat', 'label' => 'Follow-up'])
                        @if ($counts['reply'])
                            <button type="submit" form="answered-form" class="flex h-9 items-center gap-1.5 rounded-full border border-[#d9d9d6] px-3 text-xs font-semibold hover:border-ink">
                                <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/></svg>Answered
                            </button>
                        @endif
                        @if ($latest->reordered_at)
                            <button type="submit" form="reordered-undo-form" title="Wrong click, or the order was cancelled: their cancelled texts come back" class="h-9 rounded-full border border-[#d9d9d6] px-3 text-xs font-semibold hover:border-ink">Undo reordered</button>
                        @else
                            <button type="submit" form="reordered-form" class="h-9 rounded-full border border-[#d9d9d6] px-3 text-xs font-semibold hover:border-ink">Mark reordered</button>
                        @endif
                        @if ($thread['can_mark_ready'])
                            <button type="submit" form="ready-form" title="Their reply means yes (e.g. “yes po tama po”, a Loved reaction): read it as YES so they show in Ready to order" class="flex h-9 items-center gap-1.5 rounded-full border border-[#d9d9d6] px-3 text-xs font-semibold hover:border-ink"><svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M6 6h15l-1.5 9h-12zM6 6 5 3H2M9 20h.01M18 20h.01"/></svg>Mark ready to order</button>
                        @endif
                    </div>
                    <form id="reordered-form" method="POST" action="{{ route('sms-reminders.conversations.reordered', $phone) }}" hidden>@csrf</form>
                    <form id="reordered-undo-form" method="POST" action="{{ route('sms-reminders.conversations.reordered.undo', $phone) }}" hidden>@csrf @method('DELETE')</form>
                    <form id="ready-form" method="POST" action="{{ route('sms-reminders.conversations.ready', $phone) }}" hidden>@csrf<input type="hidden" name="cra" value="{{ request('cra') }}"></form>
                @else
                <form method="POST" action="{{ route('sms-reminders.conversations.text', $phone) }}" class="grid gap-2">
                    @csrf
                    <label for="chat-message" class="sr-only">Reply to {{ $latest->firstName() ?: 'the customer' }}</label>
                    <textarea id="chat-message" name="message" rows="2" maxlength="480" required
                              placeholder="Reply to {{ $latest->firstName() ?: 'the customer' }}… (sends from {{ $latest->cra?->displayName() ?? 'their CRA' }}'s phone)"
                              onkeydown="if (event.key === 'Enter' && ! event.shiftKey) { event.preventDefault(); if (this.value.trim()) this.form.requestSubmit(); }"
                              class="field-sizing-content min-h-16 max-h-72 w-full resize-y rounded-xl border border-[#d9d9d6] px-3.5 py-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ old('message') }}</textarea>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-xs text-muted">Enter sends · Shift+Enter for a new line · not counted in the daily limit</span>
                        <div class="flex items-center gap-2">
                            @if ($thread['latest'] && $counts['reply'])
                                <button type="submit" form="answered-form" class="h-9 rounded-full border border-[#d9d9d6] bg-white px-3.5 text-xs font-semibold text-ink hover:border-ink">Mark answered</button>
                            @endif
                            <button type="submit" class="h-9 rounded-full bg-ink px-5 text-sm font-semibold text-white hover:bg-black">Send</button>
                        </div>
                    </div>
                </form>
                @endif
                <form id="answered-form" method="POST" action="{{ route('sms-reminders.conversations.answered', $phone) }}" hidden>@csrf</form>
            @endif
        </div>
        <script>document.querySelector('[data-chat-scroll]')?.scrollTo(0, 1e6);</script>
    @endif
</section>
