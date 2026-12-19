// The named input is the single submitted value. Sliders use HSV internally.
const palette = ['#DC3545', '#EA750A', '#E9B507', '#45913E', '#157568', '#168DB6', '#315BC8', '#8245BC', '#273445', '#FFFFFF'];
const clamp = n => Math.max(0, Math.min(1, n));
const round = n => Number(n.toFixed(3));
const hexByte = n => n.toString(16).padStart(2, '0').toUpperCase();

function fromRgb(r, g, b, a = 1) {
    const high = Math.max(r, g, b);
    const d = high - Math.min(r, g, b);
    const sector = !d ? 0 : high === r ? (g - b) / d : high === g ? 2 + (b - r) / d : 4 + (r - g) / d;
    return { h: (sector * 60 + 360) % 360, s: high ? d / high : 0, v: high / 255, a };
}

function rgb({ h, s, v }) {
    return [5, 3, 1].map(n => {
        const k = (n + h / 60) % 6;
        return Math.round(255 * v * (1 - s * clamp(Math.min(k, 4 - k))));
    });
}

// Call only after checking the field pattern or validating a HEX swatch.
function parse(value) {
    if (value.startsWith('#')) {
        const [r, g, b, alpha = 255] = value.slice(1).match(/../g).map(x => parseInt(x, 16));
        return fromRgb(r, g, b, alpha / 255);
    }
    const [x, y, z, a = 1] = value.slice(value.indexOf('(') + 1).split(',').map(parseFloat);
    if (value.startsWith('rgb')) return fromRgb(x, y, z, a);
    const l = z / 100;
    const v = l + y / 100 * Math.min(l, 1 - l);
    return { h: x, s: v ? 2 * (1 - l / v) : 0, v, a };
}

function serialize(state, format) {
    const { h, s, v, a } = state;
    if (format.startsWith('hex')) {
        return '#' + rgb(state).map(hexByte).join('') + (format === 'hexa' ? hexByte(Math.round(a * 255)) : '');
    }
    const l = v * (1 - s / 2);
    const saturation = l <= 0 || l >= 1 ? 0 : clamp((v - l) / Math.min(l, 1 - l));
    const channels = format.startsWith('rgb') ? rgb(state) : [round(h), round(saturation * 100) + '%', round(l * 100) + '%'];
    if (format.endsWith('a')) channels.push(round(a));
    return format + '(' + channels.join(', ') + ')';
}

let sequence = 0;
let closePicker;

export function initColor(input) {
    const format = input.dataset.color;
    const alpha = format.endsWith('a');
    const locked = input.disabled || input.readOnly;
    const initial = input.value;
    const valid = value => new RegExp('^(?:' + input.pattern + ')$').test(value);
    const presets = input.dataset.palette === undefined ? palette : input.dataset.palette.split(',').filter(Boolean);
    const recentKey = ['laika-colors', location.pathname, input.form.dataset.laikaForm, input.name].join(':');
    let state = parse(valid(initial) ? initial : '#000000');
    let dirty = false;
    const root = document.createElement('span');
    root.className = 'laika-color';
    // Static markup only. User values are assigned through DOM properties.
    root.innerHTML = `
        <span class="lc-row">
            <button type="button" class="lc-open" aria-label="Choose color" aria-expanded="false">
                <span class="lc-tile"><span></span></span>
            </button>
            <button type="button" class="lc-chevron" tabindex="-1" aria-label="Toggle color picker">⌄</button>
        </span>
        <span class="lc-panel" role="group" aria-label="Color picker" hidden>
            <span class="lc-plane" aria-hidden="true"><span></span></span>
            <span class="lc-keyboard">
                <label>Saturation<input type="range" max="100"></label>
                <label>Brightness<input type="range" max="100"></label>
            </span>
            <label class="lc-line">Hue<input class="lc-hue" type="range" max="360"><span></span></label>
            <label class="lc-line">Opacity<input class="lc-opacity" type="range" max="100"><span></span></label>
            <span class="lc-presets" role="group" aria-label="Palette"></span>
            <span class="lc-recent" hidden>Recent<span></span></span>
            <span class="lc-tools">
                <button type="button" data-act="sample" hidden>Pick</button>
                <button type="button" data-act="copy">Copy</button>
                <button type="button" data-act="clear">Clear</button>
                <button type="button" data-act="reset">Reset</button>
                <button type="button" data-act="done">Done</button>
            </span>
            <span class="lc-status" role="status"></span>
        </span>`;
    const get = selector => root.querySelector(selector);
    const open = get('.lc-open');
    const chevron = get('.lc-chevron');
    const panel = get('.lc-panel');
    const plane = get('.lc-plane');
    const [sat, brightness, hue, opacity] = panel.querySelectorAll('input');
    const status = get('.lc-status');
    const anchor = input.closest('label');
    if (anchor && !anchor.htmlFor) {
        input.id ||= 'laika-color-input-' + ++sequence;
        anchor.htmlFor = input.id;
        anchor.after(input);
    }
    input.before(root);
    input.type = 'text';
    input.value = initial;
    input.placeholder ||= input.title;
    input.autocomplete = 'off';
    input.spellcheck = false;
    chevron.before(input);
    panel.id = 'laika-color-panel-' + ++sequence;
    open.setAttribute('aria-controls', panel.id);
    opacity.parentElement.hidden = !alpha;
    open.disabled = locked;
    chevron.hidden = locked;
    const sample = get('[data-act=sample]');
    sample.hidden = !window.EyeDropper || !window.isSecureContext;
    sample.title = 'Pick a color from the screen';

    function draw() {
        const { h, s, v, a } = state;
        const solid = serialize(state, 'hex');
        root.style.setProperty('--lc-tone', 'hsl(' + h + ', 100%, 50%)');
        root.style.setProperty('--lc-solid', solid);
        root.style.setProperty('--lc-preview', valid(input.value) ? input.value : 'transparent');
        plane.firstElementChild.style.left = s * 100 + '%';
        plane.firstElementChild.style.top = (1 - v) * 100 + '%';
        sat.value = Math.round(s * 100);
        brightness.value = Math.round(v * 100);
        hue.value = Math.round(h);
        opacity.value = Math.round(a * 100);
        hue.nextElementSibling.textContent = hue.value + '°';
        opacity.nextElementSibling.textContent = opacity.value + '%';
        get('[data-act=copy]').disabled = !valid(input.value);
    }

    function commit(value = serialize(state, format)) {
        input.value = value;
        dirty = true;
        draw();
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function read() {
        if (valid(input.value)) state = parse(input.value);
        draw();
    }

    function recent() {
        try {
            const values = JSON.parse(localStorage.getItem(recentKey) || '[]');
            return values.filter(v => typeof v === 'string' && valid(v)).slice(0, 8);
        } catch { return []; }
    }

    function remember() {
        if (!dirty || !valid(input.value)) return;
        dirty = false;
        const values = [input.value, ...recent().filter(value => value !== input.value)].slice(0, 8);
        try { localStorage.setItem(recentKey, JSON.stringify(values)); } catch { /* Storage is optional. */ }
    }

    function swatches(container, values, keepAlpha) {
        container.replaceChildren();
        for (const value of values) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'lc-tile';
            button.title = value;
            button.setAttribute('aria-label', value);
            const chip = document.createElement('span');
            chip.style.backgroundColor = value;
            button.append(chip);
            button.onclick = () => {
                const next = parse(value);
                if (keepAlpha) next.a = state.a;
                state = next;
                commit(keepAlpha ? serialize(state, format) : value);
            };
            container.append(button);
        }
    }

    function close() {
        remember();
        panel.hidden = true;
        open.setAttribute('aria-expanded', 'false');
        document.removeEventListener('pointerdown', outside);
        if (closePicker === close) closePicker = null;
    }
    function outside(event) {
        if (!root.contains(event.target)) close();
    }
    function toggle() {
        if (input.disabled || locked) return;
        if (!panel.hidden) return close();
        closePicker?.();
        closePicker = close;
        status.textContent = '';
        const colors = recent();
        get('.lc-recent').hidden = !colors.length;
        swatches(get('.lc-recent span'), colors, false);
        panel.hidden = false;
        open.setAttribute('aria-expanded', 'true');
        document.addEventListener('pointerdown', outside);
        panel.scrollIntoView({ block: 'nearest' });
    }
    open.onclick = chevron.onclick = toggle;
    root.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !panel.hidden) {
            event.preventDefault();
            close();
            open.focus();
        }
        if (event.target === input && event.altKey && event.key === 'ArrowDown') {
            event.preventDefault();
            toggle();
        }
    });
    root.addEventListener('focusout', event => {
        if (event.relatedTarget && !root.contains(event.relatedTarget)) close();
    });
    input.addEventListener('input', () => {
        if (input.value !== serialize(state, format)) read();
        dirty = true;
    });
    input.addEventListener('change', () => { if (panel.hidden) remember(); });
    input.form.addEventListener('reset', () => queueMicrotask(() => {
        dirty = false;
        close();
        read();
    }));

    function position(event) {
        const rect = plane.getBoundingClientRect();
        state.s = clamp((event.clientX - rect.left) / rect.width);
        state.v = 1 - clamp((event.clientY - rect.top) / rect.height);
        commit();
    }
    plane.onpointerdown = event => {
        if (event.button !== 0) return;
        plane.setPointerCapture(event.pointerId);
        position(event);
    };
    plane.onpointermove = event => {
        if (plane.hasPointerCapture(event.pointerId)) position(event);
    };
    sat.oninput = () => { state.s = +sat.value / 100; commit(); };
    brightness.oninput = () => { state.v = +brightness.value / 100; commit(); };
    hue.oninput = () => { state.h = +hue.value; commit(); };
    opacity.oninput = () => { state.a = +opacity.value / 100; commit(); };
    get('[data-act=done]').onclick = () => { close(); open.focus(); };
    get('[data-act=clear]').onclick = () => { commit(''); input.focus(); };
    get('[data-act=reset]').onclick = () => {
        state = parse(valid(initial) ? initial : '#000000');
        commit(initial);
    };
    get('[data-act=copy]').onclick = async () => {
        try {
            await navigator.clipboard.writeText(input.value);
            status.textContent = 'Color copied';
        } catch {
            input.select();
            status.textContent = 'Use your keyboard to copy the selected color.';
        }
    };
    sample.onclick = async () => {
        try {
            const result = await new EyeDropper().open();
            state = { ...parse(result.sRGBHex), a: state.a };
            commit();
        } catch (error) {
            if (error.name !== 'AbortError') status.textContent = 'Screen sampling unavailable.';
        }
    };
    swatches(get('.lc-presets'), presets, true);
    draw();
}
