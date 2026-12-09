// Settings → SMS Reminders → AI conversation flow (resources/views/settings/sms-ai-flow.blade.php): the node canvas with
// zoom, a drawer per step, live previews of each text with sample values, and the Order format, Delivery days, Publish
// and History dialogs. Repeated rows (format lines, areas, conditions) get their field names numbered on submit.

const ZOOMS = { min: 0.5, max: 1.2, fit: 0.8 };
const smsCount = (text) => `${text.length} characters · ${text.length <= 160 ? 1 : Math.ceil(text.length / 153)} SMS`;
const titleCase = (text) => text.replace(/\b([a-z])/g, (c) => c.toUpperCase()).replace(/\b(De|Del|Of)\b/g, (w) => w.toLowerCase());
const normalize = (text) => text.toLowerCase().replace(/[-_]/g, ' ').replace(/\s+/g, ' ').trim().replace(/^province of /, '');

export function initAiFlow() {
    const page = document.querySelector('[data-ai-flow]');
    if (!page) {
        return;
    }

    const sample = JSON.parse(page.dataset.sample || '{}');
    const fill = (text) => Object.keys(sample).reduce((out, key) => out.split(key).join(sample[key]), text || '');

    initZoom(page);
    initDrawers(page);
    page.querySelectorAll('[data-flow-text]').forEach((box) => initText(box, fill));
    initDialogs();
    initRows();
    initRules();
    initFormat(fill);
    initDays();

    // Confirm before deleting a follow-up or discarding the draft.
    document.querySelectorAll('[data-flow-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.flowConfirm)) {
                event.preventDefault();
            }
        });
    });
}

function initZoom(page) {
    const board = page.querySelector('[data-flow-board]');
    const sizer = page.querySelector('[data-flow-sizer]');
    const zoomed = page.querySelector('[data-flow-zoomed]');
    const label = page.querySelector('[data-flow-zoom-label]');
    let zoom = Number(localStorage.getItem('ai-flow-zoom')) || ZOOMS.fit;

    const apply = () => {
        zoom = Math.max(ZOOMS.min, Math.min(ZOOMS.max, Math.round(zoom * 100) / 100));
        zoomed.style.transform = `scale(${zoom})`;
        sizer.style.width = `${Math.round(Number(sizer.dataset.width) * zoom) + 40}px`;
        sizer.style.height = `${Math.round(Number(sizer.dataset.height) * zoom) + 20}px`;
        label.textContent = `${Math.round(zoom * 100)}%`;
        localStorage.setItem('ai-flow-zoom', String(zoom));
    };
    page.querySelectorAll('[data-flow-zoom]').forEach((button) => {
        button.addEventListener('click', () => {
            const step = Number(button.dataset.flowZoom);
            zoom = step === 0 ? Math.min(ZOOMS.max, Math.max(ZOOMS.min, (board.clientWidth - 20) / Number(sizer.dataset.width))) : zoom + step * 0.1;
            apply();
        });
    });
    apply();
}

function initDrawers(page) {
    const nodes = page.querySelectorAll('[data-flow-node]');
    const drawers = page.querySelectorAll('[data-flow-drawer]');

    const open = (id) => {
        drawers.forEach((drawer) => { drawer.hidden = drawer.dataset.flowDrawer !== id; });
        nodes.forEach((node) => node.setAttribute('aria-pressed', node.dataset.flowNode === id ? 'true' : 'false'));
        const url = new URL(window.location.href);
        if (id) {
            url.searchParams.set('step', id);
        } else {
            url.searchParams.delete('step');
        }
        window.history.replaceState(null, '', url);
    };

    nodes.forEach((node) => node.addEventListener('click', () => open(node.dataset.flowNode)));
    page.querySelectorAll('[data-flow-close]').forEach((button) => button.addEventListener('click', () => open(null)));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !document.querySelector('dialog[open]')) {
            open(null);
        }
    });

    const step = page.dataset.openStep;
    if (step && page.querySelector(`[data-flow-drawer="${CSS.escape(step)}"]`)) {
        open(step);
        page.querySelector(`[data-flow-node="${CSS.escape(step)}"]`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
}

function initText(box, fill) {
    const body = box.querySelector('[data-flow-body]');
    const preview = box.querySelector('[data-flow-preview]');
    const count = box.querySelector('[data-flow-count]');
    const update = () => {
        const text = fill(body.value.trim());
        preview.textContent = text;
        count.textContent = smsCount(text);
    };

    box.querySelectorAll('[data-flow-var]').forEach((button) => {
        button.addEventListener('click', () => {
            const at = body.selectionStart ?? body.value.length;
            body.setRangeText(button.dataset.flowVar, at, body.selectionEnd ?? at, 'end');
            body.focus();
            update();
        });
    });
    body.addEventListener('input', update);
    box.closest('form')?.querySelector('[data-flow-reset]')?.addEventListener('click', () => {
        box.closest('form').querySelectorAll('[data-flow-body]').forEach((field) => {
            field.value = field.dataset.default;
            field.dispatchEvent(new Event('input'));
        });
    });
    update();
}

function initDialogs() {
    document.querySelectorAll('[data-flow-dialog]').forEach((button) => {
        button.addEventListener('click', () => {
            document.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close());
            document.getElementById(button.dataset.flowDialog)?.showModal();
        });
    });
    document.querySelectorAll('[data-flow-dialog-close]').forEach((button) => {
        button.addEventListener('click', () => button.closest('dialog')?.close());
    });
    document.querySelectorAll('dialog[id^="flow-"]').forEach((dialog) => {
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                dialog.close();
            }
        });
    });
    const page = document.querySelector('[data-ai-flow]');
    if (page.dataset.openDialog) {
        document.getElementById(`flow-${page.dataset.openDialog}`)?.showModal();
    }
}

// Rows named `prefix[i][field]` on submit, in their order on the page.
function initRows() {
    document.querySelectorAll('[data-flow-form]').forEach((form) => {
        form.addEventListener('submit', () => {
            const counters = {};
            form.querySelectorAll('[data-flow-row]').forEach((row) => {
                const prefix = row.dataset.flowRow;
                const index = counters[prefix] = (counters[prefix] ?? -1) + 1;
                row.querySelectorAll('[data-name]').forEach((field) => {
                    field.name = `${prefix}[${index}][${field.dataset.name}]`;
                });
            });
        });
    });
    document.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-flow-row-remove]');
        if (remove) {
            remove.closest('[data-flow-row]')?.remove();
            document.querySelector('[data-flow-format]')?.dispatchEvent(new Event('input'));
        }
    });
}

function initRules() {
    const showValue = (row) => {
        const field = row.querySelector('[data-flow-rule-field]').value;
        row.querySelectorAll('[data-for]').forEach((el) => {
            const fits = el.dataset.for.split(' ').includes(field);
            el.hidden = !fits;
            el.disabled = !fits;
        });
        const op = row.querySelector('[data-name="op"]');
        if (op.selectedOptions[0]?.disabled) {
            op.value = [...op.options].find((option) => !option.disabled)?.value;
        }
    };
    document.querySelectorAll('[data-flow-drawer="ifpromo"]').forEach((drawer) => {
        const list = drawer.querySelector('[data-flow-rules]');
        const template = drawer.querySelector('[data-flow-rule-template]');
        list.querySelectorAll('[data-flow-row]').forEach(showValue);
        list.addEventListener('change', (event) => {
            if (event.target.matches('[data-flow-rule-field]')) {
                showValue(event.target.closest('[data-flow-row]'));
            }
        });
        drawer.querySelector('[data-flow-rule-add]').addEventListener('click', () => {
            const row = template.content.firstElementChild.cloneNode(true);
            list.append(row);
            showValue(row);
        });
    });
}

function initFormat(fill) {
    const form = document.querySelector('[data-flow-format]');
    if (!form) {
        return;
    }
    const lines = form.querySelector('[data-fmt-lines]');
    const preview = form.querySelector('[data-fmt-preview]');
    const count = form.querySelector('[data-fmt-count]');
    const value = (key) => form.querySelector(`[data-fmt="${key}"]`);
    let promo = true;
    let days = form.querySelector('[data-fmt-area][aria-pressed="true"]')?.dataset.fmtArea.split('-') ?? ['2', '3'];
    const orders = ['3x CanPro Guyabano (2 box + 1 free)', '5x CanPro Guyabano'];

    const render = () => {
        const total = promo ? value('total_promo').value.split('{amount}').join('899') : value('total_no_promo').value;
        const body = [...lines.querySelectorAll('[data-flow-row]')]
            .filter((row) => row.querySelector('[data-fmt-line-on]').checked)
            .map((row) => {
                const label = row.querySelector('[data-fmt-line-label]').value.trim();
                const key = row.querySelector('[data-name="key"]').value;
                const text = row.querySelector('[data-fmt-line-text]');
                const shown = text ? text.value.trim() : key === 'total' ? total : key === 'order' ? orders[promo ? 0 : 1] : fill(`{${key}}`);
                return `${label}: ${shown}`;
            }).join('\n');
        const delivery = value('delivery_on').checked
            ? `${value('delivery_label').value.trim()}: ${value('delivery_days').value.split('{min}').join(days[0]).split('{max}').join(days[1])}` : '';
        const text = [value('title').value.trim(), body, delivery, fill(value('closing').value.trim())].filter(Boolean).join('\n\n');
        preview.textContent = text;
        count.textContent = smsCount(text);
    };

    form.addEventListener('input', render);
    form.addEventListener('change', render);
    form.addEventListener('click', (event) => {
        const move = event.target.closest('[data-fmt-move]');
        if (move) {
            const row = move.closest('[data-flow-row]');
            if (move.dataset.fmtMove === '-1' && row.previousElementSibling) {
                row.previousElementSibling.before(row);
            } else if (move.dataset.fmtMove === '1' && row.nextElementSibling) {
                row.nextElementSibling.after(row);
            }
            render();
        }
        const promoButton = event.target.closest('[data-fmt-promo]');
        if (promoButton) {
            promo = promoButton.dataset.fmtPromo === '1';
            form.querySelectorAll('[data-fmt-promo]').forEach((b) => b.setAttribute('aria-pressed', b === promoButton ? 'true' : 'false'));
            render();
        }
        const area = event.target.closest('[data-fmt-area]');
        if (area) {
            days = area.dataset.fmtArea.split('-');
            form.querySelectorAll('[data-fmt-area]').forEach((b) => b.setAttribute('aria-pressed', b === area ? 'true' : 'false'));
            render();
        }
    });
    form.querySelector('[data-fmt-add]').addEventListener('click', () => {
        lines.append(form.querySelector('[data-fmt-line-template]').content.firstElementChild.cloneNode(true));
        render();
    });
    form.querySelector('[data-fmt-reset]').addEventListener('click', (event) => {
        const defaults = JSON.parse(event.currentTarget.dataset.default);
        const conf = defaults.confirmation;
        value('title').value = conf.title;
        value('closing').value = conf.closing;
        value('delivery_label').value = conf.delivery_label;
        value('delivery_on').checked = conf.delivery_on;
        Object.entries(defaults.texts).forEach(([key, text]) => { value(key).value = text; });
        const rows = [...lines.querySelectorAll('[data-flow-row]')];
        rows.filter((row) => row.querySelector('[data-fmt-line-text]')).forEach((row) => row.remove());
        conf.lines.forEach((line) => {
            const row = rows.find((r) => r.querySelector('[data-name="key"]').value === line.key);
            if (row) {
                row.querySelector('[data-fmt-line-label]').value = line.label;
                row.querySelector('[data-fmt-line-on]').checked = line.on;
                lines.append(row);
            }
        });
        render();
    });
    render();
}

function initDays() {
    const form = document.querySelector('[data-flow-days]');
    if (!form) {
        return;
    }
    const rows = form.querySelector('[data-days-rows]');

    const chips = (row) => {
        const hidden = row.querySelector('[data-area-provinces]');
        const box = row.querySelector('[data-area-chips]');
        if (!hidden) {
            return;
        }
        const list = hidden.value.split(',').filter(Boolean);
        box.replaceChildren(...list.map((province) => {
            const chip = document.createElement('span');
            chip.className = 'inline-flex h-6 items-center gap-1 rounded-md bg-canvas px-2 text-[0.7rem]';
            chip.textContent = titleCase(province);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = '×';
            remove.setAttribute('aria-label', `Remove ${titleCase(province)}`);
            remove.className = 'font-bold text-muted hover:text-coral-700';
            remove.addEventListener('click', () => {
                hidden.value = list.filter((p) => p !== province).join(',');
                chips(row);
            });
            chip.append(remove);
            return chip;
        }));
    };

    const add = (row, input) => {
        const province = normalize(input.value);
        input.value = '';
        if (!province) {
            return;
        }
        // One area per province: taken out of any other.
        rows.querySelectorAll('[data-area-row]').forEach((other) => {
            const hidden = other.querySelector('[data-area-provinces]');
            if (hidden && other !== row) {
                hidden.value = hidden.value.split(',').filter((p) => p && p !== province).join(',');
                chips(other);
            }
        });
        const hidden = row.querySelector('[data-area-provinces]');
        hidden.value = [...new Set([...hidden.value.split(',').filter(Boolean), province])].join(',');
        chips(row);
    };

    const wire = (row) => {
        chips(row);
        const input = row.querySelector('[data-area-add]');
        input?.addEventListener('change', () => add(row, input));
        input?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                add(row, input);
            }
        });
    };

    rows.querySelectorAll('[data-area-row]').forEach(wire);
    form.querySelector('[data-days-add]').addEventListener('click', () => {
        const row = form.querySelector('[data-days-template]').content.firstElementChild.cloneNode(true);
        rows.append(row);
        wire(row);
        row.querySelector('[data-name="label"]').focus();
    });
}
