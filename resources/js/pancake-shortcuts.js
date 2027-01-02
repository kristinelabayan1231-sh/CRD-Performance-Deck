/**
 * Pancake Chats "/" shortcuts. In any textarea with data-shortcuts="<list url>", typing "/" then letters lists the
 * matching shortcuts (the person's own winning over the Team's); Enter, Tab or a click puts in the text in place of
 * "/keyword". The list is fetched once per page, on the first "/". Also: Edit toggles on the Shortcuts page and the
 * Inbox reply box's Copy and open Pancake, and the Settings → Rules word chips.
 */
let shortcutsPromise = null;

function loadShortcuts(url) {
    shortcutsPromise ??= fetch(url, { headers: { Accept: 'application/json' } })
        .then((response) => (response.ok ? response.json() : { shortcuts: [] }))
        .then((data) => data.shortcuts ?? [])
        .catch(() => {
            shortcutsPromise = null;

            return [];
        });

    return shortcutsPromise;
}

/** "/ab" right before the caret, at the start or after a space: returns { start, query } or null. */
function tokenBeforeCaret(textarea) {
    const before = textarea.value.slice(0, textarea.selectionStart);
    const match = before.match(/(^|\s)\/([a-z0-9_-]*)$/i);

    return match ? { start: before.length - match[2].length - 1, query: match[2].toLowerCase() } : null;
}

function matches(shortcuts, query) {
    const starts = shortcuts.filter((s) => s.keyword.startsWith(query));
    const contains = query ? shortcuts.filter((s) => !s.keyword.startsWith(query) && (s.keyword.includes(query) || s.text.toLowerCase().includes(query))) : [];

    return [...starts, ...contains].slice(0, 8);
}

function initPicker() {
    const popup = document.createElement('div');
    popup.className = 'shortcut-picker fixed z-50 hidden max-h-72 w-[min(28rem,calc(100vw-2rem))] overflow-y-auto rounded-xl border border-line bg-white p-1 shadow-lg';
    popup.setAttribute('role', 'listbox');
    document.body.append(popup);

    let state = null; // { textarea, token, items, active }

    const close = () => {
        popup.classList.add('hidden');
        state = null;
    };

    const render = () => {
        popup.replaceChildren(...(state.items.length
            ? state.items.map((item, index) => {
                const option = document.createElement('button');
                option.type = 'button';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', index === state.active ? 'true' : 'false');
                option.className = 'flex w-full flex-col items-start gap-0.5 rounded-lg px-2.5 py-1.5 text-left hover:bg-[#f6f6f5] aria-selected:bg-[#fff4cc]';
                const title = document.createElement('span');
                title.className = 'font-mono text-xs font-bold';
                title.textContent = `/${item.keyword}${item.mine ? '' : '  · Team'}`;
                const text = document.createElement('span');
                text.className = 'line-clamp-2 text-xs text-muted';
                text.textContent = item.text;
                option.append(title, text);
                option.addEventListener('mousedown', (event) => {
                    event.preventDefault();
                    state.active = index;
                    insert();
                });

                return option;
            })
            : [Object.assign(document.createElement('p'), { className: 'px-2.5 py-2 text-xs text-muted', textContent: 'No shortcut starts with that. Add one under Shortcuts.' })]));

        const rect = state.textarea.getBoundingClientRect();
        popup.classList.remove('hidden');
        const height = popup.offsetHeight;
        const below = window.innerHeight - rect.bottom > height + 8;
        popup.style.left = `${Math.max(16, Math.min(rect.left, window.innerWidth - popup.offsetWidth - 16))}px`;
        popup.style.top = `${below ? rect.bottom + 4 : Math.max(8, rect.top - height - 4)}px`;
        popup.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
    };

    const insert = () => {
        const item = state?.items[state.active];

        if (!item) {
            return close();
        }

        const { textarea, token } = state;
        const end = textarea.selectionStart;
        textarea.setRangeText(item.text, token.start, end, 'end');
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        close();
        textarea.focus();
    };

    document.addEventListener('input', async (event) => {
        const textarea = event.target;

        if (!(textarea instanceof HTMLTextAreaElement) || !textarea.dataset.shortcuts) {
            return;
        }

        const token = tokenBeforeCaret(textarea);

        if (!token) {
            return close();
        }

        const shortcuts = await loadShortcuts(textarea.dataset.shortcuts);

        if (tokenBeforeCaret(textarea)?.start !== token.start) {
            return;
        }

        state = { textarea, token, items: matches(shortcuts, token.query), active: 0 };
        render();
    });

    document.addEventListener('keydown', (event) => {
        if (!state || event.target !== state.textarea) {
            return;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const count = state.items.length || 1;
            state.active = (state.active + (event.key === 'ArrowDown' ? 1 : count - 1)) % count;
            render();
        } else if ((event.key === 'Enter' || event.key === 'Tab') && state.items.length) {
            event.preventDefault();
            insert();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            close();
        }
    });

    document.addEventListener('focusout', (event) => {
        if (state && event.target === state.textarea) {
            setTimeout(close, 100);
        }
    });
    window.addEventListener('resize', close);
}

function initEditToggles() {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-edit-toggle]');
        const form = button && document.getElementById(button.dataset.editToggle);

        if (form) {
            form.hidden = !form.hidden;
            button.textContent = form.hidden ? 'Edit' : 'Close';
            form.hidden || form.querySelector('textarea')?.focus();
        }
    });
}

/** Inbox reply box: copy what was written, then open the chat in Pancake to paste it (sending from here comes later). */
function initCopyReply() {
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy-reply]');

        if (!button) {
            return;
        }

        const box = button.closest('[data-reply-box]');
        const textarea = box?.querySelector('textarea');
        const note = box?.querySelector('[data-copy-note]');

        if (!textarea?.value.trim()) {
            textarea?.focus();

            return;
        }

        try {
            await navigator.clipboard.writeText(textarea.value);
            note && (note.textContent = 'Copied. Paste it in Pancake (Ctrl+V).');
        } catch {
            textarea.select();
            note && (note.textContent = 'Press Ctrl+C to copy, then paste it in Pancake.');

            return;
        }

        window.open(button.dataset.copyReply, '_blank', 'noopener');
    });
}

/** Settings → Rules word chips: Enter in "+ Add" adds a chip (with its hidden input), × removes one. */
function initWordChips() {
    document.addEventListener('keydown', (event) => {
        const input = event.target.closest?.('[data-chip-add]');

        if (!input || event.key !== 'Enter') {
            return;
        }

        event.preventDefault();
        const word = input.value.trim();
        const box = input.closest('[data-word-chips]');
        const taken = [...box.querySelectorAll('input[type="hidden"]')].some((hidden) => hidden.value.toLowerCase() === word.toLowerCase());

        if (!word || taken) {
            input.value = '';

            return;
        }

        const chip = document.createElement('span');
        chip.className = `flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold ${box.dataset.chipClass}`;
        chip.dataset.chip = '';
        const hidden = Object.assign(document.createElement('input'), { type: 'hidden', name: `${box.dataset.wordChips}[]`, value: word });
        const remove = Object.assign(document.createElement('button'), { type: 'button', className: 'opacity-60 hover:opacity-100', textContent: '×' });
        remove.dataset.chipRemove = '';
        remove.setAttribute('aria-label', `Remove ${word}`);
        chip.append(word, hidden, remove);
        input.before(chip);
        input.value = '';
    });

    document.addEventListener('click', (event) => {
        event.target.closest('[data-chip-remove]')?.closest('[data-chip]')?.remove();
    });
}

export function initPancakeShortcuts() {
    if (!document.querySelector('[data-shortcut-scope]')) {
        return;
    }

    initPicker();
    initEditToggles();
    initCopyReply();
    initWordChips();
}
