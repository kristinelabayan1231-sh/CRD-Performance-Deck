// Actual Income: each box saves when it changes (empty clears it), then the cards are redrawn from the server.
async function send(url, body) {
    const response = await fetch(url, {
        method: 'PUT',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '',
        },
        body: JSON.stringify(body),
    });
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
}

const money = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const format = (value) => money.format(Math.abs(value) < 0.005 ? 0 : value);

/**
 * Moves a card's figures while a box is typed in, the way ActualIncome works them out on the server (editSheetLine on
 * a sheet month; craCard/departmentCard/derive on a live month), so the totals, % and the other cards follow each key.
 * The cards are still redrawn from the server once the amount is saved.
 */
function liveTotals(host) {
    const row = (card, key) => card.querySelector(`tr[data-line="${key}"]`);
    const get = (card, key) => Number(row(card, key)?.dataset.value || 0);
    const set = (card, key, value) => {
        const line = row(card, key);
        if (line) line.dataset.value = value === null ? '' : String(value);
    };
    // The lines between two lines of a card, in card order (sheet-only lines included where the card has them).
    const between = (card, from, to) => {
        const keys = [...card.querySelectorAll('tr[data-line]')].map((line) => line.dataset.line);
        return keys.slice(keys.indexOf(from) + 1, keys.indexOf(to));
    };

    const change = (card, key, by, touched) => {
        if (!by || !row(card, key)) return;
        const grid = host.firstElementChild;
        const live = grid.dataset.fromSheet !== '1';
        const type = card.dataset.actualIncomeCard;
        touched.add(card);
        set(card, key, get(card, key) + by);

        // A CRA or staff card's Shipping, Fulfillment and COD Fee follow its orders and delivered sales.
        if (live && type !== 'department') {
            if (key === 'orders') {
                change(card, 'shipping', by * Number(grid.dataset.shippingPerOrder), touched);
                change(card, 'fulfillment', by * Number(grid.dataset.fulfillmentPerOrder), touched);
            }
            if (key === 'delivered') change(card, 'cod', by * Number(grid.dataset.codRate), touched);
        }

        const unfulfilled = key === 'gross' ? by : ['cancelled', 'fulfilled', 'returns', 'delivered'].includes(key) ? -by : 0;
        const grossProfit = key === 'delivered' ? by : ['tax', 'product_cost'].includes(key) ? -by : 0;
        const selling = between(card, 'gross_profit', 'selling').includes(key) ? by : 0;
        const operating = between(card, 'income_before_opex', 'operating').includes(key) ? by : 0;
        set(card, 'unfulfilled', get(card, 'unfulfilled') + unfulfilled);
        set(card, 'gross_profit', get(card, 'gross_profit') + grossProfit);
        set(card, 'selling', get(card, 'selling') + selling);
        set(card, 'income_before_opex', get(card, 'income_before_opex') + grossProfit - selling);
        set(card, 'operating', get(card, 'operating') + operating);
        set(card, 'net_income', get(card, 'net_income') + grossProfit - selling - operating);
        if (['orders', 'target_leads'].includes(key)) set(card, 'conversion', get(card, 'target_leads') > 0 ? get(card, 'orders') / get(card, 'target_leads') : null);
        if (['orders', 'gross'].includes(key)) set(card, 'aov', get(card, 'orders') > 0 ? get(card, 'gross') / get(card, 'orders') : null);

        if (!live) return;
        const line = row(card, key);
        // The CRD card adds up the CRA and staff cards; its typed costs are shared onto the CRA cards (not staff).
        if (type !== 'department' && line.dataset.crdSource === 'sum') {
            change(host.querySelector('[data-actual-income-card="department"]'), key, by, touched);
        }
        if (type === 'department') {
            const split = { share: Number(grid.dataset.craCount), research: Number(grid.dataset.researchSplit) }[line.dataset.craSource];
            if (split) host.querySelectorAll('[data-actual-income-card="cra"]').forEach((cra) => change(cra, key, by / split, touched));
        }
    };

    const show = (card) => {
        card.querySelectorAll('tr[data-line]').forEach((line) => {
            const raw = line.dataset.value;
            const value = raw === '' ? null : Number(raw);
            const shown = line.querySelector('[data-shown]');
            if (shown) shown.textContent = value === null ? '—' : line.dataset.kind === 'percent' ? `${format(value * 100)}%` : format(value);
            const percent = line.querySelector('[data-percent-of]');
            if (percent) {
                const base = get(card, percent.dataset.percentOf);
                percent.textContent = base > 0 ? `${format((value ?? 0) / base * 100)}%` : '';
            }
            if (line.dataset.kind === 'net') line.classList.toggle('text-coral-700', value < 0);
        });
    };

    return (input) => {
        const raw = input.value.replace(/[,%₱\s]/g, '');
        // An empty box is its placeholder: the amount from the orders, or 0.
        const value = Number(raw === '' ? input.placeholder.replace(/,/g, '') : raw);
        if (Number.isNaN(value) || value < 0) return;
        const card = input.closest('[data-actual-income-card]');
        const line = input.closest('tr[data-line]');
        const touched = new Set();
        change(card, line.dataset.line, value - Number(line.dataset.value || 0), touched);
        touched.forEach(show);
    };
}

export function initActualIncome() {
    const root = document.querySelector('[data-actual-income]');
    if (!root) return;
    const host = root.querySelector('[data-actual-income-cards]');

    const redraw = async () => {
        const response = await fetch(root.dataset.cardsUrl, { headers: { 'X-Actual-Income-Cards': '1', Accept: 'text/html' } });
        if (!response.ok) return;
        // Keep the box the user tabbed into focused after the cards are redrawn.
        const focused = document.activeElement?.closest?.('[data-actual-income-input]');
        const selector = focused ? `[data-actual-income-input][data-cra="${focused.dataset.cra}"][data-staff="${focused.dataset.staff}"][data-field="${focused.dataset.field}"]` : null;
        // ...and the row of cards where it was scrolled to.
        const scrolled = host.firstElementChild?.scrollLeft ?? 0;
        host.innerHTML = await response.text();
        if (host.firstElementChild) host.firstElementChild.scrollLeft = scrolled;
        if (selector) host.querySelector(selector)?.focus({ preventScroll: true });
    };

    const preview = liveTotals(host);
    root.addEventListener('input', (event) => {
        const input = event.target.closest('[data-actual-income-input]');
        if (input) preview(input);
    });

    root.addEventListener('change', async (event) => {
        const input = event.target.closest('[data-actual-income-input]');
        if (!input) return;
        const raw = input.value.replace(/[,%₱\s]/g, '');
        const value = raw === '' ? null : Number(raw);
        if (value !== null && (Number.isNaN(value) || value < 0)) {
            input.classList.add('border-coral');
            input.title = 'Type a number of 0 or more.';
            return;
        }
        try {
            await send(root.dataset.url, { month: root.dataset.month, cra: input.dataset.cra || null, staff: input.dataset.staff || null, field: input.dataset.field, value });
            input.classList.remove('border-coral');
            input.title = '';
            await redraw();
        } catch {
            input.classList.add('border-coral');
            input.title = "Couldn't save; try again.";
        }
    });
}
