/**
 * Presentation Board → Texting + AI: a click on a card opens the customers behind it. The rows are fetched once, on the
 * first click (presentation-board.texting); the month's figures come with the page (data-texting-data).
 */

const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const num = (n) => Number(n).toLocaleString('en-US');
const peso = (n) => '₱' + Math.round(n).toLocaleString('en-US');
const pct = (part, whole) => (whole > 0 ? ((part / whole) * 100).toFixed(1) + '%' : '—');
const sum = (rows, of) => rows.reduce((total, row) => total + of(row), 0);

const head = (title, line) => `<div class="ai-dh"><div><h3 id="texting-dialog-title">${title}</h3><p class="ai-mut">${line}</p></div><button type="button" class="ai-x" data-texting-close aria-label="Close">✕</button></div>`;
const facts = (list) => `<div class="ai-facts">${list.map(([value, label]) => `<span><b>${value}</b>${label}</span>`).join('')}</div>`;
const note = (text) => `<p class="ai-note">${text}</p>`;
const table = (columns, rows) => rows.length
    ? `<div class="ai-scroll"><table class="ai-tbl"><thead><tr>${columns.map((c) => `<th scope="col">${c}</th>`).join('')}</tr></thead><tbody>${rows.map((row) => `<tr>${row.map((cell) => `<td>${cell}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`
    : note('Nothing to show here yet.');
const who = (row) => `<b>${esc(row.n)}</b><small>number ending ${esc(row.p)}</small>`;
const people = (rows) => new Set(rows.map((row) => row.id)).size;

export function initPresentationBoardTexting() {
    const section = document.querySelector('[data-board-texting]');

    if (!section) {
        return;
    }

    const month = JSON.parse(section.querySelector('[data-texting-data]').textContent);
    const dialog = section.querySelector('[data-texting-dialog]');
    const body = section.querySelector('[data-texting-body]');
    const share = (sales) => pct(sales, month.gross);
    let data = null;
    let view = null;
    let cra = '';
    let picked = '';

    const mine = (rows) => rows.filter((row) => !cra || row.cra === cra);
    const craFilter = (rows, count = '') => `<label class="ai-filter">CRA <select data-texting-cra><option value="">All CRAs</option>${[...new Set(rows.map((row) => row.cra))].sort().map((name) => `<option${name === cra ? ' selected' : ''}>${esc(name)}</option>`).join('')}</select><span class="ai-mut">${count}</span></label>`;
    const chips = (label, options) => `<div class="ai-filter" role="group" aria-label="${label}">${options.map(([key, text]) => `<button type="button" class="ai-chip" data-texting-pick="${esc(key)}" aria-pressed="${key === picked}">${esc(text)}</button>`).join('')}</div>`;
    const kinds = (rows) => Object.entries(rows.reduce((counts, row) => ({ ...counts, [row.k]: (counts[row.k] || 0) + 1 }), {})).sort((a, b) => b[1] - a[1]);

    const orderRows = (base) => {
        const rows = mine(base).filter((order) => !picked || (picked === 'confirmed' ? order.c : order.what === picked));
        const steps = data.steps.map((step) => step.what).filter((what) => base.some((order) => order.what === what));

        return facts([[num(rows.length), 'Orders'], [peso(sum(rows, (o) => o.amt)), 'Sales'], [share(sum(rows, (o) => o.amt)), `Of ${month.month} sales`], [num(rows.filter((o) => o.c).length), 'Confirmed from the text']])
            + craFilter(base)
            + (view === 'sure' ? '' : chips('Which text', [['', 'All texts'], ['confirmed', 'Confirmed only'], ...steps.map((what) => [what, what])]))
            + table(['Customer', 'Text', 'Ordered', 'Product', 'Sales'], rows.map((o) => [who(o), `${esc(o.what)}<small>${esc(o.sent)} · ${esc(o.cra)}</small>`, `${esc(o.ord)}<small>${esc(o.st)}</small>`, `${esc(o.items)}${o.ai ? '<small>AI helped</small>' : ''}`, `<b>${peso(o.amt)}</b>${o.c ? '<small>Confirmed</small>' : ''}`]));
    };
    const limits = () => {
        const back = data.after.filter((o) => o.back).length;

        return note(`Some of these customers may have ordered without the text. Only the confirmed ones are sure: made on this site after the text, or the customer said yes and was marked reordered. Only orders sold by a CRA account count, as in the ${month.month} total; canceled ones are left out.${back ? ` ${back} were returned or are on the way back.` : ''}`);
    };
    const chat = (o) => `<details class="ai-ord"><summary><span><b>${esc(o.n)}</b><small>ending ${esc(o.p)} · ${esc(o.cra)}</small></span><span>${esc(o.items)}<small>Ordered ${esc(o.ord)}</small></span><span class="r"><b>${peso(o.amt)}</b><small>${esc(o.st)} · chat ▾</small></span></summary>
        <div class="ai-chat"><span><span class="ai-tag${o.full ? '' : ' p'}">${o.full ? 'Full order taken by the AI' : 'AI read the reply, CRA closed it'}</span></span>${o.chat.map(([at, from, text]) => `<div class="ai-msg ${from === 'c' ? 'c' : 'a'}"><small>${from === 'c' ? 'Customer' : 'AI'} · ${esc(at)}</small>${esc(text)}</div>`).join('')}<div class="ai-msg e">Order placed ${esc(o.ord)} · ${peso(o.amt)}</div></div></details>`;
    const answered = (rows) => facts(kinds(mine(rows)).map(([kind, n]) => [num(n), esc(kind)])) + craFilter(rows, `${num(mine(rows).length)} replies`)
        + table(['Customer', 'What they said', 'Read as', 'Replied', 'CRA'], mine(rows).map((r) => [who(r), esc(r.b), esc(r.k), esc(r.at), esc(r.cra)]));

    const views = {
        after: () => head('Orders within 7 days of a text', 'One order per text, counted under the last text the customer got before ordering.') + orderRows(data.after) + limits(),
        sure: () => head('Orders confirmed from a text', 'From the Orders Confirmed tab: the ones sold by a CRA account and not canceled.') + orderRows(data.after.filter((o) => o.c)),
        followups: () => {
            const { confirmed, all } = month.follow_up_orders;

            return head('Orders after a follow-up', `${num(confirmed)} are confirmed from the follow-up. The other ${num(all - confirmed)} ordered within 7 days of one, but we can’t be sure it was because of the text.`)
                + orderRows(data.after.filter((o) => o.what !== 'Restock text')) + limits() + '<p class="ai-h4">Each step of the follow-ups</p>'
                + table(['Text', 'Sent', 'Got a reply', 'Orders within 7 days', 'Confirmed', 'Sales', 'Order rate'], data.steps.map((s) => [`<b>${esc(s.what)}</b>`, num(s.sent), `${num(s.replied)}<small>${pct(s.replied, s.sent)}</small>`, num(s.orders), `<b>${num(s.confirmed)}</b>`, peso(s.sales),
                    s.settled ? `<b>${pct(s.settled_orders, s.settled)}</b><small>${num(s.settled_orders)} of ${num(s.settled)}</small>` : '<span class="ai-mut">Too early</span>']))
                + note(`Order rate counts only texts sent more than 7 days ago, so new texts don’t pull it down. Orders are the ones placed in ${month.month}.`);
        },
        cras: () => head('Texting by CRA', `Restock texts and follow-ups sent ${month.range}.`)
            + facts([[num(month.texts.sent), 'Texts sent'], [num(month.texts.customers), `Customers texted, of ${num(month.texts.listed)} on the lists`], [num(month.replied.customers), 'Customers replied'], [num(month.after.orders), 'Orders after a text']])
            + table(['CRA', 'Texts sent', 'Of which follow-ups', 'Customers replied', 'Orders after a text', 'Sales'], data.cras.map((c) => [`<b>${esc(c.cra)}</b>`, num(c.sent), num(c.follow_ups), num(c.replied), `<b>${num(c.orders)}</b>`, peso(c.sales)]))
            + note(`Of the customers on the lists, ${num(month.texts.waiting)} not texted yet are still waiting for their turn. Texts that did not go through are not counted. A customer who replied to two CRAs counts once in the total.`),
        days: () => {
            const quiet = month.days.filter((d) => d.restock + d.follow_ups === 0).map((d) => d.day);

            return head(`${month.month} day by day`, 'Texts sent, customers who replied and orders placed each day.')
                + table(['Day', 'Restock texts', 'Follow-ups', 'Customers replied', 'Orders after a text', 'Sales'], [...month.days].reverse().map((d) => [`<b>${esc(d.day)}</b>`, num(d.restock), num(d.follow_ups), num(d.replied), `<b>${num(d.orders)}</b>`, peso(d.sales)]))
                + (quiet.length ? note(`No texts went out on ${esc(quiet.join(', '))}.`) : '');
        },
        replies: () => {
            const all = mine(data.replies);

            return head('Customers who replied', `Every reply received ${month.range}, newest first.`) + craFilter(data.replies, `${num(all.length)} replies from ${num(people(all))} customers`)
                + chips('Kind of reply', [['', 'All'], ...kinds(all).map(([kind, n]) => [kind, `${kind} ${n}`])])
                + table(['Customer', 'Reply', 'Read as', 'When', 'CRA'], all.filter((r) => !picked || r.k === picked).map((r) => [who(r), esc(r.b), `${esc(r.k)}${r.ai ? '<small>Read by the AI</small>' : ''}`, esc(r.at), esc(r.cra)]));
        },
        why: () => {
            const rows = mine(data.why).filter((r) => !picked || r.k === picked);

            return head('Why customers did not reorder or opted out', `From their replies ${month.range}. Customers who ordered after replying are left out.`)
                + `<div class="ai-reasons">${section.querySelector('[data-texting-reasons]').innerHTML}</div>` + craFilter(data.why, `${num(rows.length)} customers`)
                + chips('Reason', [['', 'All reasons'], ...month.reasons.map((r) => [r.label, r.label])])
                + table(['Customer', 'What they said', 'Reason', 'When', 'CRA'], rows.map((r) => [who(r), esc(r.b), `${esc(r.k)}${r.stop && !r.k.startsWith('Opted') ? '<small>Opted out</small>' : ''}`, esc(r.at), esc(r.cra)]))
                + note(`${month.month === 'December' ? 'Replies to December 21 were sorted by reading each one; later ones' : 'Replies are sorted'} by the AI agent’s reading and key words, so a few may be sorted wrong. “No result from the product” includes customers who lost at sabong with the medallion or oil.`);
        },
        orders: () => head('Orders the AI helped bring in', 'Orders within 7 days of our text where the AI read or answered the customer. Open one to read the chat.')
            + facts([[peso(month.ai.sales), 'Sales'], [num(month.ai.orders), 'Orders, none canceled'], [month.ai.orders ? peso(month.ai.sales / month.ai.orders) : '—', 'Average order'], [share(month.ai.sales), `Of ${month.month} sales`]])
            + craFilter(data.orders, `${num(mine(data.orders).length)} orders`) + `<div>${mine(data.orders).map(chat).join('')}</div>`
            + note('Complaints that were read as a yes are not counted as wanting to reorder.'),
        full: () => head('Full orders taken by text', 'The AI offered, took the order and got the customer’s OK. A CRA then called to process it.') + `<div>${data.orders.filter((o) => o.full).map(chat).join('')}</div>`,
        fast: () => head('Replies answered within a minute', 'Replies the AI answered with a text in under a minute.') + answered(data.replies.filter((r) => r.q))
            + note(`The AI read ${num(month.agent.read)} replies. The others needed no text (such as “may stock pa”), waited for the AI’s hours, or went to a CRA.`),
        late: () => head('Answered while the CRA was off', 'The same quick answers, only those outside the CRA’s shift.') + answered(data.replies.filter((r) => r.q && r.late)),
        cost: () => head('AI cost so far', 'What the AI charged to read replies each day. Sending the texts is not included.')
            + facts([['$' + month.agent.cost.toFixed(2), 'Total, in US dollars'], [num(sum(data.cost, (c) => c[1])), 'Times the AI was used'], [month.ai.orders ? '$' + (month.agent.cost / month.ai.orders).toFixed(3) : '—', 'Per order it helped with']])
            + table(['Day', 'Times used', 'Cost'], data.cost.map(([day, times, cost]) => [esc(day), num(times), '$' + cost.toFixed(4)])),
        backlog: () => {
            const rows = mine(data.backlog);
            const most = Math.max(1, ...data.left.map(([, n]) => n));

            return head('Backlog customers reached', `Older customers handed to the CRAs in ${month.month}, then texted, called or updated.`)
                + facts([[num(month.backlog.reached), 'Customers reached'], [pct(month.backlog.texted, month.backlog.reached), 'Of those got our text'], [num(month.backlog.reordered), 'Reordered'], [num(month.backlog.left), 'Customers still not reached']])
                + table(['CRA', 'Customers reached', 'Reordered'], data.reach.map(([name, n, again]) => [`<b>${esc(name)}</b>`, num(n), num(again)]))
                + '<p class="ai-h4">Still not reached, by when their supply ran out</p>' + `<div class="ai-wk">${data.left.map(([label, n]) => `<span>${esc(label)}</span><span class="ai-track"><i style="width:${(n / most) * 100}%"></i></span><b>${num(n)}</b>`).join('')}</div>`
                + '<p class="ai-h4">Backlog customers who reordered</p>' + craFilter(data.backlog, `${num(rows.length)} customers`)
                + table(['Customer', 'Product', 'Ran out', 'Reordered', 'CRA'], rows.map((r) => [who(r), esc(r.prod), esc(r.est), `<b>${esc(r.on)}</b>`, esc(r.cra)]))
                + note('Reached and reordered are counted from the day the customer was handed out. A reorder is not always because of a text or sold by a CRA.');
        },
    };

    const draw = () => {
        body.innerHTML = views[view]();
    };
    const load = async () => {
        const response = await fetch(month.url, { headers: { Accept: 'application/json' } });
        if (!response.ok) {
            throw new Error(String(response.status));
        }
        data = await response.json();
    };

    section.addEventListener('click', async (event) => {
        const card = event.target.closest('[data-texting-open]');
        const chip = event.target.closest('[data-texting-pick]');

        if (card) {
            [view, cra, picked] = [card.dataset.textingOpen, '', ''];
            const opened = view;
            if (!data) {
                body.innerHTML = head('One moment', 'Getting the customers…');
            }
            dialog.showModal();
            try {
                if (!data) {
                    await load();
                }
                // Another card may have been opened while this one loaded.
                if (opened === view) {
                    draw();
                    dialog.scrollTop = 0;
                }
            } catch {
                body.innerHTML = head('Could not load the customers', 'Check your connection, then close this and click the card again.');
            }
        } else if (chip) {
            picked = chip.dataset.textingPick;
            draw();
            [...body.querySelectorAll('[data-texting-pick]')].find((button) => button.dataset.textingPick === picked)?.focus();
        } else if (event.target.closest('[data-texting-close]') || event.target === dialog) {
            dialog.close();
        }
    });
    dialog.addEventListener('change', (event) => {
        if (event.target.matches('[data-texting-cra]')) {
            cra = event.target.value;
            picked = '';
            draw();
            body.querySelector('[data-texting-cra]').focus();
        }
    });
}
