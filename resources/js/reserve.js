/**
 * Reserve (sms-reminders._reserve and the tracker's customer panel): opens the Reserve dialog, fills the day from a quick
 * pick and shows it above the reserve text. The panel's button gets its label (Reserve, or the reserved day) and the form
 * from SmsReservationController::form when a texted customer's panel opens.
 */
const paint = (form) => {
    const day = form.querySelector('[data-reserve-day-input]');
    form.querySelectorAll('[data-reserve-pick]').forEach((pick) => pick.setAttribute('aria-pressed', String(pick.dataset.reservePick === day.value)));
    const label = form.querySelector('[data-reserve-day]');
    const [y, m, d] = day.value.split('-').map(Number);
    label.textContent = day.value ? new Date(y, m - 1, d).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) : 'the day you pick';
};

const initPanel = () => {
    const panel = document.querySelector('[data-spiels-panel]');
    const button = panel?.querySelector('[data-panel-reserve]');
    const dialog = document.getElementById('panel-reserve-dialog');
    if (!button || !dialog) return;

    let loaded = null;
    panel.addEventListener('customer-panel:open', async () => {
        const url = panel.dataset.reserveUrl;
        button.hidden = true;
        loaded = url;
        if (!url) return;
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            if (!response.ok || loaded !== url) return;
            const body = await response.json();
            button.querySelector('[data-panel-reserve-label]').textContent = body.label;
            button.classList.toggle('bg-ink', body.reserved);
            button.classList.toggle('text-white', body.reserved);
            button.classList.toggle('bg-white/45', !body.reserved);
            button.title = body.reserved ? 'Reserved · change the day' : 'They\'ll order on a later day: pick the day, and they wait in Ready to order';
            dialog.innerHTML = body.html;
            button.hidden = false;
        } catch (e) {}
    });
    button.addEventListener('click', () => dialog.showModal());
};

export function initReserve() {
    document.addEventListener('click', (event) => {
        const open = event.target.closest('[data-open-reserve]');
        if (open) {
            event.preventDefault();
            document.getElementById(open.dataset.openReserve)?.showModal();
            return;
        }
        const pick = event.target.closest('[data-reserve-pick]');
        if (pick) {
            const form = pick.closest('form');
            form.querySelector('[data-reserve-day-input]').value = pick.dataset.reservePick;
            paint(form);
            return;
        }
        const close = event.target.closest('[data-reserve-dialog] [data-close-dialog]');
        if (close) close.closest('dialog').close();
    });
    document.addEventListener('change', (event) => {
        if (event.target.matches('[data-reserve-day-input]')) paint(event.target.closest('form'));
    });
    document.querySelectorAll('[data-reserve-dialog][data-open-now]').forEach((dialog) => dialog.showModal());
    initPanel();
}
