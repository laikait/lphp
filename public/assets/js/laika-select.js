// Remote responses use the same map of values and group labels as Form::options().
function remoteGroups(entries) {
    function item(value, entry) {
        if (typeof entry === 'string') return { value, label: entry, disabled: false };
        if (typeof entry?.label !== 'string' || typeof entry.disabled !== 'boolean') {
            throw new TypeError('Invalid select option');
        }
        return { value, label: entry.label, disabled: entry.disabled };
    }
    return Object.entries(entries).map(([key, entry]) => {
        const descriptor = typeof entry?.disabled === 'boolean';
        if (typeof entry === 'string' || (descriptor && Object.hasOwn(entry, 'label'))) {
            return { label: null, disabled: false, items: [item(key, entry)] };
        }
        const options = descriptor ? entry.options : entry;
        return {
            label: key, disabled: descriptor && entry.disabled,
            items: Object.entries(options).map(([id, child]) => item(id, child))
        };
    });
}

// Only the native select carries a name. Keep previously selected remote IDs
// for submission even when they aren't in the current page of search results.
function replaceOptions(select, groups, keep) {
    const selected = new Map();
    const fragment = document.createDocumentFragment();
    for (const option of select.options) {
        if (!option.value && !fragment.childElementCount) fragment.append(option.cloneNode(true));
        else if (keep && option.selected && !option.matches(':disabled')) selected.set(option.value, option);
    }
    const seen = new Set();
    for (const group of groups) {
        const container = group.label === null ? fragment : document.createElement('optgroup');
        if (container !== fragment) {
            container.label = group.label;
            container.disabled = group.disabled;
            fragment.append(container);
        }
        for (const { value, label, disabled } of group.items) {
            if (seen.has(value)) throw new TypeError('Duplicate select value');
            seen.add(value);
            const active = selected.delete(value) && !group.disabled && !disabled;
            const option = new Option(label, value, false, active);
            option.disabled = disabled;
            container.append(option);
        }
    }
    for (const option of selected.values()) {
        const retained = new Option(option.text, option.value, false, true);
        retained.hidden = true;
        fragment.append(retained);
    }
    select.replaceChildren(fragment);
}

// Local search ignores case and accents. Only U+0300 to U+036F are stripped, so
// vowel signs in other scripts still count.
const fold = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase();

let sequence = 0;
let closeActive;

export function initSelect(form, select, parentValue) {
    if (select.disabled) return;
    const { remote, parent, options } = select.dataset;
    const local = options ? JSON.parse(options) : null;
    const initial = parent || remote ? select.cloneNode(true) : null;
    const parentId = () => parent ? parentValue(form, parent) : '';
    let timer, controller, dropdown;

    function cancel() {
        clearTimeout(timer);
        controller?.abort();
    }
    function search(term) {
        cancel();
        const value = parentId();
        if (parent && !value) {
            dropdown.message('Choose ' + parent.replaceAll('_', ' ') + ' first');
            return;
        }
        if (!remote) {
            dropdown.results(term);
            return;
        }
        dropdown.message('Searching…', true);
        controller = new AbortController();
        const { signal } = controller;
        timer = setTimeout(async () => {
            try {
                const url = new URL(remote, location.origin);
                url.searchParams.set('search', term);
                if (parent) url.searchParams.set('parent', value);
                const response = await fetch(url, { signal, mode: 'same-origin', headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('Options unavailable');
                const data = await response.json();
                if (signal.aborted || !select.isConnected || value !== parentId()) return;
                replaceOptions(select, remoteGroups(data), true);
                dropdown.refresh();
                dropdown.results('');
            } catch (error) {
                if (signal.aborted) return;
                dropdown.message('Could not load options. Try again.');
                form.dispatchEvent(new CustomEvent('laika:error', { bubbles: true, detail: { error } }));
            }
        }, term ? 200 : 0);
    }

    if (select.hasAttribute('data-searchable')) dropdown = createDropdown(select, search, cancel);
    if (parent) form.addEventListener('change', event => {
        if (event.target.name !== parent) return;
        dropdown?.close();
        const value = parentId();
        replaceOptions(select, local && Object.hasOwn(local, value) ? local[value] : [], false);
        select.dispatchEvent(new Event('change', { bubbles: true }));
    });
    if (initial || dropdown) form.addEventListener('reset', event => queueMicrotask(() => {
        if (event.defaultPrevented) return;
        dropdown?.close();
        if (initial) select.replaceChildren(...initial.cloneNode(true).children);
        select.setCustomValidity('');
        dropdown?.refresh();
    }));
}

function createDropdown(select, search, cancel) {
    const id = 'laika-select-' + ++sequence;
    const label = select.labels[0];
    const root = document.createElement('div');
    root.className = 'laika-dropdown';
    // Field and option text is assigned via textContent below.
    root.innerHTML = `
        <div class="ls-control">
            <span class="ls-tags"></span>
            <button class="ls-toggle" type="button" aria-haspopup="listbox" aria-expanded="false"></button>
            <button class="ls-clear" type="button" aria-label="Clear selection" hidden>×</button>
            <svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
        </div>
        <div class="ls-panel" hidden>
            <input type="search" role="combobox" aria-expanded="true" aria-autocomplete="list" autocomplete="off" placeholder="Search…">
            <div class="ls-status" role="status"></div>
            <div class="ls-options" role="listbox"></div>
        </div>`;
    const find = selector => root.querySelector(selector);
    const control = find('.ls-control');
    const trigger = find('.ls-toggle');
    const clear = find('.ls-clear');
    const tags = find('.ls-tags');
    const panel = find('.ls-panel');
    const input = find('input');
    const list = find('.ls-options');
    const status = find('.ls-status');
    const placeholder = select.dataset.placeholder || 'Select';
    const limit = Number(select.dataset.limit) || Infinity;
    let choices = [];
    let index = -1;
    let filter = '';
    let displayingResults = false;

    if (label?.contains(select)) label.after(select);
    const name = label?.textContent.trim() || select.name.replace('[]', '');
    trigger.id = id;
    if (label) label.htmlFor = id;
    input.setAttribute('aria-label', 'Search ' + name);
    list.id = id + '-options';
    list.setAttribute('aria-label', name);
    if (select.multiple) list.setAttribute('aria-multiselectable', 'true');
    input.setAttribute('aria-controls', list.id);
    trigger.setAttribute('aria-controls', list.id);
    select.before(root);
    root.prepend(select);
    select.tabIndex = -1;
    select.setAttribute('aria-label', name);
    select.addEventListener('focus', () => trigger.focus());
    select.addEventListener('invalid', () => trigger.setAttribute('aria-invalid', 'true'));
    if (select.required) input.setAttribute('aria-required', 'true');

    function changed() {
        select.removeAttribute('aria-invalid');
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function refresh() {
        const selected = [...select.selectedOptions].filter(option => option.value);
        const text = selected.map(option => option.text).join(', ') || placeholder;
        trigger.textContent = select.multiple && selected.length ? '' : text;
        trigger.setAttribute('aria-label', name + ', ' + text);
        trigger.classList.toggle('ls-placeholder', !selected.length);
        if (select.hasAttribute('aria-invalid') || select.matches(':user-invalid')) {
            trigger.setAttribute('aria-invalid', 'true');
        } else trigger.removeAttribute('aria-invalid');
        clear.hidden = !selected.length;
        tags.replaceChildren();
        if (!select.multiple) return;
        for (const option of selected) {
            const tag = document.createElement('button');
            tag.type = 'button';
            tag.className = 'ls-tag';
            tag.setAttribute('aria-label', 'Remove ' + option.text);
            tag.textContent = option.text + ' ×';
            tag.onclick = () => {
                option.selected = false;
                changed();
                (panel.hidden ? trigger : input).focus();
            };
            tags.append(tag);
        }
    }

    function highlight(next, scroll = true) {
        choices[index]?.classList.remove('ls-active');
        index = next;
        const current = choices[index];
        if (!current) {
            input.removeAttribute('aria-activedescendant');
            return;
        }
        current.classList.add('ls-active');
        input.setAttribute('aria-activedescendant', current.id);
        if (scroll) current.scrollIntoView({ block: 'nearest' });
    }
    function message(text, loading = false) {
        displayingResults = false;
        highlight(-1);
        choices = [];
        list.replaceChildren();
        list.setAttribute('aria-busy', String(loading));
        status.textContent = text;
    }

    function results(term, preserve = false) {
        const current = preserve ? choices[index]?.id : null;
        filter = term;
        const match = fold(term);
        message('');
        displayingResults = true;
        const full = select.multiple && select.selectedOptions.length >= limit;
        let lastGroup, container = list, selected = -1;
        for (const option of select.options) {
            if (!option.value || option.hidden) continue;
            const group = option.closest('optgroup');
            if (match && !fold(option.text).includes(match) && !(group && fold(group.label).includes(match))) continue;
            if (group !== lastGroup) {
                lastGroup = group;
                container = list;
                if (group) {
                    container = document.createElement('div');
                    container.setAttribute('role', 'group');
                    container.setAttribute('aria-label', group.label);
                    const heading = document.createElement('div');
                    heading.className = 'ls-heading';
                    heading.textContent = group.label;
                    container.append(heading);
                    list.append(container);
                }
            }
            const item = document.createElement('div');
            item.id = list.id + '-' + option.index;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', String(option.selected));
            item.textContent = option.text;
            if (option.matches(':disabled') || (full && !option.selected)) {
                item.setAttribute('aria-disabled', 'true');
            } else {
                if (current ? item.id === current : option.selected && !select.multiple) selected = choices.length;
                const position = choices.length;
                item.onpointermove = () => highlight(position, false);
                choices.push(item);
                item.onclick = () => {
                    if (select.multiple) option.selected = !option.selected;
                    else select.value = option.value;
                    changed();
                    if (select.multiple) input.focus({ preventScroll: true });
                    else close(true);
                };
            }
            container.append(item);
        }
        if (!list.childElementCount) status.textContent = 'No results found';
        else if (full) status.textContent = 'Selection limit reached (' + limit + ')';
        highlight(selected >= 0 ? selected : choices.length ? 0 : -1);
    }

    function outside(event) {
        if (!root.contains(event.target)) close();
    }
    function close(restore = false) {
        if (panel.hidden) return;
        cancel();
        panel.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        input.value = '';
        message('');
        document.removeEventListener('pointerdown', outside);
        document.removeEventListener('focusin', outside);
        if (closeActive === close) closeActive = null;
        if (restore) trigger.focus({ preventScroll: true });
    }
    function open() {
        if (select.disabled || !panel.hidden) return;
        closeActive?.();
        closeActive = close;
        panel.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        document.addEventListener('pointerdown', outside);
        document.addEventListener('focusin', outside);
        input.focus({ preventScroll: true });
        search('');
        panel.scrollIntoView({ block: 'nearest' });
    }

    control.onclick = event => {
        if (event.target.closest('.ls-clear,.ls-tag')) return;
        if (panel.hidden) open();
        else close(true);
    };
    clear.onclick = event => {
        event.stopPropagation();
        select.value = '';
        changed();
        close();
        trigger.focus();
    };
    trigger.onkeydown = event => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            open();
        }
    };
    input.oninput = () => search(input.value.trim());
    input.onkeydown = event => {
        if (event.isComposing) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            close(true);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            choices[index]?.click();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (choices.length) highlight((index + (event.key === 'ArrowDown' ? 1 : -1) + choices.length) % choices.length);
        }
    };
    select.form.addEventListener('submit', () => close());
    select.addEventListener('change', () => {
        refresh();
        if (displayingResults) results(filter, true);
    });
    refresh();
    return { message, results, refresh, close };
}
