const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
};
function icon(paths) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    for (const [key, value] of Object.entries({ viewBox: '0 0 24 24', width: 17, height: 17, stroke: 'currentColor', 'stroke-width': 2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', fill: 'none', 'aria-hidden': true })) svg.setAttribute(key, value);
    for (const [type, attrs] of paths) {
        const child = document.createElementNS(ns, type);
        for (const [key, value] of Object.entries(attrs)) child.setAttribute(key, value);
        svg.append(child);
    }
    return svg;
}
function button(title, paths, run) {
    const control = element('button', '', paths ? '' : title);
    control.type = 'button';
    control.dataset.leCommand = title;
    control.title = title;
    control.setAttribute('aria-label', title);
    if (paths) control.append(icon(paths));
    control.onmousedown = event => event.preventDefault();
    control.onclick = run;
    return control;
}
function menu(label, options, run) {
    const select = element('select');
    select.setAttribute('aria-label', label);
    select.title = label;
    for (const [value, title] of options) select.add(new Option(title, value));
    select.onchange = () => run(select.value);
    return select;
}

export { element, icon, button, menu };

// All dialogs live outside the parent form. Only static markup is passed here.
export function panel(editor, title, markup, submit, apply) {
    const dialog = element('dialog', 'le-dialog le-panel');
    dialog.setAttribute('aria-label', title);
    const form = element('form');
    form.method = 'dialog';
    const body = element('div', 'le-fields');
    body.innerHTML = markup;
    const notice = element('output');
    notice.setAttribute('role', 'status');
    const actions = element('div', 'le-actions');
    actions.append(button(submit ? 'Cancel' : 'Close', null, () => dialog.close()));
    const ok = button(submit || 'Done');
    if (submit) {
        ok.type = 'submit';
        actions.append(ok);
    }
    form.append(element('h3', '', title), body, notice, actions);
    form.onsubmit = async event => {
        event.preventDefault();
        if (!submit || ok.disabled) return;
        ok.disabled = true;
        try {
            if (await apply(Object.fromEntries(new FormData(form)), dialog) !== false) dialog.close();
        } catch (error) {
            notice.textContent = editor?.t(error.message) ?? error.message;
        } finally { ok.disabled = false; }
    };
    dialog.append(form);
    dialog.onclose = () => dialog.remove();
    document.body.append(dialog);
    editor?.localize(dialog);
    dialog.showModal();
    return { dialog, form, body, notice, ok, get: selector => body.querySelector(selector) };
}

export function download(data, type, filename) {
    const link = element('a');
    link.download = filename;
    link.href = URL.createObjectURL(new Blob([data], { type }));
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 30000);
}

export function report(editor, error) {
    panel(editor, 'Editor', '', null).notice.textContent = editor?.t(error.message) ?? error.message;
}

// Keep a draft order until the user applies the dialog.
export function orderList(editor, container, entries, label, remove) {
    container.classList.add('le-order');
    let source;
    function move(from, to) {
        if (from === to || to < 0 || to >= entries.length) return;
        entries.splice(to, 0, entries.splice(from, 1)[0]);
        render();
        container.children[to].focus();
    }
    function render() {
        container.replaceChildren();
        entries.forEach((entry, i) => {
            const row = element('div');
            row.draggable = true;
            row.tabIndex = 0;
            row.ondragstart = e => {
                source = i;
                e.dataTransfer.setData('application/x-laika-order', String(i));
                e.dataTransfer.effectAllowed = 'move';
            };
            row.ondragend = () => { source = undefined; };
            row.ondragover = e => {
                if (source === undefined) return;
                e.preventDefault();
                row.classList.add('le-over');
            };
            row.ondragleave = () => row.classList.remove('le-over');
            row.ondrop = e => {
                e.preventDefault();
                if (source !== undefined) move(source, i);
                source = undefined;
                row.classList.remove('le-over');
            };
            const up = button(editor.t('Move up'), null, () => move(i, i - 1));
            const down = button(editor.t('Move down'), null, () => move(i, i + 1));
            up.disabled = i === 0;
            down.disabled = i === entries.length - 1;
            up.textContent = '↑';
            down.textContent = '↓';
            row.append(element('small', '', '⠿ ' + (i + 1)), element('span', '', label(entry)), up, down);
            if (remove) {
                const drop = button(editor.t('Remove from selection'), null, () => remove(entry));
                drop.textContent = '×';
                row.append(drop);
            }
            container.append(row);
        });
    }
    render();
    return render;
}
