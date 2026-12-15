// Progressive enhancement. The server owns sorting, validation and authorization.
import { enhanceTable, confirmAction } from './laika-table.js';
import { initSelect } from './laika-select.js';
import { initTemporal } from './laika-temporal.js';
import { initColor } from './laika-color.js';

const pending = new WeakMap();
const timers = new WeakMap();
const tableSelector = '[data-laika-table]';
const interactive = tableSelector + '[data-laika-ajax]';

const selections = new WeakMap();
const layouts = new WeakMap();

function updateBulk(table) {
    const selected = Array.from(table.querySelectorAll('[data-laika-allowed]:enabled'));
    const checked = selected.filter(box => box.checked);
    const all = table.querySelector('[data-laika-all]');
    if (!all) return;
    all.disabled = !selected.length;
    all.checked = checked.length > 0 && checked.length === selected.length;
    all.indeterminate = checked.length > 0 && checked.length < selected.length;
    const bulk = table.querySelector('[data-laika-bulk]');
    const saved = selections.get(table);
    if (saved) {
        bulk.querySelectorAll('[data-saved]').forEach(input => input.remove());
        selected.forEach(box => {
            if (box.checked) saved.set(box.value, box.dataset.laikaAllowed);
            else saved.delete(box.value);
        });
        const visible = new Set(selected.map(box => box.value));
        for (const id of saved.keys()) {
            if (visible.has(id)) continue;
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'ids[]';
            input.value = id;
            input.dataset.saved = '';
            bulk.append(input);
        }
        bulk.querySelector('[data-count]').textContent = saved.size + ' / ' + table.dataset.selection;
    }
    const rights = saved ? [...saved.values()] : checked.map(box => box.dataset.laikaAllowed);
    bulk.querySelectorAll('button[type=submit]').forEach((button, index) => {
        button.disabled = !bulk.elements.all_matching?.checked && (!rights.length || (saved && saved.size > Number(table.dataset.selection)) ||
            rights.some(list => !list.split(',').includes(String(index))));
    });
}



async function request(root, address, options = {}) {
    if (!root.dispatchEvent(new CustomEvent('laika:beforeload', {bubbles:true, cancelable:true, detail:{address}}))) return;
    const url = new URL(address, location.href);
    if (url.origin !== location.origin) return;
    clearTimeout(timers.get(root));
    pending.get(root)?.abort();
    const controller = new AbortController();
    pending.set(root, controller);
    root.setAttribute('aria-busy', 'true');
    const output = root.querySelector('output');
    const table = root.matches(tableSelector);
    try {
        const result = await fetch(url, {
            ...options,
            signal: controller.signal,
            mode: 'same-origin',
            headers: { Accept: 'text/html, application/json;q=0.8', 'X-Requested-With': 'XMLHttpRequest' }
        });
        if (result.redirected) {
            location.assign(result.url);
            return;
        }
        const json = result.headers.get('content-type')?.includes('application/json');
        const data = json ? await result.json() : await result.text();
        if (controller.signal.aborted) return;
        if (!json && (result.ok || result.status === 422)) {
            const doc = new DOMParser().parseFromString(data, 'text/html');
            const key = table ? 'data-laika-table' : 'data-laika-form';
            const next = Array.from(doc.querySelectorAll('[' + key + ']')).find(
                element => element.getAttribute(key) === root.getAttribute(key)
            );
            if (next) {
                const focused = root.contains(document.activeElement) ? document.activeElement : null;
                root.dispatchEvent(new Event('laika:dispose'));
                root.replaceWith(next);
                if (table) {
                    initTable(next, root);
                    if (focused?.type === 'search') {
                        const input = next.querySelector('[data-laika-search]')?.elements.namedItem(focused.name);
                        input?.focus({ preventScroll: true });
                        input?.setSelectionRange(focused.selectionStart, focused.selectionEnd);
                    }
                } else {
                    initForm(next);
                    next.querySelector('[aria-invalid=true]')?.focus();
                }
                next.dispatchEvent(new CustomEvent('laika:updated', { bubbles: true, detail: { status: result.status } }));
                return;
            }
        }
        if (!json && result.status !== 204) throw new Error('Expected a matching component.');
        if (output) output.textContent = data?.message ?? (result.ok ? '' : root.dataset.laikaError || 'Request failed');
        root.dispatchEvent(new CustomEvent(result.ok ? 'laika:success' : 'laika:error', {
            bubbles: true, detail: { status: result.status, data }
        }));
    } catch (error) {
        if (controller.signal.aborted) return;
        if (output) output.textContent = root.dataset.laikaError || 'Request failed';
        root.dispatchEvent(new CustomEvent('laika:error', { bubbles: true, detail: { error } }));
    } finally {
        if (pending.get(root) === controller) {
            root.removeAttribute('aria-busy');
            pending.delete(root);
        }
    }
}

document.addEventListener('click', event => {
    const confirmLink = event.target.closest('[data-laika-table] a[data-confirm]');
    if (confirmLink) {
        event.preventDefault();
        confirmAction(confirmLink, () => location.assign(confirmLink.href));
        return;
    }
    const link = event.target.closest('a[data-laika-page]');
    const root = link?.closest(interactive);
    if (!root || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    request(root, link.href);
});

document.addEventListener('submit', event => {
    const form = event.target;
    if (form.closest(tableSelector) && event.submitter?.hasAttribute('data-confirm') && !approved.delete(event.submitter)) {
        event.preventDefault();
        const button = event.submitter;
        confirmAction(button, () => {
            approved.add(button);
            try { form.requestSubmit(button); } finally { approved.delete(button); }
        });
        return;
    }
    const table = form.matches('[data-laika-search],[data-page-jump]') && form.closest(interactive);
    if (event.defaultPrevented || (!table && !form.matches('[data-laika-form][data-laika-ajax]'))) return;
    event.preventDefault();
    if (!table && pending.has(form)) return;
    const body = new FormData(form);
    const url = new URL(form.getAttribute('action'), location.href);
    if (form.getAttribute('method') === 'get') {
        for (const key of new Set(body.keys())) url.searchParams.delete(key);
        for (const [key, value] of body) url.searchParams.append(key, value);
        request(table || form, url);
    } else {
        request(form, url, { method: 'POST', body });
    }
});

document.addEventListener('input', event => {
    const form = event.target.closest('[data-laika-search]');
    const root = form?.closest(interactive);
    if (!root || event.target.type !== 'search') return;
    pending.get(root)?.abort();
    clearTimeout(timers.get(root));
    timers.set(root, setTimeout(() => form.requestSubmit(), 300));
});

document.addEventListener('change', event => {
    const table = event.target.closest(tableSelector);
    if (!table) return;
    if (event.target.matches('[data-laika-all]')) {
        table.querySelectorAll('[data-laika-allowed]:enabled').forEach(box => { box.checked = event.target.checked; });
    }
    if (event.target.matches('[data-laika-all], [data-laika-allowed]')) updateBulk(table);
    if (table.matches(interactive) && !event.target.closest('.lt-panel') && event.target.matches('[data-laika-search] :is(select,input[type=date],input[type=number])')) event.target.form.requestSubmit();
});

function filterKey(table) {
    const url = new URL(table.dataset.current, location.href);
    for (const name of ['page', 'size', 'sort', 'direction', 'before', 'after']) url.searchParams.delete(name);
    return url.href;
}

const mounted = new WeakSet();
const approved = new WeakSet();
export function mountTable(table) {
    initTable(table);
}

function initTable(table, previous) {
    if (mounted.has(table)) return;
    mounted.add(table);
    if (+table.dataset.selection && table.querySelector('[data-laika-bulk]')) {
        const saved = previous && filterKey(previous) === filterKey(table) ? selections.get(previous) : new Map();
        selections.set(table, saved);
        table.querySelectorAll('[data-laika-allowed]').forEach(box => {
            if (box.disabled) saved.delete(box.value);
            else box.checked = saved.has(box.value);
        });
        table.querySelector('[data-clear]').onclick = () => {
            saved.clear();
            const matching = table.querySelector("[name=all_matching]");
            if (matching?.checked) { matching.checked = false; matching.dispatchEvent(new Event('change',{bubbles:true})); }
            table.querySelectorAll('[data-laika-allowed]').forEach(box => { box.checked = false; });
            updateBulk(table);
        };
    }
    updateBulk(table);
    table.querySelectorAll('[data-laika-bulk], [data-inline] form, [data-laika-form]').forEach(initForm);
    const options = table.querySelector('[data-customize]');
    if (options) initColumns(table, options, layouts.get(previous));
    const print = table.querySelector('[data-print]');
    if (print) print.onclick = () => {
        table.classList.add('laika-print');
        try { window.print(); } finally { table.classList.remove('laika-print'); }
    };
    table.querySelectorAll(':is([data-laika-search],[data-inline]) input:is([type=date],[type=time],[type=datetime-local])').forEach(initTemporal);
    if (table.hasAttribute('data-grid')) enhanceTable(table, previous, request, updateBulk);
    table.dispatchEvent(new CustomEvent('laika:mounted', {bubbles:true}));
    const delay = +table.dataset.refresh * 1000;
    if (delay) {
        const refresh = async () => {
            if (!table.isConnected) return;
            if (!document.hidden && !pending.has(table) && !table.contains(document.activeElement)
                && !table.querySelector('details[open]')) {
                await request(table, table.dataset.current);
            }
            if (table.isConnected) setTimeout(refresh, delay);
        };
        setTimeout(refresh, delay);
    }
}

function initColumns(table, options, layout) {
    const key = table.dataset.preferences && ['laika', table.dataset.preferences, table.dataset.laikaTable].join(':');
    if (!layout && key) {
        try { layout = JSON.parse(localStorage.getItem(key)); } catch { /* Storage is optional. */ }
    }
    const choices = () => [...options.querySelectorAll('[data-choice]')];
    if (Array.isArray(layout)) {
        for (const item of layout) {
            const row = choices().find(el => el.dataset.choice === item?.name);
            if (!row) continue;
            row.querySelector('[type=checkbox]').checked = !item.hidden;
            if (item.width) {
                const range = row.querySelector('[type=range]');
                range.value = item.width;
                range.dataset.sized = '';
            }
            options.append(row);
        }
    }
    const apply = () => {
        const list = choices();
        if (!list.some(row => row.querySelector('input').checked)) list[0].querySelector('input').checked = true;
        const settings = list.map(row => ({
            name: row.dataset.choice, hidden: !row.querySelector('input').checked,
            width: row.querySelector('[data-sized]')?.value
        }));
        layouts.set(table, settings);
        for (const tr of table.querySelectorAll('tr')) {
            const cells = new Map([...tr.cells].filter(c => c.dataset.col).map(c => [c.dataset.col, c]));
            if (!cells.size) continue;
            const end = tr.lastElementChild.dataset.col ? null : tr.lastElementChild;
            for (const item of settings) {
                const cell = cells.get(item.name);
                if (!cell) continue;
                cell.hidden = item.hidden;
                if (item.width) cell.style.width = cell.style.minWidth = item.width + 'px';
                tr.insertBefore(cell, end);
            }
        }
        if (key) {
            try { localStorage.setItem(key, JSON.stringify(settings)); } catch { /* Private browsing. */ }
        }
    };
    options.oninput = ({ target }) => {
        if (target.type === 'range') target.dataset.sized = '';
        apply();
    };
    options.onclick = ({ target }) => {
        if (!target.dataset.move) return;
        const row = target.closest('[data-choice]');
        const list = choices();
        const other = list[list.indexOf(row) + Number(target.dataset.move)];
        if (!other) return;
        if (+target.dataset.move === 1) other.after(row);
        else other.before(row);
        apply();
        target.focus();
    };
    apply();
}

function button(title, handler) {
    const control = document.createElement('button');
    control.type = 'button';
    control.textContent = title;
    control.onclick = handler;
    return control;
}

function parentValue(form, name) {
    const inputs = [...form.elements].filter(el => el.name === name);
    const input = inputs.find(el => el.type !== 'hidden' && (el.type !== 'radio' || el.checked)) || inputs[0];
    if (!input || input.closest('[data-when][hidden]')) return '';
    if (input.type === 'checkbox') return input.checked ? '1' : '0';
    return input.type === 'radio' && !input.checked ? '' : input.value;
}

function initFile(input) {
    const field = input.closest('.laika-field');
    if (input.hasAttribute('data-drop')) {
        field.classList.add('laika-drop');
        field.ondragover = event => event.preventDefault();
        field.ondrop = event => {
            event.preventDefault();
            if (input.disabled || !event.dataTransfer.files.length) return;
            input.files = event.dataTransfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        };
    }
    const preview = document.createElement('div');
    preview.className = 'laika-upload-preview';
    field.append(preview);
    input.onchange = () => {
        preview.replaceChildren();
        const files = [...input.files];
        input.setCustomValidity(files.length > Number(input.dataset.limit || 1) ? 'Too many files' :
            files.some(file => file.size > +input.dataset.bytes) ? 'File is too large' : '');
        if (!input.validity.valid || !input.hasAttribute('data-preview')) return;
        for (const file of files.filter(file => file.type.startsWith('image/'))) {
            const image = new Image();
            image.alt = file.name;
            image.onload = image.onerror = () => URL.revokeObjectURL(image.src);
            image.src = URL.createObjectURL(file);
            preview.append(image);
        }
    };
}

function initRepeat(container) {
    const first = container.firstElementChild;
    if (first.disabled || first.readOnly) return;
    const add = button('Add', () => {
        const input = first.cloneNode();
        input.removeAttribute('id');
        input.defaultValue = input.value = '';
        if (input.matches('[data-color],[data-temporal]')) input.setAttribute('aria-label', first.labels[0]?.textContent || first.name);
        input.removeAttribute('aria-invalid');
        input.required = false;
        input.setCustomValidity('');
        container.append(input);
        attach(input);
        if (input.dataset.color) initColor(input);
        if (input.hasAttribute('data-temporal')) initTemporal(input);
        input.focus();
    });
    const update = () => { add.disabled = container.querySelectorAll('input[name],textarea[name]').length >= +container.dataset.repeat; };
    function attach(input) {
        const remove = button('Remove', () => {
            remove.remove();
            (input.closest('.laika-color,.laika-temporal') || input).remove();
            update();
        });
        input.after(remove);
        update();
    }
    [...container.children].slice(1).forEach(attach);
    container.after(add);
    update();
}

let tabSequence = 0;
function initPanels(form, type) {
    const panels = [...form.querySelectorAll('[data-section=' + type + ']')];
    if (!panels.length) return;
    const wizard = type === 'step';
    const submit = form.querySelector('button[type=submit]');
    const nav = document.createElement('div');
    if (!wizard) {
        nav.className = 'laika-tabs';
        nav.setAttribute('role', 'tablist');
        nav.setAttribute('aria-label', form.dataset.laikaForm);
        panels[0].before(nav);
    }
    let current = 0;
    function show(index) {
        current = index;
        panels.forEach((panel, i) => {
            panel.hidden = i !== current;
            if (!wizard) {
                nav.children[i].setAttribute('aria-selected', String(i === current));
                nav.children[i].tabIndex = i === current ? 0 : -1;
            }
        });
        if (wizard && submit) submit.hidden = index !== panels.length - 1;
    }
    panels.forEach((panel, i) => {
        if (wizard) {
            if (i) panel.append(button('Back', () => show(i - 1)));
            if (i < panels.length - 1) panel.append(button('Next', () => {
                for (const input of panel.elements) if (!input.reportValidity()) return;
                show(i + 1);
            }));
        } else {
            const legend = panel.querySelector('legend');
            const tab = button(legend.textContent, () => show(i));
            legend.hidden = true;
            panel.id ||= 'laika-panel-' + ++tabSequence;
            tab.id = panel.id + '-tab';
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-controls', panel.id);
            panel.setAttribute('role', 'tabpanel');
            panel.setAttribute('aria-labelledby', tab.id);
            tab.onkeydown = event => {
                const offset = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: panels.length - 1 }[event.key];
                if (offset === undefined) return;
                event.preventDefault();
                show((offset + panels.length) % panels.length);
                nav.children[current].focus();
            };
            nav.append(tab);
        }
    });
    form.addEventListener('invalid', event => {
        const index = panels.findIndex(panel => panel.contains(event.target));
        if (index >= 0 && form.querySelector(':is(input,select,textarea):invalid') === event.target) show(index);
    }, true);
    show(Math.max(0, panels.findIndex(panel => panel.querySelector('[aria-invalid=true]'))));
}

function initPassword(input) {
    const wrapper = document.createElement('span');
    wrapper.className = 'laika-password';
    const toggle = button('', () => {
        if (!input.disabled) reveal(input.type === 'password');
    });
    if (input.id) toggle.setAttribute('aria-controls', input.id);
    toggle.innerHTML = '<svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'
        + '<g><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></g>'
        + '<path d="M3 3l18 18M9.5 5.3A10 10 0 0 1 12 5c6.5 0 10 7 10 7s-.9 1.8-2.7 3.6M6 6.9A18 18 0 0 0 2 12s3.5 7 10 7c1.6 0 3-.4 4.3-1M10 10a3 3 0 0 0 4 4"/></svg>';
    function reveal(visible) {
        input.type = visible ? 'text' : 'password';
        toggle.title = visible ? input.dataset.hidePassword || 'Hide password' : input.dataset.showPassword || 'Show password';
        toggle.setAttribute('aria-label', toggle.title);
    }
    reveal(false);
    input.before(wrapper);
    wrapper.append(input, toggle);
    input.form.addEventListener('reset', () => reveal(false));
    input.form.addEventListener('submit', () => reveal(false));
}

const mountedForms = new WeakSet();
function initForm(form) {
    if (mountedForms.has(form)) return;
    mountedForms.add(form);
    for (const input of form.querySelectorAll('input[type="password"]')) initPassword(input);
    function validateChoice(input) {
        if (!input.hasAttribute('data-choices')) return;
        const value = input.type === 'number' ? input.valueAsNumber : input.value;
        input.setCustomValidity(input.value && !JSON.parse(input.dataset.choices).includes(value) ? 'Choose an allowed value' : '');
    }
    form.querySelectorAll('[data-choices]').forEach(validateChoice);
    form.addEventListener('input', event => validateChoice(event.target));
    for (const field of form.querySelectorAll('[data-repeat]')) initRepeat(field);
    for (const input of form.querySelectorAll('[data-temporal]')) initTemporal(input);
    for (const input of form.querySelectorAll('[data-color]')) initColor(input);
    for (const input of form.querySelectorAll('[data-bytes]')) initFile(input);
    for (const select of form.querySelectorAll('select')) {
        initSelect(form, select, parentValue);
        if (select.multiple) select.addEventListener('change', () => {
            select.setCustomValidity(select.selectedOptions.length > +select.dataset.limit ? 'Too many options' : '');
        });
    }
    for (const input of form.querySelectorAll('textarea[data-rich]')) {
        if (input.disabled || input.readOnly || !input.dispatchEvent(new CustomEvent('laika:editor', { bubbles: true, cancelable: true }))) continue;
        if (input.dataset.rich === 'html') {
            import('./laika-editor.js').then(({ mountEditor }) => {
                if (input.isConnected) mountEditor(input);
            }).catch(error => {
                input.dispatchEvent(new CustomEvent('laika:error', { bubbles: true, detail: { error } }));
            });
            continue;
        }
        const bar = document.createElement('div');
        for (const [label, mark] of [['Bold', '**'], ['Italic', '*'], ['Code', String.fromCharCode(96)]]) {
            bar.append(button(label, () => {
                const text = input.value.slice(input.selectionStart, input.selectionEnd);
                input.setRangeText(mark + text + mark, input.selectionStart, input.selectionEnd, 'select');
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.focus();
            }));
        }
        input.before(bar);
    }
    const conditions = () => {
        for (const field of form.querySelectorAll('[data-when]')) {
            field.hidden = parentValue(form, field.dataset.when) !== field.dataset.equals;
            for (const input of field.querySelectorAll('input,textarea,select')) {
                input.disabled = field.hidden || input.hasAttribute('data-locked');
            }
        }
    };
    form.addEventListener('input', conditions);
    form.addEventListener('change', conditions);
    conditions();
    initPanels(form, 'tab');
    initPanels(form, 'step');
    form.querySelectorAll('[data-accordion]').forEach(panel => {
        if (panel.querySelector('[aria-invalid=true]')) panel.open = true;
        panel.addEventListener('invalid', () => { panel.open = true; }, true);
    });
}

document.querySelectorAll(tableSelector).forEach(table => initTable(table));
document.querySelectorAll('[data-laika-form]').forEach(initForm);
