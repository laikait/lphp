'use strict';

function parseRecords(text) {
    if (text.trimStart().startsWith('<')) {
        const doc = new DOMParser().parseFromString(text, 'application/xml');
        if (doc.querySelector('parsererror') || doc.doctype)
            throw Error('Use Excel XML Spreadsheet 2003 without a document type.');
        return Array.from(doc.getElementsByTagNameNS('*', 'Row'), (row) =>
            Array.from(row.getElementsByTagNameNS('*', 'Cell'), (cell) => cell.textContent)
        );
    }
    const rows = [];
    let row = [],
        value = '',
        quoted = false;
    for (let i = 0; i < text.length; i++) {
        const c = text[i];
        if (c === '"') {
            if (quoted && text[i + 1] === '"') {
                value += '"';
                i++;
            } else quoted = !quoted;
        } else if (!quoted && c === ',') {
            row.push(value);
            value = '';
        } else if (!quoted && c === '\n') {
            row.push(value.replace(/\r$/, ''));
            rows.push(row);
            row = [];
            value = '';
        } else value += c;
    }
    if (quoted) throw Error('Unclosed CSV quote.');
    if (row.length || value) rows.push([...row, value]);
    return rows;
}
function setupTable(tools) {
    const table = tools.nextElementSibling.querySelector('table');
    if (!table) return;
    const status = document.createElement('output');
    status.setAttribute('aria-live', 'polite');
    tools.style.cssText = 'display:flex;gap:10px;align-items:center;flex-wrap:wrap';
    tools.append(status);
    const { url, token, methods } = tools.dataset;
    const headers = ['id', ...Array.from(table.querySelectorAll('th[data-key]'), (c) => c.dataset.key)];
    const rows = [...table.tBodies[0].rows].map((row) => ({
        row,
        values: [
            row.cells[0].textContent,
            ...Array.from(row.querySelectorAll('td[data-cell]'), (c) => c.dataset.cell),
        ],
    }));
    const action = (label, fn, parent = tools) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = label;
        b.onclick = async () => {
            b.disabled = true;
            try {
                await fn();
            } catch (e) {
                status.textContent = e.message;
            } finally {
                b.disabled = false;
            }
        };
        parent.append(b);
    };
    const selected = () => rows.filter((r) => r.check.checked);
    const all = document.createElement('input');
    all.type = 'checkbox';
    all.setAttribute('aria-label', 'Select page');
    table.tHead.rows[0].insertCell(0).append(all);
    all.onchange = () => rows.forEach((r) => (r.check.checked = all.checked));
    for (const item of rows) {
        const check = document.createElement('input');
        check.type = 'checkbox';
        check.setAttribute('aria-label', 'Select record ' + item.values[0]);
        item.check = check;
        const cell = item.row.insertCell(0);
        cell.append(check);
        const form = Array.from(document.querySelectorAll('form[data-record]')).find(
            (f) =>
                new URL(f.action).searchParams.get('id') === item.values[0] &&
                new URL(f.action).pathname === url
        );
        if (form && methods.includes('put')) {
            const details = form.closest('details');
            action(
                'Edit here',
                () => {
                    if (item.editor) {
                        item.editor.hidden = !item.editor.hidden;
                        return;
                    }
                    item.editor = item.row.parentElement.insertRow(item.row.sectionRowIndex + 1);
                    const content = item.editor.insertCell();
                    content.colSpan = headers.length + 1;
                    content.append(details);
                    details.open = true;
                },
                cell
            );
        }
    }
    const download = (xml) => {
        const data = [headers, ...(selected().length ? selected() : rows).map((r) => r.values)];
        const escape = (s) => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
        const quote = (s) => '"' + (/^[\s]*[=+@-]/.test(s) ? "'" : '') + s.replaceAll('"', '""') + '"';
        const ns = 'urn:schemas-microsoft-com:office:spreadsheet';
        const text = xml
            ? '<?xml version="1.0"?><Workbook xmlns="' +
              ns +
              '" xmlns:ss="' +
              ns +
              '"><Worksheet ss:Name="Records"><Table>' +
              data
                  .map(
                      (r) =>
                          '<Row>' +
                          r
                              .map((v) => '<Cell><Data ss:Type="String">' + escape(v) + '</Data></Cell>')
                              .join('') +
                          '</Row>'
                  )
                  .join('') +
              '</Table></Worksheet></Workbook>'
            : '\ufeff' + data.map((r) => r.map(quote).join(',')).join('\r\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([text], { type: xml ? 'application/xml' : 'text/csv' }));
        a.download = 'records.' + (xml ? 'xml' : 'csv');
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 5000);
    };
    if (tools.hasAttribute('data-reports')) {
        for (const type of ['xlsx', 'pdf'])
            action('Export ' + type.toUpperCase(), () => {
                const target = new URL(url, location.href);
                target.search = location.search;
                target.searchParams.set('_download', type);
                target.searchParams.set(
                    '_selected',
                    selected()
                        .map((r) => r.values[0])
                        .join(',')
                );
                location.assign(target);
            });
    }
    action('Export CSV', () => download(false));
    action('Export Excel XML', () => download(true));
    const key = 'recordFilters:' + url;
    action('Save filter', () => {
        localStorage.setItem(key, location.search);
        status.textContent = 'Filter saved in this browser.';
    });
    action('Load filter', () => {
        const query = localStorage.getItem(key);
        if (query === null) throw Error('Save a filter first.');
        location.search = query;
    });
    async function send(path, fields) {
        const res = await fetch(path, {
            method: 'POST',
            headers: { Accept: 'application/json' },
            body: new URLSearchParams({ ...fields, _token: token }),
        });
        const result = await res.json();
        if (!res.ok || !result.id) throw Error(result.error || 'Record request failed.');
    }
    const batch = async (items, description, save) => {
        if (!items.length || items.length > 100) throw Error('Choose 1 to 100 records.');
        if (!confirm(description + ' ' + items.length + ' records? Each successful request is permanent.'))
            return;
        let done = 0;
        for (const item of items) {
            try {
                await save(item);
            } catch (error) {
                throw Error(done + ' saved. Stopped at record ' + (done + 1) + ' · ' + error.message);
            }
            status.textContent = ++done + ' completed';
        }
        location.reload();
    };
    if (methods.includes('delete'))
        action('Delete selected', () =>
            batch(selected(), 'Delete', (r) => send(url + '?id=' + r.values[0], { _method: 'DELETE' }))
        );
    if (methods.includes('post')) {
        const input = document.createElement('input');
        input.type = 'file';
        input.accept = tools.hasAttribute('data-reports') ? '.csv,.xml,.xlsx' : '.csv,.xml';
        input.setAttribute('aria-label', 'Import spreadsheet');
        tools.append(input);
        action('Import as new', async () => {
            const file = input.files[0];
            if (!file || file.size > 1000000) throw Error('Choose a supported spreadsheet up to 1 MB.');
            let parsed;
            if (/\.xlsx$/i.test(file.name)) {
                if (!tools.hasAttribute('data-reports')) throw Error('Enable native XLSX first.');
                const body = new FormData();
                body.append('_token', token);
                body.append('_studio_sheet', 'preview');
                body.append('_workbook', file);
                const response = await fetch(url, {
                    method: 'POST',
                    body,
                    headers: { Accept: 'application/json' },
                });
                const data = await response.json();
                if (!response.ok) throw Error(data.error || 'Invalid workbook.');
                parsed = data.rows;
            } else parsed = parseRecords(await file.text());
            const [keys, ...records] = parsed;
            if (
                !keys?.length ||
                new Set(keys).size !== keys.length ||
                keys.some((k) => !headers.includes(k)) ||
                records.some((r) => r.length !== keys.length)
            )
                throw Error('Match the exported header and column count.');
            await batch(records, 'Create', (row) =>
                send(
                    url,
                    Object.fromEntries(keys.map((key, i) => [key, row[i]]).filter(([key]) => key !== 'id'))
                )
            );
        });
    }
}
for (const toolbar of document.querySelectorAll('[data-table-tools]')) setupTable(toolbar);
