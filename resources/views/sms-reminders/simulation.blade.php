{{-- Conversations → Simulation (super admins and CRA supervisors): a made-up chat with the AI follow-up agent. Nothing is sent. --}}
@php
    $control = 'h-10 w-full rounded-lg border border-line bg-white px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $exclusiveHeaderCra = auth()->user()->can('exclusive_leads.view') ? \App\Support\SmsSettings::exclusiveCra(auth()->user()) : null;
@endphp

<x-layouts.app title="AI Simulation">
    <div class="space-y-4">
        @if ($exclusiveHeaderCra)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'conversations', 'sub' => 'simulation', 'counts' => []])
        @else
            <header>
                <h1 class="text-xl font-semibold">{{ \App\Support\SmsSettings::exclusiveCra(auth()->user()) ? 'Exclusive Lead Tracker' : 'Segmentation Tracker' }} <span class="text-sm font-normal text-muted">· AI Simulation</span></h1>
                <p class="text-sm text-muted">Chat with the AI follow-up agent as a customer. Nothing is sent to anyone; each answer costs one AI call.</p>
            </header>
            @include('segmentation._tabs', ['openReplies' => null])
        @endif

        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral-300 bg-coral-50 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif
        @if (auth()->user()->can('sms_ai.manage') && \App\Support\SmsAiFlowSettings::hasDraft())
            <div role="status" class="rounded-lg border border-brand-200 bg-brand-50 px-4 py-3 text-sm">The AI here follows the <a href="{{ route('settings.sms-reminders.ai-flow.index') }}" class="font-semibold underline">AI conversation flow</a> draft (not published yet). CRAs’ customers still get the live flow.</div>
        @endif
        @unless (\App\Support\SmsAiSettings::hasKey())
            <div role="status" class="rounded-lg border border-line bg-white px-4 py-3 text-sm">No Claude API key yet: set <code class="rounded bg-canvas px-1">ANTHROPIC_API_KEY</code> on the server, then the AI answers here.</div>
        @endunless

        <div class="grid gap-4 lg:grid-cols-[22rem_1fr]">
            {{-- Set-up --}}
            <form method="POST" action="{{ route('sms-reminders.simulation.start') }}" class="grid content-start gap-3 rounded-xl border border-line bg-white p-4 shadow-sm">
                @csrf
                <h2 class="text-base font-semibold">New simulation</h2>
                <label class="grid gap-1.5 text-sm font-semibold">CRA (her name in texts)
                    <select name="cra_id" required class="{{ $control }} font-normal">
                        @foreach ($cras as $cra)
                            <option value="{{ $cra->id }}" @selected(old('cra_id', $simulation['cra_id'] ?? null) == $cra->id)>{{ $cra->displayName() }} · "{{ $cra->smsName() }}"</option>
                        @endforeach
                    </select>
                </label>
                <label class="grid gap-1.5 text-sm font-semibold">Customer name
                    <input name="customer_name" required maxlength="80" value="{{ old('customer_name', $simulation['customer_name'] ?? 'Maria Santos') }}" class="{{ $control }} font-normal">
                </label>
                <label class="grid gap-1.5 text-sm font-semibold">Product
                    <select name="product_id" required class="{{ $control }} font-normal">
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}" @selected(old('product_id', $simulation['product_id'] ?? null) == $product->id)>{{ $product->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="grid gap-1.5 text-sm font-semibold">Follow-up template
                    <select name="sms_template_id" class="{{ $control }} font-normal">
                        <option value="">Type my own below</option>
                        @foreach ($templates as $template)
                            <option value="{{ $template->id }}" @selected(old('sms_template_id') == $template->id)>{{ $template->name }}{{ $template->product ? ' · '.$template->product->name : '' }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="grid gap-1.5 text-sm font-semibold">Or the follow-up text
                    <span class="text-xs font-normal text-muted">Can use {first_name}, {product}, {run_out_date}, {cra_name}.</span>
                    <textarea name="body" rows="3" maxlength="480" class="rounded-lg border border-line bg-white px-3 py-2 text-sm font-normal focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ old('body', 'Hi {first_name}! Malapit na maubos ang {product} mo (~{run_out_date}). Reply YES para ma-reserve ang restock mo, o tatawagan ka ni {cra_name}.') }}</textarea>
                </label>
                <button type="submit" class="h-10 rounded-lg bg-ink px-4 text-sm font-semibold text-white hover:bg-black">Start chat</button>
            </form>

            {{-- The chat --}}
            <section aria-label="Simulated chat" class="flex min-h-[32rem] min-w-0 flex-col rounded-xl border border-line bg-white shadow-sm">
                @if (! $simulation)
                    <p class="m-auto px-4 py-16 text-center text-sm text-muted">Set up a simulation on the left to start.</p>
                @else
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3">
                        <div class="min-w-0">
                            <h2 class="text-base font-semibold">{{ $simulation['customer_name'] }} <span class="text-sm font-normal text-muted">· simulated</span></h2>
                            <p class="text-xs text-muted">{{ $simulation['product'] }} · signs as "{{ $simulation['cra_name'] }}"{{ $simulation['ordered'] ? ' · order created' : '' }}</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @unless ($simulation['ordered'])
                                <form method="POST" action="{{ route('sms-reminders.simulation.order') }}">
                                    @csrf
                                    <button type="submit" class="h-9 rounded-lg border border-[#d9d9d6] bg-white px-3 text-xs font-semibold hover:border-ink">Create order</button>
                                </form>
                            @endunless
                            <form method="POST" action="{{ route('sms-reminders.simulation.reset') }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="h-9 rounded-lg border border-[#d9d9d6] bg-white px-3 text-xs font-semibold hover:border-ink">Clear</button>
                            </form>
                        </div>
                    </div>
                    <div class="flex flex-1 flex-col gap-3 overflow-y-auto bg-canvas/60 px-4 py-4">
                        @foreach ($simulation['lines'] as $line)
                            @if ($line['from'] === 'Event')
                                <div class="self-center rounded-xl border border-dashed border-[#d9d9d6] bg-white px-3 py-2 text-center text-xs">
                                    <p class="font-semibold">{{ $line['body'] }}</p>
                                    @if ($line['meta'])<p class="mt-0.5 text-muted">{{ $line['meta'] }}</p>@endif
                                </div>
                            @else
                                @php($isCustomer = $line['from'] === 'Customer')
                                <div @class(['max-w-[78%] rounded-2xl px-3 py-2 text-sm', 'self-start rounded-bl-sm bg-ink font-semibold text-white' => $isCustomer, 'self-end rounded-br-sm bg-[#e4e4e1] text-ink' => ! $isCustomer])>
                                    <p class="whitespace-pre-line">{{ $line['body'] }}</p>
                                    <p @class(['mt-1 flex items-center justify-end gap-1.5 text-[0.6875rem] font-normal', 'text-white/75' => $isCustomer, 'text-muted' => ! $isCustomer])>
                                        @if ($line['from'] === 'CRA (AI)')<span class="rounded-full bg-brand-500 px-1.5 font-bold text-ink">AI</span>@endif
                                        {{ $line['meta'] ? $line['meta'].' · ' : '' }}{{ $line['at'] }}
                                    </p>
                                </div>
                            @endif
                        @endforeach
                    </div>
                    <form method="POST" action="{{ route('sms-reminders.simulation.message') }}" class="flex items-end gap-2 border-t border-line px-4 py-3">
                        @csrf
                        <label for="simulation-message" class="sr-only">Text as the customer</label>
                        <textarea id="simulation-message" name="body" rows="2" maxlength="480" required autofocus placeholder="Text as {{ $simulation['first_name'] ?: 'the customer' }}…"
                                  onkeydown="if (event.key === 'Enter' && ! event.shiftKey) { event.preventDefault(); if (this.value.trim()) this.form.requestSubmit(); }"
                                  class="min-w-0 flex-1 resize-y rounded-xl border border-[#d9d9d6] px-3 py-2 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none"></textarea>
                        <button type="submit" class="h-10 shrink-0 rounded-lg bg-ink px-4 text-sm font-semibold text-white hover:bg-black">Send</button>
                    </form>
                @endif
            </section>
        </div>
    </div>
</x-layouts.app>
