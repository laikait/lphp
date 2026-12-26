// Use UTC only for calendar arithmetic. Submitted values are local wall times.
const two = n => String(n).padStart(2, '0');
function calendarDay(year, month, day) {
    const date = new Date(0);
    date.setUTCFullYear(year, month, day);
    return date;
}
function dateValue(date) {
    return [String(date.getUTCFullYear()).padStart(4, '0'), two(date.getUTCMonth() + 1), two(date.getUTCDate())].join('-');
}
function currentDay(now) {
    return calendarDay(now.getFullYear(), now.getMonth(), now.getDate());
}

const icons = {
    calendar: '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18M8 15h2m4 0h2"/>',
    clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    arrow: '<path d="m6 9 6 6 6-6"/>'
};
function icon(name) {
    return '<svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round">' + icons[name] + '</svg>';
}
function button(text, title = text) {
    const el = document.createElement('button');
    el.type = 'button';
    el.textContent = text;
    el.setAttribute('aria-label', title);
    return el;
}

let active;
let nextId = 0;

export function initTemporal(input) {
    if (input.closest('.laika-temporal')) return;
    const type = input.type;
    if (!['date', 'time', 'datetime-local'].includes(type)) return;
    input.dataset.temporal = '';
    const hasDate = type !== 'time';
    const hasTime = type !== 'date';
    const title = type === 'date' ? 'Choose date' : type === 'time' ? 'Choose time' : 'Choose date and time';
    const root = document.createElement('span');
    root.className = 'laika-temporal';
    const label = input.closest('label');
    if (label && !label.htmlFor) {
        input.id ||= 'laika-temporal-' + ++nextId;
        label.htmlFor = input.id;
        if (label.closest('[data-laika-search]')) {
            const field = document.createElement('span');
            field.className = 'lt-field';
            label.before(field);
            field.append(label, input);
        } else {
            label.after(input);
        }
    }
    input.before(root);
    const row = document.createElement('span');
    row.className = 'lt-row';
    row.innerHTML = icon(hasDate ? 'calendar' : 'clock');
    row.append(input);
    root.append(row);
    if (input.disabled || input.readOnly) return;

    const toggle = button('', title);
    toggle.innerHTML = icon('arrow');
    toggle.setAttribute('aria-haspopup', 'dialog');
    toggle.setAttribute('aria-expanded', 'false');
    const panel = document.createElement('span');
    panel.className = 'lt-panel';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', title);
    panel.hidden = true;
    panel.id = 'laika-temporal-panel-' + ++nextId;
    toggle.setAttribute('aria-controls', panel.id);
    row.append(toggle);
    root.append(panel);

    function close(restore = false) {
        if (active !== close) return;
        document.removeEventListener('pointerdown', outside);
        document.removeEventListener('focusin', outside);
        active = null;
        panel.hidden = true;
        panel.replaceChildren();
        toggle.setAttribute('aria-expanded', 'false');
        if (restore) input.focus({ preventScroll: true });
    }
    function outside(event) {
        if (!root.contains(event.target)) close();
    }
    function publish(value) {
        close(true);
        if (input.value === value) return;
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }
    // A hit test also catches what a clipping ancestor or a sticky header hides.
    function visible() {
        const box = panel.getBoundingClientRect();
        const scope = panel.getRootNode();
        for (let row = 0; row <= 8; row++) {
            // Stay inside the rounded corners and just inside the top and bottom edges.
            const y = box.top + 1 + (box.height - 2) * row / 8;
            for (let column = 1; column <= 9; column += 2) {
                if (!panel.contains(scope.elementFromPoint(box.left + box.width * column / 10, y))) return false;
            }
        }
        return true;
    }
    // Open upward only when the panel is cut off below the input and whole above it.
    function placeAbove() {
        panel.classList.remove('lt-above');
        if (getComputedStyle(panel).position !== 'absolute' || visible()) return false;
        panel.classList.add('lt-above');
        if (visible()) return true;
        panel.classList.remove('lt-above');
        return false;
    }
    function open(keyboard = false) {
        if (input.disabled || input.readOnly) return;
        active?.();
        active = close;
        const now = new Date();
        const today = currentDay(now);
        const value = input.value;
        let date = hasDate && value ? new Date(value.slice(0, 10) + 'T00:00:00Z') : today;
        const time = hasTime && value ? value.slice(-5) : '';
        let hour = time ? Number(time.slice(0, 2)) : now.getHours();
        let minute = time ? Number(time.slice(-2)) : now.getMinutes();

        function apply() {
            const parts = [];
            if (hasDate) parts.push(dateValue(date));
            if (hasTime) parts.push(two(hour) + ':' + two(minute));
            publish(parts.join('T'));
        }
        if (hasDate) {
            calendar(panel, value ? date : null, today, input.dataset, selected => {
                date = selected;
                if (!hasTime) apply();
            });
        }
        if (hasTime) {
            clock(panel, hour, minute, (h, m) => { hour = h; minute = m; });
        }
        const footer = document.createElement('span');
        footer.className = 'lt-footer';
        const clear = button('Clear');
        clear.onclick = () => publish('');
        const shortcut = button(hasTime ? 'Now' : 'Today');
        shortcut.onclick = () => {
            const local = new Date();
            date = currentDay(local);
            hour = local.getHours();
            minute = local.getMinutes();
            apply();
        };
        footer.append(clear, shortcut);
        if (hasTime) {
            const done = button('Done');
            done.className = 'lt-done';
            done.onclick = apply;
            footer.append(done);
        }
        panel.append(footer);
        toggle.setAttribute('aria-expanded', 'true');
        panel.hidden = false;
        document.addEventListener('pointerdown', outside);
        document.addEventListener('focusin', outside);
        if (keyboard) panel.querySelector('[tabindex="0"]')?.focus({ preventScroll: true });
        if (panel.closest('.laika-datatable')) {
            panel.style.insetInlineStart = panel.style.insetInlineEnd = '';
            const bounds = panel.getBoundingClientRect();
            if (bounds.right > innerWidth - 12) {
                panel.style.insetInlineStart = 'auto';
                panel.style.insetInlineEnd = '0';
            }
        }
        if (!placeAbove()) panel.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }

    toggle.onclick = event => panel.hidden ? open(event.detail === 0) : close(true);
    row.addEventListener('click', event => {
        if (event.target === row || event.target.closest('svg') === row.firstElementChild) toggle.click();
    });
    input.addEventListener('click', event => {
        event.preventDefault();
        if (panel.hidden) open();
    });
    input.addEventListener('input', () => close());
    input.form?.addEventListener('reset', () => close());
    root.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !panel.hidden) {
            event.preventDefault();
            close(true);
        } else if (event.target === input && event.altKey && event.key === 'ArrowDown') {
            event.preventDefault();
            open(true);
        }
    });
}

function calendar(panel, selected, today, settings, choose) {
    const backward = Number(settings.yearsBackward ?? 100);
    const forward = Number(settings.yearsForward ?? 100);
    const intl = options => new Intl.DateTimeFormat(undefined, { calendar: 'gregory', timeZone: 'UTC', ...options });
    const monthName = intl({ month: 'long' });
    const fullDate = intl({ dateStyle: 'full' });
    const weekday = intl({ weekday: 'short' });
    const header = document.createElement('span');
    header.className = 'lt-head';
    const prev = button('', 'Previous month');
    const next = button('', 'Next month');
    prev.innerHTML = next.innerHTML = icon('arrow');
    const month = document.createElement('select');
    month.setAttribute('aria-label', 'Month');
    for (let m = 0; m < 12; m++) month.add(new Option(monthName.format(calendarDay(2000, m, 1)), String(m)));
    const year = document.createElement('select');
    let centerYear;
    year.setAttribute('aria-label', 'Year');
    header.append(prev, month, year, next);
    const grid = document.createElement('span');
    grid.className = 'lt-grid';
    panel.append(header, grid);
    let cursor = selected ?? today;

    function render(focus = false) {
        const y = cursor.getUTCFullYear();
        const m = cursor.getUTCMonth();
        // Keep the menu short while allowing navigation across the full date range.
        if (centerYear !== y) {
            centerYear = y;
            const options = [];
            for (let n = Math.max(1, y - backward); n <= Math.min(9999, y + forward); n++) {
                options.push(new Option(String(n).padStart(4, '0'), String(n)));
            }
            year.replaceChildren(...options);
            year.value = y;
        }
        month.value = m;
        prev.disabled = y === 1 && m === 0;
        next.disabled = y === 9999 && m === 11;
        grid.replaceChildren();
        for (let d = 0; d < 7; d++) {
            const heading = document.createElement('span');
            heading.textContent = weekday.format(calendarDay(2024, 0, 1 + d));
            grid.append(heading);
        }
        const offset = (calendarDay(y, m, 1).getUTCDay() + 6) % 7;
        for (let i = 0; i < 42; i++) {
            const date = calendarDay(y, m, i - offset + 1);
            const day = button(String(date.getUTCDate()), fullDate.format(date));
            day.dataset.day = dateValue(date);
            day.tabIndex = +date === +cursor ? 0 : -1;
            day.disabled = date.getUTCFullYear() < 1 || date.getUTCFullYear() > 9999;
            if (date.getUTCMonth() !== m) day.className = 'lt-adjacent';
            if (+date === +today) day.setAttribute('aria-current', 'date');
            day.setAttribute('aria-pressed', String(+date === +selected));
            day.onclick = () => {
                cursor = selected = date;
                choose(date);
                if (!panel.hidden) render(true);
            };
            grid.append(day);
        }
        if (focus) grid.querySelector('[tabindex="0"]').focus({ preventScroll: true });
    }
    function move(y, m, focus = false) {
        const end = calendarDay(y, m + 1, 0);
        if (end.getUTCFullYear() < 1 || end.getUTCFullYear() > 9999) return;
        cursor = calendarDay(y, m, Math.min(cursor.getUTCDate(), end.getUTCDate()));
        render(focus);
    }
    prev.onclick = () => move(cursor.getUTCFullYear(), cursor.getUTCMonth() - 1);
    next.onclick = () => move(cursor.getUTCFullYear(), cursor.getUTCMonth() + 1);
    month.onchange = () => move(cursor.getUTCFullYear(), +month.value);
    year.onchange = () => move(+year.value, cursor.getUTCMonth());
    grid.onkeydown = event => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            event.target.click();
            return;
        }
        const delta = { ArrowUp: -7, ArrowDown: 7, ArrowLeft: -1, ArrowRight: 1 }[event.key];
        if (delta) {
            event.preventDefault();
            const date = calendarDay(cursor.getUTCFullYear(), cursor.getUTCMonth(), cursor.getUTCDate() + delta);
            if (date.getUTCFullYear() < 1 || date.getUTCFullYear() > 9999) return;
            cursor = date;
            render(true);
        } else if (event.key === 'PageUp' || event.key === 'PageDown') {
            event.preventDefault();
            move(cursor.getUTCFullYear(), cursor.getUTCMonth() + (event.key === 'PageUp' ? -1 : 1), true);
        }
    };
    render();
}

function clock(panel, hour, minute, change) {
    const twelve = new Intl.DateTimeFormat(undefined, { hour: 'numeric' }).resolvedOptions().hour12;
    const row = document.createElement('span');
    row.className = 'lt-clock';
    function wheel(label, max, value, update) {
        const column = document.createElement('span');
        const up = button('', 'Increase ' + label);
        const down = button('', 'Decrease ' + label);
        up.innerHTML = down.innerHTML = icon('arrow');
        const select = document.createElement('select');
        select.setAttribute('aria-label', label);
        select.tabIndex = 0;
        for (let i = 0; i < max; i++) {
            select.add(new Option(two(max === 12 ? i || 12 : i), String(i)));
        }
        select.value = value;
        select.onchange = () => update(+select.value);
        function step(delta) {
            select.value = (+select.value + max + delta) % max;
            update(+select.value);
        }
        up.onclick = () => step(1);
        down.onclick = () => step(-1);
        column.append(up, select, down);
        row.append(column);
    }
    const cycle = twelve ? 12 : 24;
    wheel('Hour', cycle, hour % cycle, h => {
        hour = h + (hour >= 12 && twelve ? 12 : 0);
        change(hour, minute);
    });
    row.append(':');
    wheel('Minute', 60, minute, m => {
        minute = m;
        change(hour, minute);
    });
    if (twelve) {
        const meridiem = document.createElement('span');
        meridiem.className = 'lt-period';
        for (const name of ['AM', 'PM']) {
            const option = button(name);
            option.setAttribute('aria-pressed', String((name === 'PM') === (hour >= 12)));
            option.onclick = () => {
                hour = hour % 12 + (name === 'PM' ? 12 : 0);
                for (const child of meridiem.children) child.setAttribute('aria-pressed', String(child === option));
                change(hour, minute);
            };
            meridiem.append(option);
        }
        row.append(meridiem);
    }
    panel.append(row);
}
