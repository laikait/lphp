'use strict';

function studioLines(input, columns) {
    const parent = input.parentElement;
    const list = document.createElement('div');
    const add = document.createElement('button');
    add.type = 'button';
    add.textContent = 'Add row';
    const rows = input.value ? JSON.parse(input.value) : [];
    if (!Array.isArray(rows)) return;
    const sync = () => {
        input.value = rows.length ? JSON.stringify(rows) : '';
        input.dispatchEvent(new Event('input', { bubbles: true }));
    };
    function render() {
        list.replaceChildren();
        rows.forEach((row, i) => {
            const line = document.createElement('div');
            for (const key of columns) {
                const cell = document.createElement('input');
                cell.value = row[key] ?? '';
                cell.placeholder = key;
                cell.maxLength = 1000;
                cell.setAttribute('aria-label', key + ' ' + (i + 1));
                cell.oninput = () => {
                    row[key] = cell.value;
                    sync();
                };
                line.append(cell);
            }
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = 'Remove row';
            remove.onclick = () => {
                rows.splice(i, 1);
                render();
                sync();
            };
            line.append(remove);
            list.append(line);
        });
        add.disabled = rows.length >= 100;
    }
    add.onclick = () => {
        rows.push(Object.fromEntries(columns.map((k) => [k, ''])));
        render();
        sync();
    };
    input.type = 'hidden';
    parent.append(list, add);
    render();
}
function studioChoices(input, parent, values) {
    const sync = () => {
        for (const option of input.options) {
            if (!option.value) continue;
            option.hidden = option.disabled = values[option.value] !== parent.value;
            if (option.selected && option.disabled) input.value = '';
        }
    };
    parent.addEventListener('change', sync);
    sync();
}
for (const form of document.querySelectorAll('form[data-options]')) {
    for (const [name, config] of Object.entries(JSON.parse(form.dataset.options))) {
        const input = form.elements.namedItem(name);
        if (!input) continue;
        if (config.columns) studioLines(input, config.columns);
        if (config.parent) studioChoices(input, form.elements.namedItem(config.parent), config.values);
    }
}
