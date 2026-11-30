// The redesign's finishing touches on every module page (the approved mockup's shared rules), added on load without
// moving anything: gradient number tiles turn quiet, rows of number cards become ribbons (big display figures in the
// chart colours), names in a table's first column (headed CRA, Team, Customer or Name) get initials, up to two
// money/count columns get light in-cell bars, NET INCOME rows turn green or red, the Running Sales CRA cards stand as a
// podium, and a few wide lists get a Cards / Table switch. Styles: app.css "Module pages". Pages with their own design
// (the Dashboard, the Presentation Board, the trackers, Settings) set <main data-skin="off">.

const FIGURE = '[class*="text-3xl"], [class*="text-2xl"], [class*="text-xl"]';
const SKIP = 'table, dialog, [data-presentation-board], [data-board-file]';
const BAR_COLUMN = /sales|amount|spent|total|orders|left|rate|cvr|conv|%|catered/i;
const NAME_COLUMN = /^(cras?|cra name|assigned seller|seller|customer|customer name|name|team)$/i;
const TOTAL_ROW = /^(total|team|overall|all cras)\b|^crd$/i;
const CARD_PAGES = ['/cvr-tracker', '/cancelled-orders', '/call-recordings', '/customers/high-value'];

function initials(name) {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .map((word) => word[0])
        .slice(0, 2)
        .join('')
        .toUpperCase();
}

function avatar(name) {
    const badge = document.createElement('span');
    badge.className = 'av';
    badge.setAttribute('aria-hidden', 'true');
    badge.textContent = initials(name);

    return badge;
}

/** White-text gradient number tiles (gold, black, teal) become quiet white cards; cream-text tiles (VIP) stay. */
function markQuietTiles(main) {
    main.querySelectorAll('.text-white[class*="bg-gradient-to-br"]:is(.overflow-hidden, .flex.rounded-xl):not(span)').forEach((tile) => {
        if (!tile.closest(SKIP)) {
            tile.classList.add('kt');
        }
    });
}

/** Grids of 3–8 short white number cards become a ribbon. */
function markRibbons(main) {
    main.querySelectorAll('div[class*="grid"], section[class*="grid"]').forEach((grid) => {
        const cards = [...grid.children];
        if (cards.length < 3 || cards.length > 8 || grid.closest(SKIP)) {
            return;
        }
        const allCards = cards.every(
            (card) => card.matches('.kt') || (card.matches('.bg-white') && card.querySelector(FIGURE) && card.textContent.trim().length < 260),
        );
        if (!allCards) {
            return;
        }
        grid.classList.add('rib');
        grid.classList.toggle('many', cards.length > 4);
    });
}

function columnValue(cell) {
    const text = cell.textContent.trim();

    return /^[₱\d,.%\s]+$/.test(text) && /\d/.test(text) ? parseFloat(text.replace(/[₱,%\s]/g, '')) : NaN;
}

function decorateTable(table) {
    if (table.closest('dialog, [data-presentation-board], [data-board-file]')) {
        return;
    }
    const headRow = table.tHead?.rows[table.tHead.rows.length - 1];
    const labels = [...(headRow?.cells ?? [])].map((cell) => cell.textContent.trim().replace(/\s+/g, ' '));
    // Rows shown on load only: rows that open under another (a CRA's products) keep their own look.
    const rows = [...table.tBodies].flatMap((body) => [...body.rows]).filter((row) => !row.hidden);
    // A first header cell spanning the header rows (Report Summary's TEAM) names the column too.
    const firstLabel = table.tHead?.rows[0]?.cells[0]?.textContent.trim() ?? '';
    const namesColumn = NAME_COLUMN.test(labels[0] ?? '') || NAME_COLUMN.test(firstLabel);

    rows.slice(0, 400).forEach((row) => {
        const cell = row.cells[0];
        if (!cell) {
            return;
        }
        const text = cell.textContent.trim();
        const name = text.split(/\s{2,}|\n/)[0].trim();
        if (namesColumn && /^[A-Z]/.test(name) && !TOTAL_ROW.test(name) && text.length < 90 && !cell.querySelector('.av, .rounded-full.place-items-center, input, select, img')) {
            (cell.querySelector(':scope > .flex') ?? cell).prepend(avatar(name));
        }
        if (/^NET INCOME/i.test(name)) {
            row.classList.add(/^\s*[-(]/.test(row.cells[1]?.textContent ?? '') ? 'money-neg' : 'money-net');
        } else if (/^(Gross Profit|Gross Sales)$/i.test(name)) {
            row.classList.add('money-gross');
        }
    });

    if (!labels.length || rows.length < 3 || table.querySelector('input, select')) {
        return;
    }
    let bars = 0;
    labels.forEach((label, index) => {
        if (bars > 1 || !BAR_COLUMN.test(label)) {
            return;
        }
        const cells = rows
            .filter((row) => row.cells.length === labels.length && !TOTAL_ROW.test(row.cells[0]?.textContent.trim() ?? ''))
            .map((row) => row.cells[index]);
        const values = cells.map(columnValue);
        const valid = values.filter((value) => value >= 0);
        if (valid.length < 3 || cells.some((cell) => cell.style.background || cell.style.backgroundColor)) {
            return;
        }
        const peak = Math.max(...valid);
        if (!peak) {
            return;
        }
        bars++;
        cells.forEach((cell, row) => {
            if (values[row] > 0) {
                cell.classList.add('db', bars > 1 ? 'db-2' : 'db-1');
                cell.style.setProperty('--w', `${(values[row] / peak) * 92}%`);
            }
        });
    });
}

/** Wide lists (9+ columns) on CARD_PAGES can also be read as cards, one per row; the choice is kept per page. */
function addCardsView(main) {
    if (!CARD_PAGES.includes(location.pathname)) {
        return;
    }
    main.querySelectorAll('table').forEach((table, index) => {
        const headRow = table.tHead?.rows[table.tHead.rows.length - 1];
        const labels = [...(headRow?.cells ?? [])].map((cell) => cell.textContent.trim().replace(/\s+/g, ' '));
        const rows = [...table.tBodies].flatMap((body) => [...body.rows]).filter((row) => row.cells.length === labels.length);
        if (labels.length < 9 || !rows.length || table.closest('dialog')) {
            return;
        }
        rows.forEach((row) =>
            [...row.cells].forEach((cell, column) => {
                if (cell.colSpan === 1 && labels[column]) {
                    cell.dataset.l = labels[column];
                    cell.classList.toggle('hot', /days since/i.test(labels[column]));
                }
            }),
        );
        const key = `view:${location.pathname}:${index}`;
        const bar = document.createElement('div');
        bar.className = 'vw';
        bar.innerHTML =
            '<div class="vt" role="group" aria-label="View"><button type="button" data-v="cards">Cards</button><button type="button" data-v="table">Table</button></div>';
        table.parentElement.before(bar);
        const show = (view) => {
            table.classList.toggle('cards', view === 'cards');
            bar.querySelectorAll('button').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.v === view)));
        };
        bar.addEventListener('click', (event) => {
            const view = event.target.closest('[data-v]')?.dataset.v;
            if (view) {
                show(view);
                try {
                    localStorage.setItem(key, view);
                } catch {}
            }
        });
        let saved = 'table';
        try {
            saved = localStorage.getItem(key) === 'cards' ? 'cards' : 'table';
        } catch {}
        show(saved);
    });
}

/** Running Sales: the CRA cards stand as a podium, the leader's card widest. */
function markPodium(main) {
    const section = [...main.querySelectorAll('section')].find((s) => /CRA running sales/.test(s.querySelector('h2')?.textContent ?? ''));
    const body = section?.lastElementChild;
    const grid = body && ([...body.children].find((child) => child.children.length > 2) ?? body);
    if (grid && grid.children.length > 2 && !grid.closest('table')) {
        grid.classList.add('pod');
    }
}

export function initPageSkin() {
    const main = document.querySelector('main');
    if (!main || main.dataset.skin === 'off') {
        return;
    }
    markQuietTiles(main);
    markRibbons(main);
    main.querySelectorAll('table').forEach((table) => decorateTable(table));
    markPodium(main);
    addCardsView(main);
}
