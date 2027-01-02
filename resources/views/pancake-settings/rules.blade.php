{{-- Pancake Chats → Settings → Rules: when the AI replies, taking an order, the conversation flow (one "/" shortcut per
     step), reseller or personal use, limits. --}}
@php
    $field = 'rounded-[0.625rem] border border-[#d9d9d6] bg-[#fffdf3] px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $card = 'rounded-2xl border border-line bg-white';
    $known = $teamKeywords->flip();
@endphp
<x-layouts.pancake title="Settings">
    <div class="rect-buttons flex flex-col gap-4 lg:min-h-0 lg:flex-1 lg:overflow-y-auto">
        @include('pancake-settings._header', ['current' => 'rules'])
        <form id="settings-form" method="POST" action="{{ route('pancake-chats.settings.rules.save') }}" class="grid gap-4 lg:grid-cols-2">
            @csrf @method('PUT')
            <fieldset @disabled(! $canManage) class="contents">
                <section class="{{ $card }}">
                    <div class="border-b border-line px-4 py-3"><h2 class="font-semibold">When the AI replies</h2><p class="text-xs text-muted">Only when the customer shows interest in buying</p></div>
                    <div class="flex flex-col gap-3 px-4 py-3">
                        @foreach (['interest_words' => ['Interest words: the AI answers', 'bg-[#fff4cc] text-[#5c4100]'], 'vague_words' => ['Vague: no reply', 'bg-[#f1f1ef] text-muted']] as $name => [$title, $chip])
                            <div>
                                <h3 class="mb-1.5 text-xs font-semibold text-muted">{{ $title }}</h3>
                                <div class="flex flex-wrap items-center gap-1.5" data-word-chips="{{ $name }}" data-chip-class="{{ $chip }}">
                                    @foreach ($rules[$name] as $word)
                                        <span class="flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold {{ $chip }}" data-chip>
                                            {{ $word }}<input type="hidden" name="{{ $name }}[]" value="{{ $word }}">
                                            @if ($canManage)<button type="button" class="opacity-60 hover:opacity-100" data-chip-remove aria-label="Remove {{ $word }}">×</button>@endif
                                        </span>
                                    @endforeach
                                    @if ($canManage)
                                        <input type="text" placeholder="+ Add" aria-label="Add to {{ $title }}" class="{{ $field }} h-7 w-28 text-xs" data-chip-add>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                        <p class="text-xs text-muted">A vague chat stays in the inbox for the CRA. The AI never answers product questions or complaints.</p>
                    </div>
                </section>

                <section class="{{ $card }}">
                    <div class="border-b border-line px-4 py-3"><h2 class="font-semibold">Taking an order</h2></div>
                    <div class="flex flex-col gap-3 px-4 py-3 text-sm">
                        <div class="rounded-xl bg-[#fffbeb] px-3 py-2.5">
                            <b>The AI takes an order only when both are true</b>
                            <p class="mt-1">1 · /{{ $rules['flow']['yes_offer'] ?: 'finalorderrequest' }} was sent in this chat</p>
                            <p>2 · The customer replied YES after it</p>
                        </div>
                        <p class="text-xs text-muted">A YES to the offer, or to anything else, is not an order. The AI sends the order request instead.</p>
                        @foreach ([
                            'ask_second_number' => ['Ask for a second contact number', 'Added to the address line, as CRAs do'],
                            'check_waybill' => ['Check details against the last waybill', 'Name, numbers and address side by side in Ready to order'],
                        ] as $name => [$title, $note])
                            <div class="flex items-center gap-3">
                                <div class="flex-1"><b>{{ $title }}</b><p class="text-xs text-muted">{{ $note }}</p></div>
                                @include('pancake-settings._switch', ['name' => $name, 'checked' => $rules[$name], 'disabled' => ! $canManage, 'label' => $title])
                            </div>
                        @endforeach
                    </div>
                </section>

                <section class="{{ $card }} lg:col-span-2">
                    <div class="border-b border-line px-4 py-3"><h2 class="font-semibold">Conversation flow</h2><p class="text-xs text-muted">Each step sends one of our Team "/" shortcuts. The AI only picks the step and fills the blanks</p></div>
                    <datalist id="team-keywords">@foreach ($teamKeywords as $keyword)<option value="{{ $keyword }}"></option>@endforeach</datalist>
                    <ol class="flex flex-col">
                        @foreach (\App\Support\PancakeAiRules::FLOW as $key => [$when, $does])
                            @php($keyword = $rules['flow'][$key])
                            <li class="flex flex-wrap items-center gap-3 border-t border-[#f1f1ef] px-4 py-2.5 first:border-t-0">
                                <span class="grid size-6 shrink-0 place-items-center rounded-lg bg-ink text-xs font-bold text-white">{{ $loop->iteration }}</span>
                                <div class="min-w-56 flex-1"><b class="text-sm">{{ $when }}</b><p class="text-xs text-muted">{{ $does }}</p></div>
                                <div class="flex flex-col items-end gap-0.5">
                                    <label class="flex items-center gap-1 font-mono text-sm font-bold">/<input name="flow[{{ $key }}]" value="{{ $keyword }}" list="team-keywords" aria-label="Shortcut for {{ $when }}" class="{{ $field }} h-8 w-48 font-mono"></label>
                                    @if ($keyword && ! isset($known[$keyword]))
                                        <span class="text-[0.6875rem] font-semibold text-[#b91c1c]">No Team shortcut /{{ $keyword }} yet</span>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </section>

                <section class="{{ $card }}">
                    <div class="border-b border-line px-4 py-3"><h2 class="font-semibold">Reseller or personal use</h2></div>
                    <div class="flex flex-col gap-3 px-4 py-3 text-sm">
                        <div class="flex items-center gap-3">
                            <div class="flex-1"><b>Ask customers who spent this much or more</b><p class="text-xs text-muted">Across all their orders, if they have no Reseller or Personal Use tag yet. Asked once, after the YES</p></div>
                            @include('pancake-settings._switch', ['name' => 'buyer_type_ask', 'checked' => $rules['buyer_type_ask'], 'disabled' => ! $canManage, 'label' => 'Ask reseller or personal use'])
                        </div>
                        <label class="flex items-center gap-3"><b class="flex-1">Spent at least (₱)</b><input type="number" name="buyer_type_min" min="0" value="{{ $rules['buyer_type_min'] }}" class="{{ $field }} h-9 w-32 text-right" required></label>
                        <p class="text-xs text-muted">Reply 1 tags Personal Use, 2 tags Reseller in Pancake, the same tags the Performance Deck shows.</p>
                    </div>
                </section>

                <section class="{{ $card }}">
                    <div class="border-b border-line px-4 py-3"><h2 class="font-semibold">Limits</h2></div>
                    <div class="flex flex-col gap-3 px-4 py-3 text-sm">
                        <label class="flex items-center gap-3"><b class="flex-1">Hours</b>
                            <select name="hours" class="{{ $field }} h-9">
                                @foreach (\App\Support\PancakeAiRules::HOURS as $value => $label)
                                    <option value="{{ $value }}" @selected($rules['hours'] === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="flex items-center gap-3"><b class="flex-1">AI replies a day, per page</b><input type="number" name="daily_limit" min="1" max="2000" value="{{ $rules['daily_limit'] }}" class="{{ $field }} h-9 w-24 text-right" required></label>
                        <p class="text-xs text-muted">Always on: Meta's rules (replies only within 24 hours, no message tags, no follow-ups).</p>
                    </div>
                </section>
            </fieldset>
        </form>
    </div>
</x-layouts.pancake>
