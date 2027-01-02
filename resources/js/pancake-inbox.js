/**
 * Pancake Chats → Inbox. The list comes from our database; every 30 seconds while the tab is visible the page asks
 * the server to sync with Pancake (one shared sync for everyone) and swaps in the fresh list. Clicking a chat loads its
 * latest messages and the customer's orders side by side; Older messages adds the ones before.
 */
const SYNC_EVERY_MS = 30000;

export function initPancakeInbox() {
    const root = document.querySelector('[data-pancake-inbox]');
    if (!root) {
        return;
    }

    const rows = root.querySelector('[data-rows]');
    const chat = root.querySelector('[data-chat]');
    const info = root.querySelector('[data-info]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const filters = {
        tab: root.querySelector('[data-tab][aria-selected="true"]')?.dataset.tab ?? 'all',
        page: root.querySelector('[data-filter="page"]')?.value ?? '',
        q: root.querySelector('[data-filter="q"]')?.value ?? '',
        unread: root.querySelector('[data-toggle="unread"]')?.getAttribute('aria-pressed') === 'true',
        customer: root.querySelector('[data-toggle="customer"]')?.getAttribute('aria-pressed') === 'true',
    };
    let open = Number(root.dataset.open) || null;
    let chatRequest = 0;

    const html = async (url, options = {}) => {
        const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' }, ...options });
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        return response.text();
    };

    const query = () => {
        const params = new URLSearchParams();
        if (filters.tab !== 'all') params.set('tab', filters.tab);
        if (filters.page) params.set('page', filters.page);
        if (filters.q.trim()) params.set('q', filters.q.trim());
        if (filters.unread) params.set('unread', '1');
        if (filters.customer) params.set('customer', '1');
        if (open) params.set('c', String(open));
        return params;
    };

    const remember = () => {
        const params = query();
        history.replaceState(null, '', `${location.pathname}${params.toString() ? `?${params}` : ''}`);
    };

    const refreshRows = async () => {
        try {
            const scroll = rows.scrollTop;
            rows.innerHTML = await html(`${root.dataset.rowsUrl}?${query()}`);
            rows.scrollTop = scroll;
            const count = Number(rows.querySelector('[data-unread-count]')?.dataset.unreadCount ?? 0);
            const badge = root.querySelector('[data-unread-badge]');
            if (badge) {
                badge.hidden = count === 0;
                badge.querySelector('[data-unread-n]').textContent = String(count);
            }
        } catch {
            // The list keeps what it shows; the next sync tries again.
        }
    };

    const sync = async () => {
        if (document.visibilityState !== 'visible') {
            return;
        }
        try {
            const response = await fetch(root.dataset.syncUrl, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
            });
            const result = await response.json();
            if (result.synced_at) {
                const at = new Date(result.synced_at * 1000).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' });
                root.querySelector('[data-synced]').textContent = `Updated ${at}`;
            }
            const failed = root.querySelector('[data-failed]');
            if (failed && Array.isArray(result.failed)) {
                failed.classList.toggle('hidden', result.failed.length === 0);
                failed.querySelector('[data-failed-names]').textContent = result.failed.join(', ');
            }
            if (result.ran) {
                await refreshRows();
            }
        } catch {
            // Pancake or the network is down: the list shows the last chats saved.
        }
    };

    const loading = '<p class="m-auto rounded-lg bg-[#f1eeea] px-4 py-2 text-sm text-[#3c4043]">Loading from Pancake…</p>';

    const openChat = async (button) => {
        open = Number(button.dataset.row);
        rows.querySelectorAll('[data-row]').forEach((row) => row.setAttribute('aria-current', row === button ? 'true' : 'false'));
        remember();
        const request = ++chatRequest;
        chat.innerHTML = loading;
        info.innerHTML = '<p class="p-6 text-center text-sm text-muted">Loading their orders…</p>';

        const [chatHtml, infoHtml] = await Promise.all([
            html(button.dataset.chatUrl).catch(() => '<p class="m-auto rounded-lg bg-[#fdf1e7] px-4 py-2 text-sm">Couldn\'t load this chat. Try again.</p>'),
            html(button.dataset.infoUrl).catch(() => '<p class="p-6 text-center text-sm text-muted">Couldn\'t load their orders.</p>'),
        ]);
        if (request !== chatRequest) {
            return;
        }
        chat.innerHTML = chatHtml;
        info.innerHTML = infoHtml;
        const scroller = chat.querySelector('[data-scroll]');
        if (scroller) {
            scroller.scrollTop = scroller.scrollHeight;
        }
    };

    const loadOlder = async (button) => {
        const scroller = chat.querySelector('[data-scroll]');
        const list = chat.querySelector('[data-messages]');
        const loaded = list?.querySelector('[data-batch]')?.dataset.loaded ?? '0';
        button.disabled = true;
        button.textContent = 'Loading…';
        try {
            const fragment = document.createElement('div');
            fragment.innerHTML = await html(`${button.dataset.older}?loaded=${loaded}`);
            const batch = fragment.querySelector('[data-batch]');
            const before = scroller.scrollHeight;
            if (batch) {
                list.prepend(batch);
                scroller.scrollTop += scroller.scrollHeight - before;
            }
            chat.querySelector('[data-older-wrap]').hidden = !batch || batch.dataset.more !== '1';
        } catch {
            // Leave the button to try again.
        } finally {
            button.disabled = false;
            button.textContent = 'Older messages';
        }
    };

    root.addEventListener('click', (event) => {
        const row = event.target.closest('[data-row]');
        if (row) {
            openChat(row);
            return;
        }
        const older = event.target.closest('[data-older]');
        if (older) {
            loadOlder(older);
            return;
        }
        const tab = event.target.closest('[data-tab]');
        if (tab) {
            filters.tab = tab.dataset.tab;
            root.querySelectorAll('[data-tab]').forEach((other) => other.setAttribute('aria-selected', other === tab ? 'true' : 'false'));
            remember();
            refreshRows();
            return;
        }
        const toggle = event.target.closest('[data-toggle]');
        if (toggle) {
            const key = toggle.dataset.toggle;
            filters[key] = !filters[key];
            toggle.setAttribute('aria-pressed', filters[key] ? 'true' : 'false');
            remember();
            refreshRows();
        }
    });

    root.querySelector('[data-filter="page"]')?.addEventListener('change', (event) => {
        filters.page = event.target.value;
        remember();
        refreshRows();
    });

    let typing;
    root.querySelector('[data-filter="q"]')?.addEventListener('input', (event) => {
        clearTimeout(typing);
        typing = setTimeout(() => {
            filters.q = event.target.value;
            remember();
            refreshRows();
        }, 300);
    });

    const opened = open && rows.querySelector(`[data-row="${open}"]`);
    if (opened) {
        openChat(opened);
    }

    sync();
    setInterval(sync, SYNC_EVERY_MS);
    document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && sync());
}
