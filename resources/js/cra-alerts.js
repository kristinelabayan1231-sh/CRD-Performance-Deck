// Sound alerts (components/reorder-alert): what the CRA is waiting on, checked once a minute (SmsReplyController::alerts,
// App\Support\CraAlerts). One open tab does the checking (the "leader") and shares each answer with the others through
// localStorage, so several tabs make one request and one sound. The check keeps running while the site is in a
// background tab. A kind rings when its count goes up, and again every few minutes (settings.repeat) while unseen;
// several at once play only the most urgent one's sound. No sound outside the CRA's shift. Hand-over alerts (overdue,
// reminded, waiting: HandOverClock) always ring, whatever the settings.

const EVERY_MS = 60_000;
const LEADER_STALE_MS = 90_000;
const ALWAYS = ['overdue', 'reminded', 'waiting'];
const ORDER = [...ALWAYS, 'ready', 'answer', 'phone', 'reserved', 'claim', 'team'];
const DOTS = { overdue: '#b42318', reminded: '#b42318', waiting: '#e0a800', ready: '#11734b', answer: '#ffc21a', phone: '#f97362', reserved: '#7c5cff', claim: '#14b8a6', team: '#11734b' };
// [frequency Hz, start s, length s]
const SOUNDS = {
    ready: [[880, 0, 0.18], [1318, 0.16, 0.3]],
    answer: [[1046, 0, 0.22]],
    phone: [[440, 0, 0.12], [440, 0.18, 0.12], [440, 0.36, 0.12]],
    reserved: [[659, 0, 0.2], [523, 0.2, 0.3]],
    claim: [[1568, 0, 0.06]],
};
SOUNDS.team = SOUNDS.ready;
SOUNDS.waiting = [[988, 0, 0.14], [988, 0.2, 0.14]];
SOUNDS.reminded = [[784, 0, 0.14], [988, 0.16, 0.14], [1175, 0.32, 0.22]];
SOUNDS.overdue = SOUNDS.reminded;

const KEYS = { payload: 'craAlerts:payload', leader: 'craAlerts:leader', last: 'craAlerts:last', rung: 'craAlerts:rung' };
const seenKey = () => `craAlerts:seen:${new Date().toDateString()}`;
const read = (key, fallback) => { try { return JSON.parse(localStorage.getItem(key)) ?? fallback; } catch { return fallback; } };
const write = (key, value) => { try { localStorage.setItem(key, JSON.stringify(value)); } catch { /* private mode */ } };

export function initCraAlerts() {
    const root = document.querySelector('[data-cra-alerts]');
    if (!root) return;

    const tabId = Math.random().toString(36).slice(2);
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const onPage = (root.dataset.page || '').split(' ').filter(Boolean);
    const baseTitle = document.title.replace(/^\(\d+\+?\) /, '');
    let settings = JSON.parse(root.dataset.settings);
    let payload = null;
    let pending = null;

    const bell = root.querySelector('[data-alert-bell]');
    const panel = root.querySelector('[data-alert-panel]');
    const badge = root.querySelector('[data-alert-badge]');
    const list = root.querySelector('[data-alert-list]');
    const empty = root.querySelector('[data-alert-empty]');
    const soundButton = root.querySelector('[data-alert-sound]');
    const blocked = root.querySelector('[data-alert-blocked]');
    const dialog = root.querySelector('[data-alert-settings]');
    const form = root.querySelector('[data-alert-settings-form]');

    root.querySelectorAll('[data-alert-dot]').forEach((dot) => { dot.style.backgroundColor = DOTS[dot.dataset.alertDot]; });

    // Sound: Chrome lets a page play sound only after a click or key press on it.
    let ctx = null;
    const audio = () => {
        const Context = window.AudioContext || window.webkitAudioContext;
        if (!Context) return null;
        ctx ||= new Context();
        return ctx;
    };
    const tone = (kind, volume) => {
        const context = audio();
        if (!context) return;
        const peak = (volume / 100) * 0.3;
        SOUNDS[kind].forEach(([frequency, start, length]) => {
            const oscillator = context.createOscillator();
            const gain = context.createGain();
            const at = context.currentTime + start;
            oscillator.frequency.value = frequency;
            gain.gain.setValueAtTime(0, at);
            gain.gain.linearRampToValueAtTime(Math.max(peak, 0.0002), at + 0.01);
            gain.gain.exponentialRampToValueAtTime(0.0001, at + length);
            oscillator.connect(gain).connect(context.destination);
            oscillator.start(at);
            oscillator.stop(at + length + 0.05);
        });
    };
    // Plays now if the browser lets it; if the sound stays blocked (no click on the page yet), asks for a click.
    const play = (kind) => {
        const context = audio();
        if (!context) return;
        if (context.state === 'running') { tone(kind, settings.volume); return; }
        context.resume().then(() => { if (context.state === 'running') tone(kind, settings.volume); }).catch(() => {});
        setTimeout(() => {
            if (context.state === 'running') return;
            pending = kind;
            blocked.hidden = false;
        }, 300);
    };
    const unlock = () => {
        audio()?.resume();
        blocked.hidden = true;
        if (pending) { tone(pending, settings.volume); pending = null; }
    };
    ['pointerdown', 'keydown'].forEach((type) => document.addEventListener(type, () => { if (pending || !blocked.hidden) unlock(); }, { passive: true }));
    root.querySelector('[data-alert-unlock]').addEventListener('click', unlock);

    // Seen: per kind, the count when the CRA last looked (the bell, the alert, or its page). Unseen = more than that.
    const seen = () => read(seenKey(), {});
    const markSeen = (kinds) => {
        const counts = seen();
        kinds.forEach((kind) => { counts[kind] = payload?.alerts.items[kind]?.count ?? 0; });
        write(seenKey(), counts);
        render();
    };
    const unseenKinds = () => {
        if (!payload) return [];
        const counts = seen();
        return ORDER.filter((kind) => (payload.alerts.items[kind]?.count ?? 0) > (counts[kind] ?? 0));
    };

    const render = () => {
        if (!payload) return;
        const items = payload.alerts.items;
        const counts = seen();
        ORDER.forEach((kind) => { if ((items[kind]?.count ?? 0) < (counts[kind] ?? 0)) counts[kind] = items[kind]?.count ?? 0; });
        write(seenKey(), counts);

        const unseen = unseenKinds();
        badge.hidden = unseen.length === 0;
        badge.textContent = String(unseen.length);
        bell.setAttribute('aria-label', unseen.length ? `Alerts, ${unseen.length} new` : 'Alerts');
        document.title = (unseen.length ? `(${unseen.length}) ` : '') + baseTitle;

        const rows = ORDER.filter((kind) => (items[kind]?.count ?? 0) > 0).map((kind) => {
            const item = items[kind];
            const row = document.createElement('a');
            row.href = item.url;
            row.className = `flex gap-3 border-b border-line px-4 py-3 text-ink last:border-b-0 hover:bg-canvas ${unseen.includes(kind) ? 'bg-brand-50' : ''}`;
            row.addEventListener('click', () => markSeen([kind]));
            const dot = document.createElement('span');
            dot.className = 'mt-1.5 size-2.5 shrink-0 rounded-full';
            dot.style.backgroundColor = DOTS[kind];
            const text = document.createElement('span');
            text.className = 'min-w-0 flex-1';
            const title = document.createElement('span');
            title.className = 'block text-sm font-semibold';
            title.textContent = item.title;
            const lines = document.createElement('span');
            lines.className = 'block truncate text-xs text-muted';
            lines.textContent = item.lines.join(' · ');
            text.append(title, lines);
            row.append(dot, text);
            return row;
        });
        list.replaceChildren(...rows);
        empty.hidden = rows.length > 0;
    };

    const notify = (kind) => {
        const item = payload.alerts.items[kind];
        if (!settings.windows || !document.hidden || !('Notification' in window) || Notification.permission !== 'granted') return;
        const note = new Notification(item.title, { body: item.lines.join(', '), tag: `cra-alert-${kind}` });
        note.onclick = () => { window.focus(); window.location.href = item.url; note.close(); };
    };

    // The leader decides whether to ring: a count went up, or an unseen one is due to ring again.
    const ring = () => {
        const items = payload.alerts.items;
        const last = read(KEYS.last, {});
        const wanted = (kind) => ALWAYS.includes(kind) || (kind === 'team' ? settings.team : settings.kinds[kind]);
        const unseen = unseenKinds().filter(wanted);
        const fresh = unseen.filter((kind) => (items[kind]?.count ?? 0) > (last[kind] ?? 0));
        write(KEYS.last, Object.fromEntries(ORDER.map((kind) => [kind, items[kind]?.count ?? 0])));

        const rungAt = read(KEYS.rung, 0);
        const again = settings.repeat > 0 && unseen.length > 0 && Date.now() - rungAt >= settings.repeat * 60_000;
        const kind = fresh[0] ?? (again ? unseen[0] : null);
        if (!kind || !payload.alerts.inShift) return;

        write(KEYS.rung, Date.now());
        if (fresh.length) notify(kind);
        if (settings.sound) play(kind);
    };

    const apply = (body, isLeader) => {
        payload = body;
        settings = body.settings ?? settings;
        markSeenOnPage();
        render();
        window.dispatchEvent(new CustomEvent('cra-alerts', { detail: body }));
        if (isLeader) ring();
    };
    const markSeenOnPage = () => {
        if (!onPage.length) return;
        const counts = seen();
        onPage.forEach((kind) => { counts[kind] = payload.alerts.items[kind]?.count ?? 0; });
        write(seenKey(), counts);
    };

    const isLeader = () => {
        const leader = read(KEYS.leader, null);
        if (!leader || leader.id === tabId || Date.now() - leader.at > LEADER_STALE_MS) {
            write(KEYS.leader, { id: tabId, at: Date.now() });
            return true;
        }
        return false;
    };
    const check = async () => {
        if (!isLeader()) return;
        try {
            const response = await fetch(root.dataset.pollUrl, { headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const body = await response.json();
            write(KEYS.payload, { at: Date.now(), body });
            apply(body, true);
        } catch {
            // Offline or signed out: try again next time.
        }
    };

    window.addEventListener('storage', (event) => {
        if (event.key === KEYS.payload && event.newValue) apply(JSON.parse(event.newValue).body, false);
        if (event.key === seenKey()) render();
    });
    window.addEventListener('pagehide', () => {
        if (read(KEYS.leader, null)?.id === tabId) localStorage.removeItem(KEYS.leader);
    });

    // A page opened within the minute shows the last answer instead of asking again.
    const cached = read(KEYS.payload, null);
    if (cached && Date.now() - cached.at < EVERY_MS - 5_000) {
        apply(cached.body, false);
        isLeader();
    } else {
        check();
    }
    setInterval(check, EVERY_MS);

    // The bell's list: opening it marks everything seen.
    const closePanel = () => { panel.hidden = true; bell.setAttribute('aria-expanded', 'false'); };
    bell.addEventListener('click', () => {
        const open = panel.hidden;
        panel.hidden = !open;
        bell.setAttribute('aria-expanded', String(open));
        if (open) markSeen(ORDER);
    });
    document.addEventListener('click', (event) => { if (!panel.hidden && !root.contains(event.target)) closePanel(); });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') closePanel(); });

    // Settings: saved as they change.
    const save = async () => {
        const data = new FormData(form);
        settings = {
            sound: data.has('sound'),
            kinds: Object.fromEntries(['ready', 'answer', 'phone', 'reserved', 'claim'].map((kind) => [kind, data.has(`kinds[${kind}]`)])),
            volume: Number(data.get('volume')),
            repeat: Number(data.get('repeat')),
            windows: data.has('windows'),
            team: data.has('team'),
        };
        soundButton.setAttribute('aria-pressed', String(settings.sound));
        root.querySelector('[data-alert-volume-label]').textContent = `${settings.volume}%`;
        const saved = root.querySelector('[data-alert-saved]');
        try {
            const response = await fetch(root.dataset.saveUrl, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(settings),
            });
            saved.textContent = response.ok ? 'Saved.' : 'Couldn’t save. Try again.';
        } catch {
            saved.textContent = 'Couldn’t save. Check the internet and try again.';
        }
    };
    form.addEventListener('change', (event) => {
        if (event.target.name === 'windows' && event.target.checked && 'Notification' in window && Notification.permission === 'default') {
            Notification.requestPermission();
        }
        save();
    });
    form.querySelector('[name="volume"]').addEventListener('input', (event) => {
        root.querySelector('[data-alert-volume-label]').textContent = `${event.target.value}%`;
    });
    root.querySelectorAll('[data-alert-play]').forEach((button) => button.addEventListener('click', () => {
        audio()?.resume();
        tone(button.dataset.alertPlay, Number(form.querySelector('[name="volume"]').value));
    }));
    root.querySelector('[data-alert-settings-open]').addEventListener('click', () => { closePanel(); dialog.showModal(); });

    soundButton.addEventListener('click', () => {
        const box = form.querySelector('[name="sound"]');
        box.checked = !box.checked;
        save();
        if (box.checked) { audio()?.resume(); tone('answer', settings.volume); }
    });
}
