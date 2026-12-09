// Report Summary Quick view (resources/views/report-summary/_quick-view.blade.php): Gross, AOV, # of orders, NET and
// Conversion for two days or two weeks, with a chart. Figures load from report-summary.quick-view while it is open;
// a closed one loads only what its one-line summary needs. Open / closed is remembered per section in this browser.

const METRICS = [
    { key: 'gross', label: 'Gross', fmt: 'peso', kind: 'bar', change: 'pct', color: ['#ffc21a', '#ffc21a'] },
    { key: 'aov', label: 'AOV', fmt: 'peso2', kind: 'line', change: 'pct', color: ['#14b8a6', '#2dd4bf'] },
    { key: 'orders', label: '# of orders', fmt: 'int', kind: 'bar', change: 'count', color: ['#f97316', '#fb923c'] },
    { key: 'net', label: 'NET', fmt: 'peso', kind: 'bar', change: 'peso', color: ['#8b5cf6', '#a78bfa'] },
    { key: 'conv', label: 'Conversion', fmt: 'pct', kind: 'line', change: 'pts', color: ['#0f766e', '#5eead4'] },
];

const root = document.documentElement;
const isDark = () => root.dataset.theme === 'dark';
const colorOf = (metric) => metric.color[isDark() ? 1 : 0];
const cssVar = (name) => getComputedStyle(root).getPropertyValue(name).trim();
const has = (value) => value !== null && value !== undefined;
const escape = (text) => String(text).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);

function peso(value, decimals = 0) {
    return (value < 0 ? '−' : '') + '₱' + Math.abs(value).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

function format(metric, value) {
    if (!has(value)) {
        return '—';
    }
    switch (metric.fmt) {
        case 'peso':
            return peso(value);
        case 'peso2':
            return peso(value, 2);
        case 'pct':
            return (value * 100).toFixed(2) + '%';
        default:
            return Math.round(value).toLocaleString('en-US');
    }
}

function axis(metric, value) {
    if (metric.fmt === 'peso' || metric.fmt === 'peso2') {
        const size = Math.abs(value);
        return (value < 0 ? '−' : '') + '₱' + (size >= 1000 ? Math.round(size / 100) / 10 + 'k' : Math.round(size));
    }
    if (metric.fmt === 'pct') {
        return Math.round(value * 10000) / 100 + '%';
    }
    return String(Math.round(value));
}

/** The change from `before` to `now`: % for Gross and AOV, a count for orders, pesos for NET, points for Conversion. */
function change(metric, now, before) {
    if (!has(now) || !has(before)) {
        return { dir: 'flat', arrow: '–', text: 'no figure' };
    }
    const diff = now - before;
    const dir = Math.abs(diff) < 1e-9 ? 'flat' : diff > 0 ? 'up' : 'down';
    const sign = diff > 0 ? '+' : diff < 0 ? '−' : '';
    const pct = before !== 0 ? Math.abs((diff / Math.abs(before)) * 100).toFixed(1) + '%' : null;
    const text = {
        pct: pct ? sign + pct : sign + format(metric, Math.abs(diff)),
        count: sign + Math.abs(diff).toLocaleString('en-US') + (pct ? ' (' + pct + ')' : ''),
        peso: sign + peso(Math.abs(diff)),
        pts: sign + Math.abs(diff * 100).toFixed(2) + ' pts',
    }[metric.change];

    return { dir, text, arrow: dir === 'up' ? '▲' : dir === 'down' ? '▼' : '–' };
}

function niceStep(x) {
    const power = Math.pow(10, Math.floor(Math.log10(x)));
    const f = x / power;
    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * power;
}

/** The y scale and gridlines for some values: bars start at zero, lines fit their values. */
function scale(values, isBar, top, height) {
    const min = Math.min(...values);
    const max = Math.max(...values);
    const low = isBar ? Math.min(0, min) : min - (max - min || Math.abs(max) || 1) * 0.25;
    const high = isBar ? Math.max(0, max) : max + (max - min || Math.abs(max) || 1) * 0.15;
    const step = niceStep((high - low) / 4 || 1);
    const from = Math.floor(low / step) * step;
    const to = Math.ceil(high / step) * step || step;
    const y = (value) => top + (1 - (value - from) / (to - from)) * height;
    const ticks = [];
    for (let tick = from, count = 0; tick <= to + step / 2 && count < 9; tick += step, count++) {
        ticks.push(Math.round(tick / step) * step);
    }
    return { y, ticks };
}

function sparkPath(values) {
    const points = values.filter(has);
    if (points.length < 2) {
        return { line: '', area: '' };
    }
    const min = Math.min(...points);
    const max = Math.max(...points);
    const line = points
        .map((value, i) => (i ? 'L' : 'M') + ((i / (points.length - 1)) * 120).toFixed(1) + ',' + (3 + (1 - (value - min) / (max - min || 1)) * 24).toFixed(1))
        .join(' ');
    return { line, area: line + ' L120,30 L0,30 Z' };
}

function barPath(x, width, y0, y1) {
    const height = Math.max(Math.abs(y1 - y0), 1);
    const r = Math.min(4, width / 2, height);
    const top = Math.min(y0, y1);
    return y1 <= y0
        ? `M${x},${top + height}V${top + r}Q${x},${top} ${x + r},${top}H${x + width - r}Q${x + width},${top} ${x + width},${top + r}V${top + height}Z`
        : `M${x},${top}V${top + height - r}Q${x},${top + height} ${x + r},${top + height}H${x + width - r}Q${x + width},${top + height} ${x + width},${top + height - r}V${top}Z`;
}

function mount(el) {
    const daily = el.dataset.quickView === 'daily';
    const q = (selector) => el.querySelector(selector);
    const fields = { a: q('[data-qv-field="a"]'), b: q('[data-qv-field="b"]') };
    const storeKey = 'report-summary.quick-view.' + el.dataset.quickView + '.closed';
    const state = { metric: 'gross', hover: null, data: null, collapsed: false, request: 0 };
    try {
        state.collapsed = localStorage.getItem(storeKey) === '1';
    } catch {
        // No storage: it opens.
    }

    const status = (text) => {
        q('[data-qv-status]').textContent = text ?? '';
        q('[data-qv-status]').hidden = !text;
    };

    async function load() {
        const request = ++state.request;
        const params = new URLSearchParams({ mode: el.dataset.quickView, a: fields.a.value, b: fields.b.value });
        if (daily && state.collapsed) {
            params.set('series', '0');
        }
        el.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(el.dataset.url + '?' + params, { headers: { Accept: 'application/json' } });
            if (!response.ok) {
                throw new Error(response.status === 422 ? 'Pick days up to today.' : 'Could not load the figures.');
            }
            const data = await response.json();
            if (request !== state.request) {
                return;
            }
            state.data = data;
            state.hover = null;
            status(null);
            render();
        } catch (error) {
            if (request === state.request) {
                status(error.message + ' Change a date to try again.');
            }
        } finally {
            if (request === state.request) {
                el.removeAttribute('aria-busy');
            }
        }
    }

    function renderTiles(data) {
        let tiles = '';
        let summary = '';
        METRICS.forEach((metric) => {
            const now = data.a.figures[metric.key];
            const before = data.b.figures[metric.key];
            const diff = change(metric, now, before);
            const trend = daily ? data.series.map((day) => day.figures[metric.key]) : data.a.days.map((day) => day.figures[metric.key]);
            const spark = sparkPath(trend);
            const color = colorOf(metric);
            const on = metric.key === state.metric;
            tiles +=
                `<button type="button" class="qv-tile" data-metric="${metric.key}" aria-pressed="${on}">` +
                `<span class="qv-label"><i class="qv-dot" style="background:${color}"></i>${metric.label}</span>` +
                `<span class="qv-value">${format(metric, now)}</span>` +
                `<span class="qv-row"><span class="qv-pill ${diff.dir}">${diff.arrow} ${diff.text}</span><span class="qv-vs">vs ${format(metric, before)} · ${escape(data.b.short)}</span></span>` +
                `<svg class="qv-spark" viewBox="0 0 120 30" preserveAspectRatio="none" aria-hidden="true"><path d="${spark.area}" fill="${color}" fill-opacity=".14"></path><path d="${spark.line}" fill="none" stroke="${color}" stroke-width="2" stroke-linejoin="round" vector-effect="non-scaling-stroke"></path></svg>` +
                '</button>';
            summary += `<span class="qv-mini"><i class="qv-dot" style="background:${color}"></i><span class="k">${metric.label}</span><b>${format(metric, now)}</b><em class="qv-txt ${diff.dir}">${diff.arrow} ${diff.text}</em></span>`;
        });
        q('[data-qv-tiles]').innerHTML = tiles;
        q('[data-qv-summary]').innerHTML = summary;
        el.querySelectorAll('.qv-tile').forEach((tile) =>
            tile.addEventListener('click', () => {
                state.metric = tile.dataset.metric;
                state.hover = null;
                render();
            }),
        );
    }

    function chartFrame() {
        const box = q('[data-qv-chart]');
        const width = Math.max(box.clientWidth, 280);
        const height = box.clientHeight || 230;
        return { box, tip: q('[data-qv-tip]'), width, height, left: 60, right: 8, top: 14, bottom: 36 };
    }

    function gridlines(frame, metric, s) {
        const ink = cssVar('--qv-ink');
        const line = cssVar('--qv-line');
        return s.ticks
            .map((tick) => {
                const y = s.y(tick).toFixed(1);
                const zero = Math.abs(tick) < 1e-9;
                return (
                    `<line x1="${frame.left}" x2="${frame.width - frame.right}" y1="${y}" y2="${y}" stroke="${zero ? ink : line}" stroke-opacity="${zero ? '.35' : '1'}"${zero ? '' : ' stroke-dasharray="3 4"'}></line>` +
                    `<text x="${frame.left - 8}" y="${y}" text-anchor="end" dominant-baseline="middle">${axis(metric, tick)}</text>`
                );
            })
            .join('');
    }

    function finishChart(frame, svg, count, tipFor) {
        frame.box.innerHTML = svg;
        frame.box.appendChild(frame.tip);
        frame.box.querySelectorAll('rect[data-i]').forEach((hit) =>
            hit.addEventListener('mouseenter', () => {
                state.hover = Number(hit.dataset.i);
                draw();
            }),
        );
        frame.box.onmouseleave = () => {
            state.hover = null;
            draw();
        };
        if (state.hover === null) {
            frame.tip.hidden = true;
            return;
        }
        const band = (frame.width - frame.left - frame.right) / count;
        frame.tip.innerHTML = tipFor(state.hover);
        frame.tip.style.left = Math.min(Math.max(frame.left + band * (state.hover + 0.5), 90), frame.width - 90) + 'px';
        frame.tip.hidden = false;
    }

    /** Daily: the 14 days up to the later day picked, the two days picked stand out. */
    function drawDaily(data) {
        const metric = METRICS.find((m) => m.key === state.metric);
        const color = colorOf(metric);
        const ink = cssVar('--qv-ink');
        const card = cssVar('--qv-card');
        const frame = chartFrame();
        const rows = data.series;
        const n = rows.length;
        const plotHeight = frame.height - frame.top - frame.bottom;
        const band = (frame.width - frame.left - frame.right) / n;
        const values = rows.map((row) => row.figures[metric.key]);
        const known = values.filter(has);
        const isBar = metric.kind === 'bar';
        const s = scale(known.length ? known : [0], isBar, frame.top, plotHeight);
        const x = (i) => frame.left + band * (i + 0.5);
        const sel = rows.findIndex((row) => row.date === data.a.date);
        const cmp = rows.findIndex((row) => row.date === data.b.date);

        let svg = `<svg viewBox="0 0 ${frame.width} ${frame.height}" role="img" aria-label="${metric.label}, ${escape(rows[0].short)} to ${escape(rows[n - 1].short)}">`;
        svg += gridlines(frame, metric, s);
        if (state.hover !== null) {
            svg += `<rect x="${frame.left + band * state.hover + 2}" y="${frame.top - 6}" width="${band - 4}" height="${plotHeight + 6}" rx="6" fill="${ink}" fill-opacity=".05"></rect>`;
        }
        if (isBar) {
            const width = Math.min(34, band * 0.56);
            values.forEach((value, i) => {
                if (!has(value)) {
                    return;
                }
                const opacity = i === sel ? 1 : i === cmp ? 0.6 : 0.3;
                svg += `<path d="${barPath(x(i) - width / 2, width, s.y(0), s.y(value))}" fill="${color}" fill-opacity="${opacity}"${i === cmp ? ` stroke="${ink}" stroke-width="2"` : ''}></path>`;
            });
        } else {
            const points = values.map((value, i) => (has(value) ? [x(i), s.y(value), i] : null)).filter(Boolean);
            const path = points.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ',' + p[1].toFixed(1)).join(' ');
            if (points.length) {
                svg += `<path d="${path} L${points.at(-1)[0]},${frame.top + plotHeight} L${points[0][0]},${frame.top + plotHeight} Z" fill="${color}" fill-opacity=".12"></path>`;
                svg += `<path d="${path}" fill="none" stroke="${color}" stroke-width="2" stroke-linejoin="round"></path>`;
            }
            points.forEach(([px, py, i]) => {
                svg +=
                    i === sel
                        ? `<circle cx="${px}" cy="${py}" r="6.5" fill="${color}" stroke="${card}" stroke-width="2.5"></circle>`
                        : i === cmp
                          ? `<circle cx="${px}" cy="${py}" r="5.5" fill="${card}" stroke="${ink}" stroke-width="2"></circle>`
                          : `<circle cx="${px}" cy="${py}" r="3.5" fill="${card}" stroke="${color}" stroke-width="2"></circle>`;
            });
        }
        rows.forEach((row, i) => {
            const mark = i === sel || i === cmp ? ' class="sel"' : '';
            svg += `<text x="${x(i)}" y="${frame.top + plotHeight + 15}" text-anchor="middle"${mark}>${row.top}</text>`;
            svg += `<text x="${x(i)}" y="${frame.top + plotHeight + 29}" text-anchor="middle"${mark}>${row.bottom}</text>`;
            svg += `<rect data-i="${i}" x="${frame.left + band * i}" y="${frame.top}" width="${band}" height="${plotHeight + frame.bottom}" fill="transparent"></rect>`;
        });
        svg += '</svg>';
        finishChart(frame, svg, n, (i) => {
            const before = i > 0 ? change(metric, values[i], values[i - 1]) : null;
            return `<small>${escape(rows[i].top)}, ${escape(rows[i].short)}</small><b>${format(metric, values[i])}</b><small>${before ? before.arrow + ' ' + before.text + ' vs day before' : 'First in view'}</small>`;
        });

        q('[data-qv-chart-window]').textContent = '· ' + rows[0].short + ' – ' + rows[n - 1].short;
        q('[data-qv-legend]').innerHTML =
            `<span><i style="background:${color}"></i>${escape(data.a.short)}</span>` +
            (cmp >= 0 ? `<span><i style="background:${color};opacity:.6;box-shadow:inset 0 0 0 2px ${ink}"></i>${escape(data.b.short)}</span>` : '') +
            `<span><i style="background:${color};opacity:.3"></i>Other days</span>`;

        const average = known.length ? known.reduce((sum, v) => sum + v, 0) / known.length : null;
        const high = known.length ? rows[values.indexOf(Math.max(...known))] : null;
        const low = known.length ? rows[values.indexOf(Math.min(...known))] : null;
        const span = Math.min(7, n - 1);
        let up = 0;
        for (let i = n - span; i < n; i++) {
            if (has(values[i]) && has(values[i - 1]) && values[i] > values[i - 1]) {
                up++;
            }
        }
        const direction = up * 2 > span ? 'up' : up * 2 < span ? 'down' : 'flat';
        const vsAverage = change(metric, data.a.figures[metric.key], average);
        q('[data-qv-chips]').innerHTML =
            `<span class="qv-chip"><span>Average</span> <b>${format(metric, average)}</b></span>` +
            (high ? `<span class="qv-chip"><span>High</span> <b>${format(metric, high.figures[metric.key])}</b> <span>· ${escape(high.short)}</span></span>` : '') +
            (low ? `<span class="qv-chip"><span>Low</span> <b>${format(metric, low.figures[metric.key])}</b> <span>· ${escape(low.short)}</span></span>` : '') +
            `<span class="qv-chip"><span>${escape(data.a.short)} vs average</span> <b class="qv-txt ${vsAverage.dir}">${vsAverage.arrow} ${vsAverage.text}</b></span>` +
            `<span class="qv-chip"><span>Direction</span> <b class="qv-txt ${direction}">${direction === 'up' ? '▲' : direction === 'down' ? '▼' : '–'} Up ${up} of the last ${span} days</b></span>`;
    }

    /** Weekly: only the two weeks picked, day 1 to 7 side by side. */
    function drawWeekly(data) {
        const metric = METRICS.find((m) => m.key === state.metric);
        const color = colorOf(metric);
        const ink = cssVar('--qv-ink');
        const card = cssVar('--qv-card');
        const muted = cssVar('--qv-muted');
        const frame = chartFrame();
        const [weekA, weekB] = [data.a, data.b];
        const n = Math.max(7, weekA.days.length, weekB.days.length);
        const plotHeight = frame.height - frame.top - frame.bottom;
        const band = (frame.width - frame.left - frame.right) / n;
        const get = (week, i) => (week.days[i] ? week.days[i].figures[metric.key] : null);
        const known = [];
        for (let i = 0; i < n; i++) {
            [get(weekA, i), get(weekB, i)].filter(has).forEach((v) => known.push(v));
        }
        const isBar = metric.kind === 'bar';
        const s = scale(known.length ? known : [0], isBar, frame.top, plotHeight);
        const x = (i) => frame.left + band * (i + 0.5);

        let svg = `<svg viewBox="0 0 ${frame.width} ${frame.height}" role="img" aria-label="${metric.label} by day, ${escape(weekA.range)} and ${escape(weekB.range)}">`;
        svg += gridlines(frame, metric, s);
        if (state.hover !== null) {
            svg += `<rect x="${frame.left + band * state.hover + 2}" y="${frame.top - 6}" width="${band - 4}" height="${plotHeight + 6}" rx="6" fill="${ink}" fill-opacity=".05"></rect>`;
        }
        if (isBar) {
            const width = Math.min(26, band * 0.34);
            for (let i = 0; i < n; i++) {
                const before = get(weekB, i);
                const now = get(weekA, i);
                if (has(before)) {
                    svg += `<path d="${barPath(x(i) - width - 2, width, s.y(0), s.y(before))}" fill="${color}" fill-opacity=".35"></path>`;
                }
                if (has(now)) {
                    svg += `<path d="${barPath(x(i) + 2, width, s.y(0), s.y(now))}" fill="${color}"></path>`;
                }
            }
        } else {
            [
                [weekB, true],
                [weekA, false],
            ].forEach(([week, faint]) => {
                const points = [];
                for (let i = 0; i < n; i++) {
                    const value = get(week, i);
                    if (has(value)) {
                        points.push([x(i), s.y(value)]);
                    }
                }
                const path = points.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ',' + p[1].toFixed(1)).join(' ');
                svg += `<path d="${path}" fill="none" stroke="${faint ? muted : color}" stroke-width="2" stroke-linejoin="round"${faint ? ' stroke-dasharray="5 4"' : ''}></path>`;
                points.forEach(([px, py]) => {
                    svg += `<circle cx="${px}" cy="${py}" r="${faint ? 3.5 : 5}" fill="${faint ? card : color}" stroke="${faint ? muted : card}" stroke-width="2"></circle>`;
                });
            });
        }
        for (let i = 0; i < n; i++) {
            svg += `<text x="${x(i)}" y="${frame.top + plotHeight + 15}" text-anchor="middle" class="sel">${weekA.days[i] ? escape(weekA.days[i].short) : '—'}</text>`;
            svg += `<text x="${x(i)}" y="${frame.top + plotHeight + 29}" text-anchor="middle">${weekB.days[i] ? escape(weekB.days[i].short) : '—'}</text>`;
            svg += `<rect data-i="${i}" x="${frame.left + band * i}" y="${frame.top}" width="${band}" height="${plotHeight + frame.bottom}" fill="transparent"></rect>`;
        }
        svg += '</svg>';
        finishChart(frame, svg, n, (i) => {
            const now = get(weekA, i);
            const before = get(weekB, i);
            const diff = has(now) && has(before) ? change(metric, now, before) : null;
            return (
                `<small>Day ${i + 1}</small>` +
                `<b>${weekA.days[i] ? escape(weekA.days[i].short) + ': ' + format(metric, now) : 'No day yet'}</b>` +
                `<small>${weekB.days[i] ? escape(weekB.days[i].short) + ': ' + format(metric, before) : ''}${diff ? ' · ' + diff.arrow + ' ' + diff.text : ''}</small>`
            );
        });

        const legend = (week) => escape(week.range) + (week.cut ? ` (first ${data.count} days compared)` : week.partial ? ' (so far)' : '');
        q('[data-qv-chart-window]').textContent = '· day by day, the two weeks picked';
        q('[data-qv-legend]').innerHTML = isBar
            ? `<span><i style="background:${color}"></i>${legend(weekA)}</span><span><i style="background:${color};opacity:.35"></i>${legend(weekB)}</span>`
            : `<span><i style="background:${color}"></i>${legend(weekA)}</span><span><i style="background:transparent;border:2px dashed ${muted}"></i>${legend(weekB)}</span>`;

        const days = weekA.days.filter((day) => has(day.figures[metric.key]));
        const best = days.reduce((top, day) => (!top || day.figures[metric.key] > top.figures[metric.key] ? day : top), null);
        const worst = days.reduce((bottom, day) => (!bottom || day.figures[metric.key] < bottom.figures[metric.key] ? day : bottom), null);
        let ahead = 0;
        let both = 0;
        weekA.days.forEach((day, i) => {
            const before = get(weekB, i);
            if (has(day.figures[metric.key]) && has(before)) {
                both++;
                ahead += day.figures[metric.key] > before ? 1 : 0;
            }
        });
        const direction = ahead * 2 > both ? 'up' : ahead * 2 < both ? 'down' : 'flat';
        q('[data-qv-chips]').innerHTML =
            (best ? `<span class="qv-chip"><span>Best day</span> <b>${format(metric, best.figures[metric.key])}</b> <span>· ${escape(best.short)}</span></span>` : '') +
            (worst ? `<span class="qv-chip"><span>Lowest day</span> <b>${format(metric, worst.figures[metric.key])}</b> <span>· ${escape(worst.short)}</span></span>` : '') +
            `<span class="qv-chip"><span>${escape(weekA.range)} ahead of ${escape(weekB.range)}</span> <b class="qv-txt ${direction}">${direction === 'up' ? '▲' : direction === 'down' ? '▼' : '–'} on ${ahead} of ${both} days</b></span>`;
    }

    function draw() {
        if (!state.data || state.collapsed) {
            return;
        }
        q('[data-qv-chart-title]').textContent = METRICS.find((m) => m.key === state.metric).label;
        if (daily) {
            if (state.data.series.length) {
                drawDaily(state.data);
            }
        } else {
            drawWeekly(state.data);
        }
    }

    function render() {
        el.toggleAttribute('data-collapsed', state.collapsed);
        q('[data-qv-body]').hidden = state.collapsed;
        q('[data-qv-summary]').hidden = !state.collapsed || !state.data;
        el.querySelectorAll('[aria-controls]').forEach((button) => button.setAttribute('aria-expanded', String(!state.collapsed)));
        q('[data-qv-hide-label]').textContent = state.collapsed ? 'Show' : 'Hide';
        if (!state.data) {
            return;
        }
        q('[data-qv-headline]').textContent = state.data.a.label + ' vs ' + state.data.b.label;
        renderTiles(state.data);
        draw();
    }

    function toggle() {
        state.collapsed = !state.collapsed;
        try {
            localStorage.setItem(storeKey, state.collapsed ? '1' : '0');
        } catch {
            // Not remembered.
        }
        render();
        // A daily view closed earlier loaded no chart days.
        if (!state.collapsed && daily && state.data && !state.data.series.length) {
            load();
        }
    }

    q('.qv-toggle').addEventListener('click', toggle);
    q('.qv-hide').addEventListener('click', toggle);
    Object.values(fields).forEach((field) => field.addEventListener('change', load));
    if (window.ResizeObserver) {
        new ResizeObserver(() => draw()).observe(q('[data-qv-chart]'));
    }
    new MutationObserver(() => render()).observe(root, { attributes: true, attributeFilter: ['data-theme'] });

    render();
    load();
}

export function initReportSummaryQuickView() {
    document.querySelectorAll('[data-quick-view]').forEach(mount);
}
