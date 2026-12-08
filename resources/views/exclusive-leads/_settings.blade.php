{{-- Settings, in sections picked on the left: for managers Limits ($canSetLimits), Trackers ($settingsCras) and every
     CRA's Buddy system ($buddyCras); for a CRA their own buddy accounts; for everyone who texts for this CRA
     ($settingsTexts) Templates and Schedule, their own pages loaded in a frame. --}}
@php($button = 'flex h-9 cursor-pointer list-none items-center rounded-lg border border-line bg-white px-3 text-sm font-semibold hover:border-brand-400 hover:text-brand-600 [&::-webkit-details-marker]:hidden')
<dialog id="exclusive-settings" aria-labelledby="exclusive-settings-title" class="m-auto w-[min(72rem,calc(100%-2rem))] rounded-2xl p-0 shadow-2xl backdrop:bg-ink/40">
    <div class="flex items-start justify-between gap-4 border-b border-line px-5 py-4">
        <div>
            <h2 id="exclusive-settings-title" class="text-base font-semibold">Settings · Exclusive Lead Tracker</h2>
            <p class="text-sm text-muted">{{ $settingsCras ? 'Limits, trackers and buddies for managers. Each CRA\'s own texts and schedule.' : ($canSetLimits ? 'The leads and orders each exclusive CRA aims for, and the texts.' : ($buddyCras ? 'Your buddy accounts, your texts and when they go out.' : 'Your texts and when they go out.')) }}</p>
        </div>
        <button type="button" data-dialog-close aria-label="Close" class="rounded-lg p-1.5 text-muted hover:bg-canvas hover:text-ink">
            <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M6 6l12 12M18 6 6 18"/></svg>
        </button>
    </div>

    @php($settingsSections = array_filter(['limits' => $canSetLimits ? 'Limits' : null, 'trackers' => $settingsCras ? 'Trackers' : null, 'buddies' => $buddyCras ? 'Buddy system' : null, 'templates' => $settingsTexts ? 'Templates' : null, 'schedule' => $settingsTexts ? 'Schedule' : null]))
    @php($firstSection = array_key_first($settingsSections))
    @php($textsQuery = array_filter(['cra' => $settingsTexts && ! $cra->is(auth()->user()) ? $cra->id : null, 'embed' => 1]))
    <div class="flex max-h-[80vh] min-h-[32rem] flex-col sm:flex-row">
    <nav class="flex shrink-0 gap-1 overflow-x-auto border-b border-line bg-canvas/40 p-3 sm:w-52 sm:flex-col sm:border-r sm:border-b-0" aria-label="Settings sections">
        @foreach ($settingsSections as $sectionKey => $sectionLabel)
            @if ($sectionKey === 'templates' && ($settingsCras || $canSetLimits))
                <span class="hidden px-3 pt-3 pb-1 text-[0.6875rem] font-bold tracking-wider text-muted uppercase sm:block">Texts</span>
            @elseif ($loop->first && ($settingsCras || $canSetLimits))
                <span class="hidden px-3 pb-1 text-[0.6875rem] font-bold tracking-wider text-muted uppercase sm:block">Managers</span>
            @endif
            <button type="button" data-settings-tab="{{ $sectionKey }}" aria-pressed="{{ $sectionKey === $firstSection ? 'true' : 'false' }}"
                    class="flex h-10 shrink-0 items-center rounded-lg px-3 text-left text-sm font-semibold whitespace-nowrap text-muted hover:text-ink aria-pressed:bg-ink aria-pressed:text-white">{{ $sectionLabel }}</button>
        @endforeach
    </nav>
    <div class="min-h-0 min-w-0 flex-1 overflow-y-auto">
        @if ($canSetLimits)
            <div data-settings-panel="limits" @if ($firstSection !== 'limits') hidden @endif>
            @php($limitField = 'h-9 w-full rounded-lg border border-line bg-white px-2.5 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none')
            <h3 class="bg-canvas/60 px-5 py-2 text-xs font-semibold tracking-wide text-muted uppercase">Limits</h3>
            <div class="grid gap-3 px-5 py-4">
                <p class="text-sm">Now: <strong>{{ number_format($limitsNow['daily_leads']) }}</strong> leads a day · <strong>{{ number_format($limitsNow['month_target']) }}</strong> leads a month · <strong>{{ number_format($limitsNow['orders_per_day']) }}</strong> orders a day</p>

                <form method="POST" action="{{ route('settings.exclusive-lead-limits.store') }}" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @csrf
                    <label class="grid gap-1 text-xs font-semibold text-muted">Starts on
                        <input type="date" name="effective_from" required min="{{ $today->toDateString() }}" value="{{ old('effective_from', $today->toDateString()) }}" class="{{ $limitField }} text-ink">
                    </label>
                    <label class="grid gap-1 text-xs font-semibold text-muted">Leads a day
                        <input type="number" name="daily_leads" required min="1" max="2000" value="{{ old('daily_leads', $limitsNow['daily_leads']) }}" class="{{ $limitField }} text-ink">
                    </label>
                    <label class="grid gap-1 text-xs font-semibold text-muted">Leads a month
                        <input type="number" name="month_target" required min="1" max="100000" value="{{ old('month_target', $limitsNow['month_target']) }}" class="{{ $limitField }} text-ink">
                    </label>
                    <label class="grid gap-1 text-xs font-semibold text-muted">Orders a day
                        <input type="number" name="orders_per_day" required min="1" max="1000" value="{{ old('orders_per_day', $limitsNow['orders_per_day']) }}" class="{{ $limitField }} text-ink">
                    </label>
                    <div class="col-span-2 flex flex-wrap items-center justify-between gap-3 sm:col-span-4">
                        <p class="min-w-0 flex-1 text-xs text-muted">Holds from the start date to the end of that month. A month with no limits of its own keeps the last ones.</p>
                        <button type="submit" class="h-9 rounded-lg bg-brand-600 px-3 text-sm font-semibold text-white hover:bg-brand-700">Save limits</button>
                    </div>
                </form>

                @if ($limitChanges->isNotEmpty())
                    <ul class="divide-y divide-line rounded-lg border border-line text-sm">
                        @foreach ($limitChanges as $change)
                            <li class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                                <div class="min-w-0">
                                    <p class="font-medium">From {{ $change->effective_from->format('M j, Y') }}</p>
                                    <p class="text-xs text-muted">{{ number_format($change->daily_leads) }} leads a day · {{ number_format($change->month_target) }} leads a month · {{ number_format($change->orders_per_day) }} orders a day{{ $change->setter ? ' · set by '.$change->setter->displayName() : '' }}</p>
                                </div>
                                @if ($change->effective_from->greaterThan($today))
                                    <form method="POST" action="{{ route('settings.exclusive-lead-limits.destroy', $change) }}">
                                        @csrf @method('DELETE')
                                        <button type="submit" aria-label="Remove the limits from {{ $change->effective_from->format('M j, Y') }}" class="h-9 rounded-lg px-2 text-sm font-semibold text-muted hover:text-coral-700">Remove</button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            </div>
        @endif

        @php($field = 'h-9 rounded-lg border border-line bg-white px-2.5 text-sm text-ink focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none')
        @if ($settingsCras)
            @php($minDay = $settingsCras['today']->toDateString())

            {{-- Which tracker each CRA works on: a move takes effect on the day picked; the days before stay as they were. --}}
            <section data-settings-panel="trackers" @if ($firstSection !== 'trackers') hidden @endif aria-labelledby="exclusive-moves-title">
                <div class="flex flex-wrap items-end gap-3 px-5 py-4">
                    <div class="min-w-0 flex-1 basis-80">
                        <h3 id="exclusive-moves-title" class="text-sm font-semibold">Which tracker each CRA works on</h3>
                        <p class="text-xs text-muted">Move a CRA from a day. The days before it stay exactly as they were: their Segmentation Tracker data and figures don't change.</p>
                    </div>
                    <form method="POST" action="{{ route('settings.exclusive-leads.store-all') }}" class="flex flex-wrap items-end gap-2">
                        @csrf
                        <label class="grid gap-1 text-xs font-semibold text-muted">From
                            <input type="date" name="effective_on" required min="{{ $minDay }}" value="{{ old('effective_on', $minDay) }}" class="{{ $field }}">
                        </label>
                        <button type="submit" class="h-9 rounded-lg bg-brand-500 px-3 text-sm font-bold text-ink hover:bg-brand-400">Move all to Exclusive</button>
                    </form>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-canvas/60 text-left text-xs font-semibold tracking-wide text-muted uppercase">
                            <tr>
                                <th scope="col" class="px-5 py-2">CRA</th>
                                <th scope="col" class="px-3 py-2">Now</th>
                                <th scope="col" class="px-3 py-2">Next</th>
                                <th scope="col" class="px-3 py-2">History</th>
                                <th scope="col" class="px-5 py-2 text-right">Move</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @forelse ($settingsCras['all'] as $row)
                                @php($member = $row['cra'])
                                @php($toExclusive = $row['now'] === 'Segmentation')
                                <tr>
                                    <th scope="row" class="px-5 py-3 text-left align-top font-semibold whitespace-nowrap">{{ $member->displayName() }}</th>
                                    <td class="px-3 py-3 align-top"><span class="rounded-full border border-line px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap">{{ $row['now'] }}</span></td>
                                    <td class="px-3 py-3 align-top text-xs font-semibold whitespace-nowrap text-gold-text">{{ $row['next'] ?? '—' }}</td>
                                    <td class="px-3 py-3 align-top text-xs text-muted">{{ $row['history'] }}</td>
                                    <td class="px-5 py-2 align-top text-right">
                                        <details class="text-left">
                                            <summary class="{{ $button }} ml-auto w-max">{{ $toExclusive ? 'Move to Exclusive' : 'Move to Segmentation' }}</summary>
                                            <form method="POST" action="{{ route($toExclusive ? 'settings.exclusive-leads.store' : 'settings.exclusive-leads.destroy', $member) }}"
                                                  class="mt-2 ml-auto grid w-72 gap-2 rounded-xl border border-brand-400 bg-brand-50 p-3 text-sm">
                                                @csrf
                                                @unless ($toExclusive) @method('DELETE') @endunless
                                                <p class="font-semibold">{{ $toExclusive ? 'Move to Exclusive' : 'Move to Segmentation' }}: {{ $member->displayName() }}</p>
                                                <p class="text-xs text-muted">From this day their list is on the {{ $toExclusive ? 'Exclusive Lead Tracker' : 'Segmentation Tracker' }}. Days before it stay as they were. Their leads stay with them.</p>
                                                <label class="grid gap-1 text-xs font-semibold text-muted">Takes effect on
                                                    <input type="date" name="effective_on" required min="{{ $minDay }}" value="{{ $minDay }}" class="{{ $field }}">
                                                </label>
                                                <button type="submit" class="h-9 rounded-lg bg-brand-600 px-3 text-sm font-semibold text-white hover:bg-brand-700">Confirm move</button>
                                            </form>
                                        </details>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-5 py-5 text-sm text-muted">No active CRAs.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($buddyCras)
            <datalist id="fsa-sellers">
                @foreach ($buddyCras['sellers'] as $seller)
                    <option value="{{ $seller }}"></option>
                @endforeach
            </datalist>

            {{-- Each CRA's own POS tag (managers only) and buddy accounts; set ahead of a move too. A CRA sees only their own card. --}}
            <section data-settings-panel="buddies" @if ($firstSection !== 'buddies') hidden @endif aria-labelledby="exclusive-cras-title" class="px-5 py-4">
                <h3 id="exclusive-cras-title" class="text-sm font-semibold">{{ $settingsCras ? 'POS tag and buddy system' : 'Your buddy accounts' }}</h3>
                <p class="text-xs text-muted">A customer goes to the CRA who handled the most of their orders, the latest one when tied; High AOV / VIP customers keep their CRA. New leads and customers no CRA has handled go by the buddy system: to the CRA whose buddy account sold their latest order. No random leads. Their POS tag goes on their leads' orders, and a supervisor tagging an open lead gives it to them.</p>
                @error('seller_name') <p role="alert" class="mt-2 text-sm font-semibold text-coral-700">{{ $message }}</p> @enderror
                @error('exclusive_tag_id') <p role="alert" class="mt-2 text-sm font-semibold text-coral-700">{{ $message }}</p> @enderror
                <div class="mt-3 grid gap-3 md:grid-cols-2">
                    @foreach ($buddyCras['all'] as $row)
                        @php($member = $row['cra'])
                        @php($fsaAccounts = $buddyCras['fsa'][$member->id] ?? collect())
                        <article class="grid gap-3 rounded-xl border border-line bg-white p-4">
                            <div class="flex items-center gap-2.5">
                                <x-avatar :user="$member" class="size-9 text-xs" />
                                <div class="min-w-0 flex-1">
                                    <h4 class="truncate font-semibold">{{ $member->displayName() }}</h4>
                                    <p class="text-xs text-muted">{{ $row['now'] }}{{ $row['next'] ? ' · '.$row['next'] : '' }}</p>
                                </div>
                            </div>

                            @if ($settingsCras)
                            <form method="POST" action="{{ route('settings.exclusive-leads.tag', $member) }}" class="grid gap-1.5">
                                @csrf @method('PUT')
                                <p class="text-xs font-semibold tracking-wide text-muted uppercase">POS tag for their leads</p>
                                <div class="flex flex-wrap gap-2">
                                    <label class="sr-only" for="tag-id-{{ $member->id }}">Tag ID in Pancake for {{ $member->displayName() }}</label>
                                    <input id="tag-id-{{ $member->id }}" name="exclusive_tag_id" type="number" min="1" inputmode="numeric" placeholder="Tag ID" value="{{ $member->exclusive_tag_id }}" class="{{ $field }} w-24">
                                    <label class="sr-only" for="tag-name-{{ $member->id }}">Tag name for {{ $member->displayName() }}</label>
                                    <input id="tag-name-{{ $member->id }}" name="exclusive_tag_name" placeholder="e.g. CRD - JULY (EXCLUSIVE LEADS)" value="{{ $member->exclusive_tag_name }}" class="{{ $field }} min-w-0 flex-1">
                                    <button type="submit" class="{{ $button }}">Save tag</button>
                                </div>
                                <p class="text-xs text-muted">{{ $member->exclusive_tag_id ? 'Orders tagged before it was set never pull a lead.' : 'No tag yet: create it in Pancake POS, then enter its ID and name.' }}</p>
                            </form>
                            @endif

                            <div class="grid gap-1.5">
                                <p class="text-xs font-semibold tracking-wide text-muted uppercase">Buddy accounts ({{ $fsaAccounts->count() }})</p>
                                @if ($fsaAccounts->isNotEmpty())
                                    <ul class="flex flex-wrap gap-1.5">
                                        @foreach ($fsaAccounts as $account)
                                            <li class="flex items-center gap-1 rounded-full border py-0.5 pr-1 pl-2.5 text-xs font-semibold {{ $account->is_main ? 'border-brand-400 bg-brand-50' : 'border-line bg-white' }}">
                                                {{ $account->seller_name }}
                                                @if ($account->is_main)
                                                    <span class="rounded-full bg-brand-600 px-1.5 text-[10px] font-bold tracking-wide text-white uppercase">Main</span>
                                                @else
                                                    <form method="POST" action="{{ route('settings.exclusive-leads.fsa-accounts.main', $account) }}">
                                                        @csrf @method('PUT')
                                                        <button type="submit" aria-label="Make {{ $account->seller_name }} {{ $member->displayName() }}'s main buddy" title="Make main buddy" class="flex size-5 cursor-pointer items-center justify-center rounded-full text-muted hover:bg-brand-100 hover:text-brand-700">
                                                            <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linejoin="round" d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3 6.4 20.2l1.1-6.2L3 9.6l6.2-.9L12 3Z"/></svg>
                                                        </button>
                                                    </form>
                                                @endif
                                                <form method="POST" action="{{ route('settings.exclusive-leads.fsa-accounts.destroy', $account) }}">
                                                    @csrf @method('DELETE')
                                                    <button type="submit" aria-label="Remove {{ $account->seller_name }} from {{ $member->displayName() }}" title="Remove" class="flex size-5 cursor-pointer items-center justify-center rounded-full text-muted hover:bg-coral/20 hover:text-coral-700">
                                                        <svg class="size-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" d="M6 6l12 12M18 6 6 18"/></svg>
                                                    </button>
                                                </form>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                                <form method="POST" action="{{ route('settings.exclusive-leads.fsa-accounts.store', $member) }}" class="flex gap-2">
                                    @csrf
                                    <label class="sr-only" for="fsa-account-{{ $member->id }}">Buddy account to add for {{ $member->displayName() }}</label>
                                    <input id="fsa-account-{{ $member->id }}" name="seller_name" list="fsa-sellers" required autocomplete="off" placeholder="Pancake seller, e.g. KIM GAN" class="{{ $field }} min-w-0 flex-1">
                                    <button type="submit" class="{{ $button }}">Add</button>
                                </form>
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif
        @if ($settingsTexts)
            {{-- The CRA's own Templates and Schedule pages, loaded the first time their section opens --}}
            @foreach (['templates' => ['SMS templates', route('sms-reminders.templates.index', $textsQuery)], 'schedule' => ['SMS schedule', route('sms-reminders.schedule.index', $textsQuery)]] as $sectionKey => [$frameTitle, $frameSrc])
                <div data-settings-panel="{{ $sectionKey }}" @if ($firstSection !== $sectionKey) hidden @endif class="h-[70vh]">
                    <iframe title="{{ $frameTitle }}" data-src="{{ $frameSrc }}" @if ($firstSection === $sectionKey) src="{{ $frameSrc }}" @endif class="size-full border-0"></iframe>
                </div>
            @endforeach
        @endif
    </div>
    </div>
</dialog>
@if ($errors->hasAny(['seller_name', 'exclusive_tag_id', 'exclusive_tag_name', 'effective_on']))
    {{-- A refused move, tag or buddy account: the settings open again with the reason. --}}
    <script>window.exclusiveSettingsOpen = @js($errors->has('effective_on') ? 'trackers' : 'buddies');</script>
@endif
<script>
    // Settings: one section at a time; Templates and Schedule load on first open. ?settings=templates|schedule|1 opens it.
    (() => {
        const dialog = document.getElementById('exclusive-settings');
        if (!dialog) return;
        const show = (key) => {
            if (!dialog.querySelector(`[data-settings-panel="${key}"]`)) return;
            dialog.querySelectorAll('[data-settings-tab]').forEach((tab) => tab.setAttribute('aria-pressed', String(tab.dataset.settingsTab === key)));
            dialog.querySelectorAll('[data-settings-panel]').forEach((panel) => {
                panel.hidden = panel.dataset.settingsPanel !== key;
                const frame = panel.hidden ? null : panel.querySelector('iframe[data-src]');
                if (frame && !frame.getAttribute('src')) frame.src = frame.dataset.src;
            });
        };
        dialog.addEventListener('click', (event) => {
            const tab = event.target.closest('[data-settings-tab]');
            if (tab) show(tab.dataset.settingsTab);
        });
        document.querySelectorAll('[data-settings-open]').forEach((button) => button.addEventListener('click', () => dialog.showModal()));
        const asked = window.exclusiveSettingsOpen || new URLSearchParams(window.location.search).get('settings');
        if (asked) {
            if (asked !== '1') show(asked);
            dialog.showModal();
        }
    })();
</script>
