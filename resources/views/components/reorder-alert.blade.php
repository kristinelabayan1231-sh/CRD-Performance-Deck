@props(['count' => 0, 'reserved' => null])

@php
    $url = route('sms-reminders.replies.index', ['show' => 'reorder']);
    $label = fn (int $n) => $n === 1 ? '1 customer wants to reorder' : "{$n} customers want to reorder";
    $reserved ??= ['count' => 0, 'lines' => []];
    $reservedUrl = route('sms-reminders.ready.index');
    $reservedLabel = fn (int $n) => $n === 1 ? '1 reserved order to process today' : "{$n} reserved orders to process today";
    $alertSettings = \App\Support\CraAlerts::settingsFor(auth()->user());
    $alertPage = match (true) {
        request()->routeIs('sms-reminders.ready.*') => 'ready reserved team',
        request()->routeIs('sms-reminders.conversations.*') && request('filter') === 'needs' => 'answer',
        request()->routeIs('cra-dashboard') => 'claim',
        default => '',
    };
    $alertKinds = [
        'ready' => ['Ready to order', 'Customer replied YES, or the AI took their order', 'Chime'],
        'answer' => ['Needs an answer', 'The AI handed a chat to you, or a reply it can\'t answer', 'Ping'],
        'phone' => ['Phone stopped sending', 'Texts failing or the phone not confirming', 'Alert'],
        'reserved' => ['Reserved order due', 'The morning of the reserved day', 'Soft'],
        'claim' => ['Customer open for claim', 'One of your customers reached 30 days with no reorder', 'Tick'],
    ];
    $toggle = 'relative h-7 w-12 shrink-0 cursor-pointer appearance-none rounded-full bg-[#d9d9d6] transition before:absolute before:top-[3px] before:left-[3px] before:size-[22px] before:rounded-full before:bg-white before:shadow before:transition checked:bg-teal checked:before:translate-x-5 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ink';
@endphp

{{-- SMS Reminders: the CRA's customers who replied YES and still need a call. A top bar button while any are waiting,
     a pop-up when the number goes up (checked again every minute), dismissed until another one replies. Then the sound
     alerts: sound on/off, the bell and its settings. --}}
<div data-reorder-alert data-count="{{ $count }}" data-poll-url="{{ route('sms-reminders.reorder-alerts') }}" class="contents">
    <a href="{{ $url }}" data-reorder-pill @if (! $count) hidden @endif
       class="inline-flex h-9 items-center gap-2 rounded-full bg-[#d4edbc] px-3 text-xs font-semibold text-[#0b5236] shadow-sm hover:bg-[#c3e4a5]">
        <span class="relative flex size-2" aria-hidden="true">
            <span class="absolute inline-flex size-full animate-ping rounded-full bg-[#11734b] opacity-60"></span>
            <span class="relative inline-flex size-2 rounded-full bg-[#11734b]"></span>
        </span>
        <span data-reorder-label>{{ $label($count) }}</span>
    </a>

    {{-- Reserve: reserved customers whose day has come (or passed), still to order --}}
    <a href="{{ $reservedUrl }}" data-reserved-pill data-reserved-count="{{ $reserved['count'] }}" @if (! $reserved['count']) hidden @endif
       class="inline-flex h-9 items-center gap-2 rounded-full bg-brand-500 px-3 text-xs font-semibold text-ink shadow-sm hover:bg-brand-400">
        <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>
        <span data-reserved-label>{{ $reservedLabel($reserved['count']) }}</span>
    </a>

    {{-- Sound alerts (resources/js/cra-alerts.js): sound on/off, the bell with what's waiting, and the settings --}}
    <div data-cra-alerts data-poll-url="{{ route('sms-reminders.reorder-alerts') }}" data-save-url="{{ route('sms-reminders.alert-settings.update') }}"
         data-settings='@json($alertSettings)' data-page="{{ $alertPage }}" class="relative flex items-center gap-2">
        <button type="button" data-alert-sound aria-pressed="{{ $alertSettings['sound'] ? 'true' : 'false' }}"
                title="Sound alerts on or off" aria-label="Sound alerts"
                class="group grid size-9 place-items-center rounded-full border border-line bg-white text-ink hover:border-ink">
            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M11 5 6 9H3v6h3l5 4z"/><path stroke-linecap="round" class="group-aria-pressed:hidden" d="M16 9l5 6M21 9l-5 6"/><path stroke-linecap="round" class="hidden group-aria-pressed:block" d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13"/></svg>
        </button>
        <button type="button" data-alert-bell aria-expanded="false" aria-haspopup="true" aria-label="Alerts"
                class="relative grid size-9 place-items-center rounded-full bg-ink text-white hover:bg-black">
            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path stroke-linecap="round" d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/></svg>
            <span data-alert-badge hidden class="absolute -top-1 -right-1 grid h-5 min-w-5 place-items-center rounded-full px-1 text-[11px] font-bold text-[#111]" style="background-color:#ffc21a"></span>
        </button>

        <div data-alert-panel hidden role="dialog" aria-label="Alerts"
             class="absolute top-full right-0 z-50 mt-2 w-96 max-w-[calc(100vw-2rem)] overflow-hidden rounded-2xl border border-line bg-white shadow-xl">
            <div class="flex items-center gap-2 border-b border-line px-4 py-3">
                <p class="flex-1 text-sm font-semibold text-ink">Alerts</p>
                <button type="button" data-alert-settings-open class="h-8 rounded-full border border-[#d9d9d6] px-3 text-xs font-semibold text-ink hover:border-ink">Sound settings</button>
            </div>
            <div data-alert-list class="max-h-96 overflow-y-auto"></div>
            <p data-alert-empty class="px-4 py-6 text-center text-sm text-muted">Nothing waiting. You're all caught up.</p>
        </div>

        <dialog data-alert-settings aria-labelledby="alert-settings-title"
                class="m-auto w-[34rem] max-w-[calc(100vw-2rem)] rounded-2xl border border-line bg-white p-0 text-ink shadow-xl backdrop:bg-black/40">
            <form method="dialog" data-alert-settings-form>
                <div class="flex items-start gap-3 border-b border-line px-5 py-4">
                    <div class="flex-1">
                        <h2 id="alert-settings-title" class="text-base font-semibold">Sound settings</h2>
                        <p class="text-xs text-muted">Saved to your account, so they follow you to any PC. No sound outside your shift.</p>
                    </div>
                    <button type="submit" aria-label="Close" class="grid size-8 place-items-center rounded-full text-muted hover:text-ink">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" d="M6 6l12 12M18 6 6 18"/></svg>
                    </button>
                </div>
                <label class="flex items-center gap-3 border-b border-line px-5 py-3">
                    <span class="flex-1 text-sm font-semibold">Sound on</span>
                    <input type="checkbox" name="sound" class="{{ $toggle }}" @checked($alertSettings['sound'])>
                </label>
                @foreach ($alertKinds as $kind => [$kindLabel, $kindWhen, $kindSound])
                    <div class="flex items-center gap-3 border-b border-line px-5 py-3">
                        <span data-alert-dot="{{ $kind }}" class="size-2.5 shrink-0 rounded-full"></span>
                        <label for="alert-kind-{{ $kind }}" class="min-w-0 flex-1">
                            <span class="block text-sm font-semibold">{{ $kindLabel }}</span>
                            <span class="block text-xs text-muted">{{ $kindWhen }}</span>
                        </label>
                        <span class="hidden w-12 text-xs text-muted sm:block">{{ $kindSound }}</span>
                        <button type="button" data-alert-play="{{ $kind }}" aria-label="Play the {{ $kindLabel }} sound"
                                class="h-8 rounded-full border border-[#d9d9d6] px-3 text-xs font-semibold hover:border-ink">Play</button>
                        <input type="checkbox" id="alert-kind-{{ $kind }}" name="kinds[{{ $kind }}]" class="{{ $toggle }}" @checked($alertSettings['kinds'][$kind])>
                    </div>
                @endforeach
                <div class="grid gap-4 px-5 py-4 sm:grid-cols-2">
                    <label class="grid gap-1.5 text-sm font-semibold">
                        <span>Volume · <span data-alert-volume-label>{{ $alertSettings['volume'] }}%</span></span>
                        <input type="range" name="volume" min="0" max="100" step="5" value="{{ $alertSettings['volume'] }}" class="accent-[#111]">
                    </label>
                    <label class="grid gap-1.5 text-sm font-semibold">
                        Ring again while unseen
                        <select name="repeat" class="h-9 rounded-xl border border-line bg-white px-2 text-sm font-medium">
                            @foreach ([5 => 'Every 5 minutes', 2 => 'Every 2 minutes', 0 => 'Once only'] as $minutes => $repeatLabel)
                                <option value="{{ $minutes }}" @selected($alertSettings['repeat'] === $minutes)>{{ $repeatLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex items-center gap-3">
                        <input type="checkbox" name="windows" class="{{ $toggle }}" @checked($alertSettings['windows'])>
                        <span class="text-sm"><strong>Windows notification</strong><br><span class="text-xs text-muted">A pop-up in the corner when the site isn't the tab you're on</span></span>
                    </label>
                    @can('sms_reminders.view_all')
                        <label class="flex items-center gap-3">
                            <input type="checkbox" name="team" class="{{ $toggle }}" @checked($alertSettings['team'])>
                            <span class="text-sm"><strong>Team alerts</strong><br><span class="text-xs text-muted">Hear every CRA's customers who want to order</span></span>
                        </label>
                    @endcan
                </div>
                <p data-alert-saved class="px-5 pb-4 text-xs text-muted" aria-live="polite"></p>
            </form>
        </dialog>

        <div data-alert-blocked hidden role="status"
             class="fixed bottom-4 left-1/2 z-50 flex -translate-x-1/2 items-center gap-3 rounded-full bg-ink py-2 pr-2 pl-4 text-sm text-white shadow-lg">
            New alert. Chrome needs a click before it plays sounds.
            <button type="button" data-alert-unlock class="h-8 rounded-full px-3 text-xs font-bold text-[#111]" style="background-color:#ffc21a">Turn on sound</button>
        </div>
    </div>

    <div data-reserved-popup role="alertdialog" aria-labelledby="reserved-popup-title" hidden
         class="fixed right-4 bottom-4 z-50 w-80 max-w-[calc(100vw-2rem)] rounded-2xl border border-line bg-white p-4 shadow-xl">
        <div class="flex items-start gap-3">
            <span aria-hidden="true" class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-500 text-ink">
                <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>
            </span>
            <div class="min-w-0 flex-1">
                <p id="reserved-popup-title" class="font-semibold"><span data-reserved-label>{{ $reservedLabel($reserved['count']) }}</span></p>
                <p class="mt-0.5 text-sm text-muted" data-reserved-lines>{!! collect($reserved['lines'])->map(fn ($line) => e($line))->join('<br>') !!}</p>
                <div class="mt-3 flex gap-2">
                    <a href="{{ $reservedUrl }}" class="grid h-9 place-items-center rounded-lg bg-brand-600 px-4 text-sm font-semibold text-white hover:bg-brand-700">See them</a>
                    <button type="button" data-reserved-dismiss class="h-9 rounded-lg border border-line px-3 text-sm font-semibold text-muted hover:text-ink">Later</button>
                </div>
            </div>
        </div>
    </div>

    <div data-reorder-popup role="alertdialog" aria-labelledby="reorder-popup-title" hidden
         class="fixed right-4 bottom-4 z-50 w-80 max-w-[calc(100vw-2rem)] rounded-2xl border border-line bg-white p-4 shadow-xl">
        <div class="flex items-start gap-3">
            <span aria-hidden="true" class="grid size-10 shrink-0 place-items-center rounded-xl bg-[#d4edbc] text-[#11734b]">
                <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg>
            </span>
            <div class="min-w-0 flex-1">
                <p id="reorder-popup-title" class="font-semibold"><span data-reorder-label>{{ $label($count) }}</span></p>
                <p class="mt-0.5 text-sm text-muted">They replied YES to their restock text. Call them from SMS Reminders.</p>
                <div class="mt-3 flex gap-2">
                    <a href="{{ $url }}" class="grid h-9 place-items-center rounded-lg bg-brand-600 px-4 text-sm font-semibold text-white hover:bg-brand-700">See them</a>
                    <button type="button" data-reorder-dismiss class="h-9 rounded-lg border border-line px-3 text-sm font-semibold text-muted hover:text-ink">Later</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    (() => {
        const root = document.currentScript.previousElementSibling;
        const pill = root.querySelector('[data-reorder-pill]');
        const popup = root.querySelector('[data-reorder-popup]');
        const onRepliesPage = @js(request()->routeIs('sms-reminders.replies.*'));
        const key = 'reorderAlertSeen';
        const seen = () => { try { return Number(sessionStorage.getItem(key) || 0); } catch (e) { return 0; } };
        const remember = (count) => { try { sessionStorage.setItem(key, String(count)); } catch (e) {} };
        const text = (n) => (n === 1 ? '1 customer wants to reorder' : `${n} customers want to reorder`);

        const show = (count) => {
            root.querySelectorAll('[data-reorder-label]').forEach((label) => { label.textContent = text(count); });
            pill.hidden = count === 0;
            // Pops up only when more customers are waiting than when it was last closed (or opened).
            if (count > seen() && !onRepliesPage) popup.hidden = false;
            if (count === 0 || onRepliesPage) { popup.hidden = true; remember(count); }
            if (count < seen()) remember(count);
        };

        root.querySelector('[data-reorder-dismiss]').addEventListener('click', () => {
            popup.hidden = true;
            remember(Number(root.dataset.count));
        });
        popup.querySelector('a').addEventListener('click', () => remember(Number(root.dataset.count)));

        show(Number(root.dataset.count));

        // Reserved orders due: pops up once a day, again only when more come due.
        const reservedPill = root.querySelector('[data-reserved-pill]');
        const reservedPopup = root.querySelector('[data-reserved-popup]');
        const onReadyPage = @js(request()->routeIs('sms-reminders.ready.*'));
        const reservedKey = `reservedAlertSeen:${new Date().toDateString()}`;
        const reservedSeen = () => { try { return Number(localStorage.getItem(reservedKey) || 0); } catch (e) { return 0; } };
        const reservedRemember = (n) => { try { localStorage.setItem(reservedKey, String(n)); } catch (e) {} };
        const reservedText = (n) => (n === 1 ? '1 reserved order to process today' : `${n} reserved orders to process today`);
        const showReserved = (reserved) => {
            const n = Number(reserved.count || 0);
            reservedPill.dataset.reservedCount = n;
            root.querySelectorAll('[data-reserved-label]').forEach((label) => { label.textContent = reservedText(n); });
            const lines = root.querySelector('[data-reserved-lines]');
            lines.replaceChildren(...(reserved.lines || []).flatMap((line, i) => (i ? [document.createElement('br'), line] : [line])));
            reservedPill.hidden = n === 0;
            if (n > reservedSeen() && !onReadyPage && popup.hidden) reservedPopup.hidden = false;
            if (n === 0 || onReadyPage) { reservedPopup.hidden = true; reservedRemember(n); }
        };
        root.querySelector('[data-reserved-dismiss]').addEventListener('click', () => {
            reservedPopup.hidden = true;
            reservedRemember(Number(reservedPill.dataset.reservedCount));
        });
        reservedPopup.querySelector('a').addEventListener('click', () => reservedRemember(Number(reservedPill.dataset.reservedCount)));
        showReserved(@js($reserved));

        // The once-a-minute check runs in resources/js/cra-alerts.js, which shares each answer here.
        window.addEventListener('cra-alerts', (event) => {
            const body = event.detail;
            root.dataset.count = body.count;
            show(body.count);
            if (body.reserved) showReserved(body.reserved);
        });
    })();
</script>
