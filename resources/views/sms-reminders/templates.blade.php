@php
    $control = 'h-10 w-full rounded-lg border border-line bg-white px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
    $types = config('sms_reminders.customer_types');
    $template = $selected;
    // The CRA picked, kept on every link when it isn't you.
    $whose = $owner && ! $isOwn ? ['cra' => $owner->id] : [];
@endphp

<x-dynamic-component :component="request()->boolean('embed') ? 'layouts.bare' : 'layouts.app'" title="SMS Templates">
    <div @class(['space-y-4', 'p-5' => request()->boolean('embed')])>
        {{-- The Exclusive Lead Tracker's own header for an exclusive CRA's texts; nothing inside its Settings (embed) --}}
        @php($exclusiveHeaderCra = ($onExclusiveTracker = \App\Support\SmsSettings::onExclusiveTracker(auth()->user())) ? \App\Support\SmsSettings::shownCra(auth()->user()) : null)
        @if (request()->boolean('embed'))
        @elseif ($onExclusiveTracker)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'none', 'sub' => null])
        @else
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-xl font-semibold">Segmentation Tracker <span class="text-sm font-normal text-muted">· SMS Templates</span></h1>
                <p class="text-sm text-muted">{{ $isOwn ? 'Your own texts: no one else sees or changes them.' : ($owner ? $owner->displayName()."'s own texts." : 'No CRA yet.') }} Reminders: each customer gets the closest fit (product + customer type, then product, then customer type, then "Any"); your template is used even when the customer's product already ran out. With no template, the built-in default is sent, or the general text from Settings → SMS Reminders when the product already ran out. Follow-ups: each customer's automatic follow-ups use the text for the product of their last order.</p>
            </div>
        </header>
        @include('segmentation._tabs')
        @endif

        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral/60 bg-coral/10 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif
        @if (session('status'))
            <div role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-3 text-sm text-teal-700">{{ session('status') }}</div>
        @endif

        @if ($owner)
            <section aria-label="Name in texts" class="flex flex-wrap items-end gap-3 rounded-xl border border-line bg-white p-4 shadow-sm">
                @if ($cras->isNotEmpty())
                    <form method="GET" action="{{ route('sms-reminders.templates.index') }}" class="flex flex-col gap-1.5 text-sm font-semibold">
                        <label for="template-cra">CRA</label>
                        <select id="template-cra" name="cra" onchange="this.form.submit()" class="{{ $control }} w-48 font-normal">
                            @foreach ($cras as $cra)
                                <option value="{{ $cra->id }}" @selected($owner->is($cra))>{{ $cra->displayName() }}</option>
                            @endforeach
                        </select>
                        <noscript><button type="submit" class="h-10 rounded-lg border border-line px-3 text-sm">Show</button></noscript>
                    </form>
                @endif
                <form method="POST" action="{{ route('sms-reminders.templates.name', $whose) }}" class="flex flex-wrap items-end gap-2">
                    @csrf @method('PUT')
                    <label class="flex flex-col gap-1.5 text-sm font-semibold">
                        {{ $isOwn ? 'Your name in texts' : 'Name in texts' }}
                        <input type="text" name="sms_name" maxlength="60" value="{{ old('sms_name', $owner->sms_name) }}" placeholder="{{ $owner->displayName() }}" class="{{ $control }} w-56 font-normal">
                    </label>
                    <button type="submit" class="h-10 rounded-lg border border-line px-4 text-sm font-semibold hover:border-brand-400">Save name</button>
                </form>
                <p class="text-xs text-muted sm:max-w-sm">{cra_name} in a text becomes <strong class="text-ink">{{ $owner->smsName() }}</strong>. Use your code name; leave it blank to use {{ $owner->displayName() }}.</p>
            </section>
        @endif

        @if ($owner)
            {{-- First text with promos: instead of the reminder for first-time buyers and customers who ran out 30+ days ago --}}
            @php($firstTimeDefault = $firstTimes->firstWhere('product_id', null))
            <section aria-labelledby="first-time-title" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas/50 px-4 py-3">
                    <div class="max-w-3xl">
                        <h2 id="first-time-title" class="text-sm font-semibold">First text for first-time buyers</h2>
                        <p class="text-xs text-muted">Goes out instead of the product reminder to customers with only 1 order, and to customers whose product ran out {{ config('sms_reminders.lapsed_days') }}+ days ago. Repeat and VIP customers keep the normal reminder. <strong class="text-ink">{promos}</strong> becomes the promos you tick, numbered, from your Promos by product; with none in effect, the normal reminder goes instead.</p>
                    </div>
                    <a href="{{ route('sms-reminders.templates.index', $whose + ['new' => 1, 'purpose' => \App\Models\SmsTemplate::FIRST_TIME]) }}#template-form"
                       class="inline-flex h-8 items-center rounded-full border border-line bg-white px-3.5 text-xs font-semibold text-ink hover:border-ink">+ Text for a product</a>
                </header>
                <table class="w-full text-sm">
                    <thead class="text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                        <tr><th scope="col" class="px-4 py-2">Product</th><th scope="col" class="px-4 py-2">Text</th><th scope="col" class="px-4 py-2">Promos included</th><th scope="col" class="px-4 py-2"><span class="sr-only">Change</span></th></tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @unless ($firstTimeDefault)
                            <tr>
                                <td class="px-4 py-2.5 font-semibold whitespace-nowrap">All products <span class="block text-xs font-normal text-muted">Default</span></td>
                                <td class="px-4 py-2.5 text-muted">Not set: first-time buyers get the normal reminder.</td>
                                <td class="px-4 py-2.5 text-muted">—</td>
                                <td class="px-4 py-2.5 text-right whitespace-nowrap"><a href="{{ route('sms-reminders.templates.index', $whose + ['new' => 1, 'purpose' => \App\Models\SmsTemplate::FIRST_TIME]) }}#template-form" class="inline-flex h-8 items-center rounded-full border border-line bg-white px-3.5 text-xs font-semibold text-ink hover:border-ink">Set text</a></td>
                            </tr>
                        @endunless
                        @foreach ($firstTimes as $ftTemplate)
                            @php($ftPromos = $ftTemplate->product_id ? $promos->get($ftTemplate->product_id, collect())->where('is_active', true)->when($ftTemplate->promo_ids, fn ($list) => $list->whereIn('id', $ftTemplate->promo_ids)) : collect())
                            <tr @class(['opacity-60' => ! $ftTemplate->is_active])>
                                <td class="px-4 py-2.5 font-semibold whitespace-nowrap">{{ $ftTemplate->product?->name ?? 'All products' }}@if (! $ftTemplate->product_id)<span class="block text-xs font-normal text-muted">Default</span>@endif @unless ($ftTemplate->is_active)<span class="block text-xs font-normal text-muted">Off</span>@endunless</td>
                                <td class="px-4 py-2.5">{{ \Illuminate\Support\Str::limit($ftTemplate->body, 140) }}</td>
                                <td class="px-4 py-2.5">
                                    @if (! $ftTemplate->hasPromos())
                                        <span class="text-xs text-muted">No {promos} in the text</span>
                                    @elseif (! $ftTemplate->product_id)
                                        <span class="rounded-full border border-line bg-canvas px-2 py-0.5 text-xs font-semibold">All in effect</span>
                                    @else
                                        <span class="flex flex-wrap gap-1">
                                            @forelse ($ftPromos as $ftPromo)
                                                <span class="rounded-full border border-brand-200 bg-brand-50 px-2 py-0.5 text-xs font-semibold">{{ $ftPromo->name }}</span>
                                            @empty
                                                <span class="text-xs text-coral-700">None in effect: the normal reminder goes</span>
                                            @endforelse
                                        </span>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-right whitespace-nowrap"><a href="{{ route('sms-reminders.templates.index', $whose + ['template' => $ftTemplate->id]) }}#template-form" class="inline-flex h-8 items-center rounded-full border border-line bg-white px-3.5 text-xs font-semibold text-ink hover:border-ink">Edit</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>

            {{-- Follow-up by product: the text each product's customers get in their automatic follow-ups --}}
            @php($setCount = $followUps->filter(fn ($row) => $row['template'])->count())
            <section aria-labelledby="follow-up-products-title" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas/50 px-4 py-3">
                    <div>
                        <h2 id="follow-up-products-title" class="text-sm font-semibold">Follow-up text by product</h2>
                        <p class="text-xs text-muted">A customer's automatic follow-ups (day 3, 7 and 14) use the text for the product of their last order. No text set: the built-in follow-up goes out. Add <strong class="text-ink">{promos}</strong> to a follow-up to list the promos you tick.</p>
                    </div>
                    <span class="text-xs text-muted tabular-nums">{{ $setCount }} of {{ $followUps->count() }} products set</span>
                </header>
                <table class="w-full text-sm">
                    <thead class="text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                        <tr><th scope="col" class="px-4 py-2">Product</th><th scope="col" class="px-4 py-2">Follow-up text</th><th scope="col" class="px-4 py-2"><span class="sr-only">Change</span></th></tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($followUps as ['product' => $fuProduct, 'template' => $fuTemplate])
                            <tr>
                                <td class="px-4 py-2.5 font-semibold whitespace-nowrap">{{ $fuProduct->name }}</td>
                                <td @class(['px-4 py-2.5', 'text-muted' => ! $fuTemplate])>{{ $fuTemplate ? \Illuminate\Support\Str::limit($fuTemplate->body, 140) : 'Built-in: "'.\Illuminate\Support\Str::limit(config('sms_reminders.follow_up_body'), 70).'"' }}</td>
                                <td class="px-4 py-2.5 text-right whitespace-nowrap">
                                    <a href="{{ route('sms-reminders.templates.index', $whose + ($fuTemplate ? ['template' => $fuTemplate->id] : ['new' => 1, 'purpose' => \App\Models\SmsTemplate::FOLLOW_UP, 'product' => $fuProduct->id])) }}#template-form"
                                       class="inline-flex h-8 items-center rounded-full border border-line bg-white px-3.5 text-xs font-semibold text-ink hover:border-ink">{{ $fuTemplate ? 'Edit' : 'Set text' }}</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif

        @if ($owner)
            {{-- Promos by product: the CRA's own promos, and which the AI agent may offer (SmsPromoController) --}}
            @php($promoInEffect = $promos->flatten()->where('is_active', true))
            @php($promoField = 'h-10 w-full rounded-lg border border-line bg-white px-3 text-sm font-normal focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none')
            @php($addingFor = old('promo_id') ? null : (int) old('product_id'))
            <section id="promos" aria-labelledby="promos-title" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas/50 px-4 py-3">
                    <div>
                        <h2 id="promos-title" class="text-sm font-semibold">Promos by product</h2>
                        <p class="text-xs text-muted">{{ $isOwn ? 'Your own promos: other CRAs have theirs.' : $owner->displayName()."'s own promos." }} When a customer says yes to a follow-up, the AI offers only the promos <strong class="text-ink">In effect</strong> for the product of their last order.</p>
                    </div>
                    <span class="text-xs text-muted tabular-nums">{{ $promoInEffect->count() }} in effect · {{ $promoInEffect->pluck('product_id')->unique()->count() }} of {{ $products->count() }} products</span>
                </header>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[56rem] text-sm">
                        <thead class="text-left text-[0.6875rem] font-semibold tracking-wide text-muted uppercase">
                            <tr>
                                <th scope="col" class="w-52 px-4 py-2">Product</th>
                                <th scope="col" class="px-4 py-2">Promo</th>
                                <th scope="col" class="w-28 px-4 py-2">Price</th>
                                <th scope="col" class="w-24 px-4 py-2">Bottles</th>
                                <th scope="col" class="w-32 px-4 py-2">In effect</th>
                                <th scope="col" class="w-40 px-4 py-2"><span class="sr-only">Change</span></th>
                            </tr>
                        </thead>
                        @foreach ($products as $promoProduct)
                            @php($productPromos = $promos->get($promoProduct->id, collect()))
                            <tbody class="border-t border-line">
                                @forelse ($productPromos as $promo)
                                    <tr @class(['bg-brand-50' => $promo->is_active])>
                                        @if ($loop->first)
                                            <th scope="rowgroup" rowspan="{{ $productPromos->count() * 2 }}" class="bg-white px-4 py-2.5 text-left align-top font-semibold whitespace-nowrap">{{ $promoProduct->name }}</th>
                                        @endif
                                        <td class="px-4 py-2 font-medium">{{ $promo->name }}</td>
                                        <td class="px-4 py-2 font-semibold tabular-nums">₱{{ number_format($promo->price) }}</td>
                                        <td class="px-4 py-2 tabular-nums">{{ $promo->quantity }}</td>
                                        <td class="px-4 py-2">
                                            <form method="POST" action="{{ route('sms-reminders.templates.promos.toggle', [$promo] + $whose) }}" class="flex items-center gap-2">
                                                @csrf @method('PATCH')
                                                <button type="submit" role="switch" aria-checked="{{ $promo->is_active ? 'true' : 'false' }}" aria-label="In effect: {{ $promo->name }}"
                                                        @class(['relative h-[22px] w-[38px] shrink-0 rounded-full transition', 'bg-ink' => $promo->is_active, 'bg-[#d9d9d6]' => ! $promo->is_active])>
                                                    <span @class(['absolute top-[3px] size-4 rounded-full bg-white shadow transition-all', 'left-[19px]' => $promo->is_active, 'left-[3px]' => ! $promo->is_active])></span>
                                                </button>
                                                <span @class(['text-xs font-semibold', 'text-ink' => $promo->is_active, 'text-muted' => ! $promo->is_active])>{{ $promo->is_active ? 'On' : 'Off' }}</span>
                                            </form>
                                        </td>
                                        <td class="px-4 py-2">
                                            <div class="flex justify-end gap-1.5">
                                                <button type="button" data-promo-toggle="promo-edit-{{ $promo->id }}" aria-expanded="{{ (int) old('promo_id') === $promo->id ? 'true' : 'false' }}" aria-controls="promo-edit-{{ $promo->id }}"
                                                        class="inline-flex h-7 items-center rounded-full border border-line bg-white px-2.5 text-xs font-semibold text-ink hover:border-ink">Edit</button>
                                                <form method="POST" action="{{ route('sms-reminders.templates.promos.destroy', [$promo] + $whose) }}" onsubmit="return confirm('Delete this promo?')">
                                                    @csrf @method('DELETE')
                                                    <button type="submit" aria-label="Delete {{ $promo->name }}" class="inline-flex h-7 items-center rounded-full border border-line bg-white px-2 text-coral-700 hover:border-coral">
                                                        <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr id="promo-edit-{{ $promo->id }}" @if ((int) old('promo_id') !== $promo->id) hidden @endif>
                                        <td colspan="5" class="px-4 pb-3">
                                            @include('sms-reminders._promo-form', ['action' => route('sms-reminders.templates.promos.update', [$promo] + $whose), 'method' => 'PUT', 'promo' => $promo, 'productId' => $promoProduct->id, 'field' => $promoField, 'formId' => 'promo-edit-'.$promo->id])
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <th scope="rowgroup" class="w-52 px-4 py-2.5 text-left align-top font-semibold whitespace-nowrap">{{ $promoProduct->name }}</th>
                                        <td colspan="5" class="px-4 py-2.5 text-sm text-muted">No promos yet.</td>
                                    </tr>
                                @endforelse
                                @if ($productPromos->isNotEmpty() && $productPromos->doesntContain('is_active', true))
                                    <tr><td></td><td colspan="5" class="px-4 pb-2"><p class="rounded-lg border border-brand-200 bg-brand-50 px-2.5 py-1.5 text-xs text-ink">Nothing in effect: the AI skips promos and asks if they'll order the same as their last order.</p></td></tr>
                                @endif
                                <tr>
                                    <td></td>
                                    <td colspan="5" class="px-4 pb-3">
                                        <div class="flex justify-end">
                                            <button type="button" data-promo-toggle="promo-add-{{ $promoProduct->id }}" aria-expanded="{{ $addingFor === $promoProduct->id ? 'true' : 'false' }}" aria-controls="promo-add-{{ $promoProduct->id }}"
                                                    class="inline-flex h-8 items-center gap-1.5 rounded-full border border-line bg-white px-3.5 text-xs font-semibold text-ink hover:border-ink">
                                                <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>Add promo
                                            </button>
                                        </div>
                                        <div id="promo-add-{{ $promoProduct->id }}" class="mt-2" @if ($addingFor !== $promoProduct->id) hidden @endif>
                                            @include('sms-reminders._promo-form', ['action' => route('sms-reminders.templates.promos.store', $whose), 'method' => 'POST', 'promo' => null, 'productId' => $promoProduct->id, 'field' => $promoField, 'formId' => 'promo-add-'.$promoProduct->id])
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        @endforeach
                    </table>
                </div>
                <p class="border-t border-line px-4 py-2.5 text-xs text-muted">Price is the total the customer pays for the promo; Bottles is how many go in the order. Shipping and the COD total come in the order confirmation.</p>
            </section>

            {{-- Promo message: what the AI agent sends with the promos in effect ({promos}) --}}
            <section aria-labelledby="promo-message-title" class="flex flex-col gap-4 lg:flex-row lg:items-start">
                <form method="POST" action="{{ route('sms-reminders.templates.promo-message', $whose) }}" class="min-w-0 flex-1 space-y-4 rounded-xl border border-line bg-white p-5 shadow-sm">
                    @csrf @method('PUT')
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 id="promo-message-title" class="text-base font-semibold">Promo message</h2>
                            <p class="text-xs text-muted">The AI sends this when a customer says yes to a follow-up. {promos} becomes the list of promos in effect for their product, numbered so they can reply 1, 2…</p>
                        </div>
                        <span class="rounded-full border border-line px-2.5 py-0.5 text-[0.6875rem] font-semibold">Sent by the AI agent</span>
                    </div>
                    <div class="space-y-2">
                        <label for="promo-body" class="text-sm font-semibold">Message</label>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="text-xs text-muted">Insert:</span>
                            @foreach (['{first_name}' => "Customer's first name", '{product}' => 'The product of their last order', '{promos}' => 'Your promos in effect for it, numbered', '{cra_name}' => 'Your name in texts'] as $placeholder => $meaning)
                                <button type="button" data-promo-insert="{{ $placeholder }}" title="{{ $meaning }}"
                                        class="rounded-full border border-brand-200 bg-brand-50 px-2.5 py-1 text-xs font-semibold text-brand-700 hover:border-brand-400">{{ $placeholder }}</button>
                            @endforeach
                        </div>
                        <textarea id="promo-body" name="promo_body" rows="6" required maxlength="480"
                                  class="w-full rounded-lg border border-line bg-white px-3 py-2.5 text-sm leading-relaxed focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ old('promo_body', $promoBody) }}</textarea>
                        <p class="text-xs text-muted">Prices go out as P899: the ₱ sign would cut every SMS to 70 characters.</p>
                        <p id="promo-count" class="text-sm font-semibold" aria-live="polite"></p>
                    </div>
                    <div class="flex flex-wrap justify-end gap-2">
                        <button type="button" id="promo-default" class="h-10 rounded-lg border border-line px-4 text-sm font-semibold hover:border-brand-400">Use the default</button>
                        <button type="submit" class="h-10 rounded-lg bg-brand-600 px-5 text-sm font-semibold text-white hover:bg-brand-700">Save message</button>
                    </div>
                </form>

                <aside aria-label="Promo message preview" class="space-y-3 rounded-xl border border-line bg-white p-5 shadow-sm lg:w-80 lg:shrink-0">
                    <h2 class="text-xs font-semibold tracking-wide text-muted uppercase">Preview</h2>
                    <label class="flex flex-col gap-1.5 text-xs font-semibold">
                        Customer's product
                        <select id="promo-preview-product" class="{{ $control }} font-normal">
                            @foreach ($products as $previewProduct)
                                <option value="{{ $previewProduct->id }}" @selected($products->first(fn ($candidate) => $promoInEffect->contains('product_id', $candidate->id))?->id === $previewProduct->id)>{{ $previewProduct->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="space-y-2 rounded-2xl bg-canvas p-4">
                        <p class="max-w-[85%] rounded-2xl rounded-bl-md border border-line bg-white px-3 py-2 text-sm">Opo, order ako ulit</p>
                        <p id="promo-preview" class="ml-auto max-w-[95%] rounded-2xl rounded-br-md bg-brand-600 px-3.5 py-2.5 text-sm leading-relaxed whitespace-pre-line text-white"></p>
                    </div>
                    <p id="promo-preview-note" class="text-xs text-muted"></p>
                </aside>
            </section>
        @endif

        <div class="flex flex-col gap-4 lg:flex-row lg:items-start">
            <section aria-label="Templates" class="overflow-hidden rounded-xl border border-line bg-white shadow-sm lg:w-80 lg:shrink-0">
                <div class="border-b border-line p-3">
                    <a href="{{ route('sms-reminders.templates.index', $whose + ['new' => 1]) }}" class="flex h-10 items-center justify-center gap-2 rounded-lg bg-brand-600 text-sm font-semibold text-white hover:bg-brand-700">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>New template
                    </a>
                </div>
                @forelse ($templates as $item)
                    <a href="{{ route('sms-reminders.templates.index', $whose + ['template' => $item->id]) }}" @if ($template?->is($item)) aria-current="true" @endif
                       @class(['block border-b border-line px-4 py-3 last:border-b-0', 'bg-brand-50' => $template?->is($item), 'hover:bg-canvas' => ! $template?->is($item)])>
                        <span class="flex items-center justify-between gap-2">
                            <span class="font-semibold">{{ $item->name }}</span>
                            @unless ($item->is_active)
                                <span class="rounded-full bg-canvas px-2 py-0.5 text-[0.6875rem] font-semibold text-muted">Off</span>
                            @endunless
                        </span>
                        <span class="text-xs text-muted">{{ match ($item->purpose) { \App\Models\SmsTemplate::FOLLOW_UP => 'Follow-up', \App\Models\SmsTemplate::FIRST_TIME => 'First text with promos', \App\Models\SmsTemplate::RESERVE => 'Reserve', default => 'Reminder' } }} · {{ $item->product?->name ?? 'Any product' }} · {{ $item->customerTypeLabel() }}</span>
                    </a>
                @empty
                    <p class="px-4 py-6 text-sm text-muted">No templates yet: {{ $isOwn ? 'your' : 'these' }} customers get the built-in default until {{ $isOwn ? 'you add' : 'one is added' }}.</p>
                @endforelse
            </section>

            <form method="POST" action="{{ $template ? route('sms-reminders.templates.update', $template) : route('sms-reminders.templates.store', $whose) }}"
                  class="min-w-0 flex-1 space-y-4 rounded-xl border border-line bg-white p-5 shadow-sm" id="template-form">
                @csrf
                @if ($template) @method('PUT') @endif
                <h2 class="text-base font-semibold">{{ $template ? 'Edit template' : 'New template' }}</h2>

                <label class="flex flex-col gap-1.5 text-sm font-semibold">
                    Template name
                    <input type="text" name="name" required maxlength="100" value="{{ old('name', $template?->name ?? ($preset['product'] && $preset['purpose'] === \App\Models\SmsTemplate::FOLLOW_UP ? $preset['product']->name.' · follow-up' : null)) }}" placeholder="e.g. Clear Sight · Repeat" class="{{ $control }} font-normal">
                </label>

                <label class="flex flex-col gap-1.5 text-sm font-semibold">
                    Used for
                    <select name="purpose" class="{{ $control }} font-normal" data-purpose>
                        @foreach (\App\Models\SmsTemplate::PURPOSES as $value => $purposeLabel)
                            <option value="{{ $value }}" @selected(old('purpose', $template?->purpose ?? $preset['purpose'] ?? \App\Models\SmsTemplate::REMINDER) === $value)>{{ $purposeLabel }}</option>
                        @endforeach
                    </select>
                    <span class="text-xs font-normal text-muted">Reminders go out on the customer's reminder day; the first text with promos instead of it to first-time buyers and customers who ran out {{ config('sms_reminders.lapsed_days') }}+ days ago; follow-ups on day 3, 7 and 14, for the product of their last order. Every active template can also be picked from the Text button's dropdown.</span>
                </label>

                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="flex flex-col gap-1.5 text-sm font-semibold">
                        Product
                        <select name="product_id" class="{{ $control }} font-normal" data-preview-product>
                            <option value="">Any product</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}" @selected((int) old('product_id', $template?->product_id ?? $preset['product']?->id) === $product->id)>{{ $product->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex flex-col gap-1.5 text-sm font-semibold">
                        Customer type
                        <select name="customer_type" class="{{ $control }} font-normal">
                            <option value="">Any customer</option>
                            @foreach ($types as $key => $label)
                                <option value="{{ $key }}" @selected(old('customer_type', $template?->customer_type) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>

                <div class="space-y-2">
                    <label for="body" class="text-sm font-semibold">Message</label>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="text-xs text-muted">Insert:</span>
                        @foreach (config('sms_reminders.placeholders') as $placeholder => $meaning)
                            <button type="button" data-insert="{{ $placeholder }}" title="{{ $meaning }}"
                                    class="rounded-full border border-brand-200 bg-brand-50 px-2.5 py-1 text-xs font-semibold text-brand-700 hover:border-brand-400">{{ $placeholder }}</button>
                        @endforeach
                    </div>
                    <textarea id="body" name="body" rows="5" required maxlength="480"
                              class="w-full rounded-lg border border-line bg-white px-3 py-2.5 text-sm leading-relaxed focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">{{ old('body', $template?->body ?? config(match ($preset['purpose']) { \App\Models\SmsTemplate::FOLLOW_UP => 'sms_reminders.follow_up_body', \App\Models\SmsTemplate::FIRST_TIME => 'sms_reminders.first_time_body', \App\Models\SmsTemplate::RESERVE => 'sms_reminders.reserve_body', default => 'sms_reminders.default_body' })) }}</textarea>
                    <p class="text-xs text-muted">"{{ config('sms_reminders.opt_out_line') }}" is added to the end when the message doesn't mention STOP.</p>
                    <p id="char-count" class="text-sm font-semibold" aria-live="polite"></p>
                </div>

                {{-- {promos}: which of the product's promos the text lists (none ticked = all in effect) --}}
                @php($tickedPromos = array_map('intval', old('promo_ids', $template?->promo_ids ?? [])))
                <fieldset id="promo-ticks" class="space-y-2" @if (! str_contains(old('body', $template?->body ?? ''), '{promos}') && $preset['purpose'] !== \App\Models\SmsTemplate::FIRST_TIME) hidden @endif>
                    <legend class="text-sm font-semibold">Promos to include</legend>
                    <p data-promo-any class="text-xs text-muted">For any product, {promos} lists all your promos in effect for the customer's product. Pick a product to choose which.</p>
                    @foreach ($promos as $promoProductId => $productPromos)
                        @foreach ($productPromos as $tickPromo)
                            <label data-promo-product="{{ $promoProductId }}" data-promo-name="{{ $tickPromo->name }}" data-promo-price="{{ $tickPromo->priceForText() }}" data-promo-on="{{ $tickPromo->is_active ? 1 : 0 }}"
                                   @class(['flex items-center gap-2.5 rounded-lg border border-line px-3 py-2 text-sm', 'opacity-60' => ! $tickPromo->is_active])>
                                <input type="checkbox" name="promo_ids[]" value="{{ $tickPromo->id }}" @checked(in_array($tickPromo->id, $tickedPromos, true)) @disabled(! $tickPromo->is_active) class="size-4 rounded accent-brand-600">
                                <span class="flex-1 font-semibold">{{ $tickPromo->name }}</span>
                                <span class="tabular-nums">{{ $tickPromo->priceForText() }}</span>
                                <span @class(['rounded-full px-2 py-0.5 text-[0.6875rem] font-semibold', 'bg-teal/15 text-teal-700' => $tickPromo->is_active, 'bg-canvas text-muted' => ! $tickPromo->is_active])>{{ $tickPromo->is_active ? 'In effect' : 'Off' }}</span>
                            </label>
                        @endforeach
                    @endforeach
                    <p data-promo-none class="text-xs text-coral-700" hidden>No promos for this product yet: add them in Promos by product above. Until one is in effect, this text isn't used.</p>
                    <p class="text-xs text-muted">Only promos in effect can be ticked. None ticked: all in effect are listed. If a ticked promo is switched off, the text leaves it out.</p>
                </fieldset>

                <label class="flex items-center gap-2.5 text-sm">
                    <input type="hidden" name="is_active" value="0">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $template?->is_active ?? true)) class="size-4.5 rounded accent-brand-600">
                    Use this template
                </label>

                <div class="flex flex-wrap justify-end gap-2">
                    @if ($template)
                        <button type="submit" form="delete-template" class="h-10 rounded-lg border border-line px-4 text-sm font-semibold text-coral-700 hover:border-coral">Delete</button>
                    @endif
                    <button type="submit" class="h-10 rounded-lg bg-brand-600 px-5 text-sm font-semibold text-white hover:bg-brand-700">Save template</button>
                </div>
            </form>
            @if ($template)
                <form method="POST" action="{{ route('sms-reminders.templates.destroy', $template) }}" id="delete-template" onsubmit="return confirm('Delete this template?')">
                    @csrf @method('DELETE')
                </form>
            @endif

            <aside aria-label="Preview" class="space-y-3 rounded-xl border border-line bg-white p-5 shadow-sm lg:w-80 lg:shrink-0">
                <h2 class="text-xs font-semibold tracking-wide text-muted uppercase">Preview</h2>
                <div class="rounded-2xl bg-canvas p-4">
                    <p id="preview" class="ml-auto max-w-[95%] rounded-2xl rounded-br-md bg-brand-600 px-3.5 py-2.5 text-sm leading-relaxed whitespace-pre-line text-white"></p>
                </div>
                <p class="text-xs text-muted">Sample: Maria, run-out date 27 Nov, {{ $owner?->smsName() ?? 'Anna' }}.</p>
            </aside>
        </div>
    </div>

    <script>
        (() => {
            const body = document.getElementById('body');
            const product = document.querySelector('[data-preview-product]');
            const preview = document.getElementById('preview');
            const count = document.getElementById('char-count');
            const optOut = @js(config('sms_reminders.opt_out_line'));
            const longest = @js($products->pluck('name')->sortByDesc(fn ($name) => mb_strlen($name))->first() ?? 'Product');
            const gsm = /^[\n\r\x20-\x7E£¥èéùìòÇØøÅåÆæßÉÄÖÑÜäöñüà§¡¿€]*$/;

            const ticks = document.getElementById('promo-ticks');
            const purpose = document.querySelector('[data-purpose]');
            // {promos}: the ticked promos of the product picked (all in effect when none are ticked), numbered.
            const promoLines = () => {
                const rows = Array.from(ticks.querySelectorAll('[data-promo-product]')).filter((row) => row.dataset.promoProduct === product.value && row.dataset.promoOn === '1');
                const ticked = rows.filter((row) => row.querySelector('input').checked);
                return (ticked.length ? ticked : rows).map((row, index) => `${index + 1}) ${row.dataset.promoName} - ${row.dataset.promoPrice}`).join('\n');
            };
            const fill = (text, name) => {
                const filled = text.replaceAll('{first_name}', 'Maria').replaceAll('{product}', name)
                    .replaceAll('{run_out_date}', '27 Nov').replaceAll('{reserved_on}', 'Dec 14').replaceAll('{cra_name}', @js($owner?->smsName() ?? 'Anna'))
                    .replaceAll('{promos}', product.value ? promoLines() : '1) 2 Bottles - P799\n2) 3 + 2 Free - P999').trim();
                return /stop/i.test(filled) ? filled : `${filled} ${optOut}`;
            };
            const showTicks = () => {
                ticks.hidden = ! body.value.includes('{promos}') && purpose.value !== @js(\App\Models\SmsTemplate::FIRST_TIME);
                const rows = ticks.querySelectorAll('[data-promo-product]');
                rows.forEach((row) => { row.hidden = row.dataset.promoProduct !== product.value; });
                ticks.querySelector('[data-promo-any]').hidden = product.value !== '';
                ticks.querySelector('[data-promo-none]').hidden = product.value === '' || Array.from(rows).some((row) => ! row.hidden);
            };

            const refresh = () => {
                showTicks();
                const name = product.selectedIndex > 0 ? product.options[product.selectedIndex].text : longest;
                preview.textContent = fill(body.value, name);
                const longestText = fill(body.value, product.selectedIndex > 0 ? name : longest);
                const limit = gsm.test(longestText) ? 160 : 70;
                const parts = Math.ceil(longestText.length / limit) || 1;
                count.textContent = `${longestText.length} / ${limit} characters · ${parts} SMS` + (limit === 70 ? ' — an emoji or special character cuts one SMS to 70 characters' : '') + (parts > 1 ? ' — shorten it to keep it to one text' : '');
                count.className = 'text-sm font-semibold ' + (parts > 1 ? 'text-coral-700' : 'text-brand-700');
            };

            document.querySelectorAll('[data-insert]').forEach((button) => button.addEventListener('click', () => {
                const at = body.selectionStart ?? body.value.length;
                body.value = body.value.slice(0, at) + button.dataset.insert + body.value.slice(body.selectionEnd ?? at);
                body.focus();
                body.selectionStart = body.selectionEnd = at + button.dataset.insert.length;
                refresh();
            }));
            body.addEventListener('input', refresh);
            product.addEventListener('change', refresh);
            purpose.addEventListener('change', refresh);
            ticks.addEventListener('change', refresh);
            refresh();
        })();
    </script>

    @if ($owner)
        <script>
            (() => {
                // Add promo / Edit / Cancel open and close their form.
                document.querySelectorAll('[data-promo-toggle]').forEach((button) => button.addEventListener('click', () => {
                    const target = document.getElementById(button.dataset.promoToggle);
                    target.hidden = ! target.hidden;
                    document.querySelectorAll(`[aria-controls="${target.id}"]`).forEach((opener) => opener.setAttribute('aria-expanded', String(! target.hidden)));
                    if (! target.hidden) {
                        target.querySelector('input[name="name"]')?.focus();
                    }
                }));

                // Promo message: preview with the promos in effect for the product picked, and the SMS count.
                const body = document.getElementById('promo-body');
                const product = document.getElementById('promo-preview-product');
                const preview = document.getElementById('promo-preview');
                const note = document.getElementById('promo-preview-note');
                const count = document.getElementById('promo-count');
                const defaultBody = @js(config('sms_reminders.promo_body'));
                const craName = @js($owner->smsName());
                const inEffect = @js($promoInEffect->groupBy('product_id')->map(fn ($list) => $list->map(fn ($promo) => ['name' => $promo->name, 'price' => $promo->priceForText()])->values()));
                const gsm = /^[\n\r\x20-\x7E£¥èéùìòÇØøÅåÆæßÉÄÖÑÜäöñüà§¡¿€]*$/;
                const lines = (list) => list.map((promo, index) => `${index + 1}) ${promo.name} - ${promo.price}`).join('\n');
                const fill = (name, list) => body.value.replaceAll('{first_name}', 'Maria').replaceAll('{product}', name)
                    .replaceAll('{cra_name}', craName).replaceAll('{promos}', lines(list)).trim();

                const refresh = () => {
                    const list = inEffect[product.value] ?? [];
                    const name = product.options[product.selectedIndex]?.text ?? '';
                    preview.hidden = list.length === 0;
                    preview.textContent = fill(name, list);
                    note.textContent = list.length
                        ? `Sample: Maria, ${craName}. Then the AI sends the order confirmation for the promo they pick.`
                        : `No promo in effect for ${name}: the AI skips this message and asks if they'll order the same as their last order.`;

                    // The longest message any product would send.
                    const longest = Array.from(product.options).map((option) => fill(option.text, inEffect[option.value] ?? []))
                        .reduce((a, b) => (b.length > a.length ? b : a), fill(name, list));
                    const single = gsm.test(longest) ? 160 : 70;
                    const parts = longest.length <= single ? 1 : Math.ceil(longest.length / (single === 160 ? 153 : 67));
                    count.textContent = `${longest.length} characters at most · ${parts} SMS` + (single === 70 ? ' — a special character cuts each SMS to 70 characters' : '')
                        + (body.value.includes('{promos}') ? '' : ' — add {promos}, where the promos go');
                    count.className = 'text-sm font-semibold ' + (parts > 2 || ! body.value.includes('{promos}') ? 'text-coral-700' : 'text-brand-700');
                };

                document.querySelectorAll('[data-promo-insert]').forEach((button) => button.addEventListener('click', () => {
                    const at = body.selectionStart ?? body.value.length;
                    body.value = body.value.slice(0, at) + button.dataset.promoInsert + body.value.slice(body.selectionEnd ?? at);
                    body.focus();
                    body.selectionStart = body.selectionEnd = at + button.dataset.promoInsert.length;
                    refresh();
                }));
                document.getElementById('promo-default').addEventListener('click', () => { body.value = defaultBody; refresh(); });
                body.addEventListener('input', refresh);
                product.addEventListener('change', refresh);
                refresh();
            })();
        </script>
    @endif
</x-dynamic-component>
