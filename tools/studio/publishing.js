'use strict';

async function documentsStudio() {
    const box = article('Email and report designer'),
        controls = bar(box);
    const mode = field(controls, 'Document type', 'Email', ['Email', 'Report', 'Invoice']);
    const name = field(controls, 'Template path', 'mail/welcome');
    const engine = engineField(controls, 'Document engine', 'twig');
    const accent = field(controls, 'Accent color', '#3152cc', null, 'color');
    const items = [],
        layers = node('div'),
        sample = node('textarea');
    sample.setAttribute('aria-label', 'Document sample JSON');
    sample.rows = 5;
    sample.value = JSON.stringify(
        {
            name: 'Customer',
            rows: [{ description: 'Subscription', amount: 45 }],
        },
        null,
        2
    );
    const invoice = node('section'),
        standardSample = sample.value;
    box.append(layers, invoice);
    function invoiceEditor() {
        invoice.replaceChildren();
        if (mode.value !== 'Invoice') return;
        const top = bar(invoice),
            number = field(top, 'Invoice number', 'INV-001'),
            customer = field(top, 'Customer', 'Example Co'),
            tax = field(top, 'Tax %', '5');
        const body = node('div'),
            total = node('output'),
            lines = [{ description: 'Subscription', quantity: '2', price: '25.00' }];
        total.setAttribute('aria-live', 'polite');
        function calculate() {
            try {
                let subtotal = '0.00';
                const rows = lines.map((line) => {
                    if (!line.quantity || !line.price) throw Error('Enter quantity and price');
                    const amount = screenAmount(line.quantity, '*', line.price);
                    subtotal = screenAmount(subtotal, '+', amount);
                    return { ...line, amount };
                });
                const taxAmount = screenAmount(subtotal, '%', tax.value || '0'),
                    amountDue = screenAmount(subtotal, '+', taxAmount);
                sample.value = JSON.stringify(
                    {
                        number: number.value,
                        customer: customer.value,
                        rows,
                        subtotal,
                        tax: taxAmount,
                        total: amountDue,
                    },
                    null,
                    2
                );
                total.textContent = 'Subtotal ' + subtotal + ' · Tax ' + taxAmount + ' · Total ' + amountDue;
            } catch (e) {
                sample.value = '';
                total.textContent = e.message;
            }
        }
        function refresh() {
            body.replaceChildren();
            for (const line of lines) {
                const row = bar(body);
                for (const [key, label] of Object.entries({
                    description: 'Description',
                    quantity: 'Quantity',
                    price: 'Unit price',
                })) {
                    const input = field(row, label, line[key]);
                    input.oninput = () => {
                        line[key] = input.value;
                        calculate();
                    };
                }
                row.append(
                    button('Remove line', () => {
                        lines.splice(lines.indexOf(line), 1);
                        refresh();
                    })
                );
            }
            calculate();
        }
        top.oninput = calculate;
        invoice.append(
            body,
            button('Add invoice line', () => {
                if (lines.length >= 20) throw Error('Use up to 20 sample lines');
                lines.push({ description: '', quantity: '1', price: '0.00' });
                refresh();
            }),
            total
        );
        refresh();
    }
    const draw = orderedRows(layers, items, (row, b) => {
        const type = field(row, 'Content block', b.type, [
            'Title',
            'Heading',
            'Text',
            'Divider',
            'Callout',
            'Table',
            'Link',
        ]);
        const content = field(row, 'Text or table columns', b.text);
        type.onchange = () => {
            b.type = type.value;
            b.text = defaultBlocks[b.type];
            draw();
        };
        content.oninput = () => (b.text = content.value);
        if (b.type === 'Link') {
            const link = field(row, 'Local link', b.url || '/');
            b.url = link.value;
            link.oninput = () => (b.url = link.value);
        }
    });
    mode.onchange = () => {
        sample.value = standardSample;
        invoiceEditor();
        if (mode.value === 'Invoice') {
            name.value = 'reports/invoice';
            items.splice(
                0,
                items.length,
                { type: 'Title', text: 'Invoice {{number}}' },
                { type: 'Text', text: 'Bill to {{customer}}' },
                { type: 'Table', text: 'description, quantity, price, amount' },
                { type: 'Text', text: 'Subtotal {{subtotal}} · Tax {{tax}}' },
                { type: 'Callout', text: 'Total due {{total}}' }
            );
            draw();
            return;
        }
        const mail = mode.value === 'Email';
        name.value = mail ? 'mail/welcome' : 'reports/summary';
        items.splice(
            0,
            items.length,
            { type: 'Title', text: mail ? 'Welcome {{name}}' : 'Summary' },
            mail
                ? { type: 'Text', text: 'Thanks for joining us.' }
                : { type: 'Table', text: 'description, amount' }
        );
        draw();
    };
    mode.onchange();
    const design = () => ({
        blocks: items,
        accent: accent.value,
        width: mode.value === 'Email' ? 640 : 960,
        density: 'Compact',
    });
    const actions = bar(
        box,
        button('Add content', () => {
            items.push(designBlock('Text'));
            draw();
        })
    );
    recoveryDraft(
        box,
        'documents',
        () => ({ mode: mode.value, name: name.value, engine: engine.value, accent: accent.value, items }),
        (saved) => {
            mode.value = saved.mode;
            invoiceEditor();
            name.value = saved.name;
            engine.value = saved.engine;
            accent.value = saved.accent;
            items.splice(0, items.length, ...saved.items);
            draw();
            return preview();
        }
    );
    const inputs = article('Sample data');
    inputs.append(
        node(
            'p',
            'Use {{name}} for a value or a comma-separated list of columns for tables. Preview and export use up to 20 sample rows. Saved views use runtime data.'
        ),
        sample
    );
    const out = article('Document preview');
    const preview = async () => {
        const { html } = await api('renderDesign', {
            design: design(),
            sample: JSON.parse(sample.value),
        });
        const surface = node('div');
        surface.attachShadow({ mode: 'open' }).innerHTML = html;
        out.replaceChildren(surface);
        return html;
    };
    actions.append(
        button('Preview document', preview),
        button('Export sample HTML', async () => {
            const html = await preview();
            download(
                'document.html',
                new Blob(['<!doctype html><meta charset="utf-8">' + html], {
                    type: 'text/html',
                })
            );
        }),
        button('Download server PDF', async () => {
            const { pdf } = await api('documentPdf', { design: design(), sample: JSON.parse(sample.value) });
            download(
                'document.pdf',
                new Blob([Uint8Array.from(atob(pdf), (c) => c.charCodeAt(0))], { type: 'application/pdf' })
            );
        }),
        button('Print or save PDF', async () => {
            await preview();
            out.classList.add('printDocument');
            try {
                window.print();
            } finally {
                out.classList.remove('printDocument');
            }
        }),
        button('Review project template', () =>
            generate({
                module: '@templates',
                kind: 'design',
                engine: engine.value,
                name: name.value,
                design: design(),
                revision: '',
            })
        )
    );
    const scope = 'analytics.board';
    const latest = (await api('sharedDrafts', { scope })).items[0];
    if (latest) {
        const { data } = await api('sharedDrafts', { scope, id: latest.id });
        for (const widget of data.widgets)
            inputs.append(
                button('Load sample · ' + widget.title, async () => {
                    const { rows, labels } = await api('dataView', {
                        plan: widget.plan,
                    });
                    const keys = labels.map((k) => k.replaceAll('.', '_'));
                    sample.value = JSON.stringify(
                        {
                            rows: rows
                                .slice(0, 20)
                                .map((row) =>
                                    Object.fromEntries(labels.map((key, i) => [keys[i], row[key]]))
                                ),
                        },
                        null,
                        2
                    );
                    items.push({
                        type: 'Table',
                        text: keys.slice(0, 12).join(', '),
                    });
                    draw();
                    await preview();
                })
            );
    }
    await preview();
}

function operationsStudio() {
    const box = article('Queue and schedule monitor'),
        out = node('div');
    let loading = false;
    const refresh = async () => {
        if (loading) return;
        loading = true;
        try {
            const results = await Promise.all(
                ['queue:status', 'schedule:list'].map((command) => api('command', { command }))
            );
            out.replaceChildren(node('p', 'Checked ' + new Date().toLocaleTimeString()));
            results.forEach((r) => out.append(node('pre', r.output)));
        } finally {
            loading = false;
        }
    };
    const line = bar(
        box,
        button('Check jobs', refresh),
        button('Failed jobs and retries', () => tool('Workflow runs'))
    );
    box.append(out);
    const auto = field(line, 'Monitor every 30 seconds', false, null, 'checkbox');
    let timer;
    auto.onchange = () => {
        clearInterval(timer);
        if (auto.checked) {
            run(refresh)();
            timer = setInterval(() => (box.isConnected ? run(refresh)() : clearInterval(timer)), 30000);
        }
    };
    const profiler = article('Compare route performance'),
        row = bar(profiler);
    const path = field(row, 'Guest GET path', '/health');
    const count = field(row, 'Samples', '3', ['1', '3', '5', '10']);
    const results = node('div'),
        samples = [];
    profiler.append(
        node('p', 'Each sample dispatches a real local guest request. Choose a repeatable read-only route.'),
        results
    );
    const baselineKey = (route) => 'profile.' + project.workspace + '.' + route.split('?')[0];
    const measure = primaryButton('Profile requests', async () => {
        const route = path.value,
            n = Number(count.value);
        measure.disabled = true;
        try {
            for (let i = 0; i < n && profiler.isConnected; i++) {
                const res = await api('request', {
                    path: route,
                    method: 'GET',
                    confirm: 'request',
                    html: true,
                });
                samples.push({
                    route,
                    status: res.status,
                    ms: res.ms,
                    queries: res.queries.length,
                    sqlMs: res.queries.reduce((total, q) => total + q.ms, 0).toFixed(2),
                    peakMiB: (res.peak / 1048576).toFixed(1),
                });
            }
            const times = samples
                .filter((s) => s.route === route)
                .map((s) => s.ms)
                .sort((a, b) => a - b);
            const pct = (p) => times[Math.ceil(times.length * p) - 1];
            results.replaceChildren(
                node('h3', route + ' · median ' + pct(0.5) + ' ms · p95 ' + pct(0.95) + ' ms')
            );
            const baseline = JSON.parse(localStorage.getItem(baselineKey(route)) || 'null');
            if (baseline && !route.includes('?')) {
                results.append(
                    node(
                        'p',
                        'Baseline ' +
                            baseline.at +
                            ' · median change ' +
                            (pct(0.5) - baseline.median).toFixed(2) +
                            ' ms · p95 change ' +
                            (pct(0.95) - baseline.p95).toFixed(2) +
                            ' ms'
                    )
                );
            }
            if (!route.includes('?')) {
                results.append(
                    button('Save performance baseline', () => {
                        localStorage.setItem(
                            baselineKey(route),
                            JSON.stringify({ at: new Date().toISOString(), median: pct(0.5), p95: pct(0.95) })
                        );
                        message('Saved timing baseline on this browser.');
                    })
                );
            }
            grid(results, samples);
        } finally {
            measure.disabled = false;
        }
    });
    actionGroup(
        row,
        measure,
        button('Export measurements', () => downloadData('profile.json', samples))
    );
}

async function applicationManual() {
    await updateIndex();
    const [runtime, library] = await Promise.all([api('inspect'), api('viewLibrary')]);
    const lines = ['# Application reference', '', 'LPHP ' + project.version, ''];
    for (const [module, meta] of Object.entries(index.catalog)) {
        const id = project.ids[module];
        lines.push('## ' + id, '', meta.description || '', '', 'Directory `modules/' + module + '`', '');
        if (Object.keys(meta.dependencies).length)
            lines.push('Requires ' + Object.keys(meta.dependencies).join(', '), '');
        if (meta.files.includes('builder.json')) {
            const data = JSON.parse((await api('read', { module, file: 'builder.json' })).content);
            for (const f of data.fields || [])
                lines.push('- ' + f.name + ' · ' + f.type + (f.references ? ' → ' + f.references : ''));
            for (const rule of data.screen?.rules || [])
                lines.push('- ' + rule.event + ' → ' + rule.target + (rule.role ? ' · ' + rule.role : ''));
        }
        for (const r of runtime.routes.filter((r) => r.module === id))
            lines.push(
                '- ' +
                    r.method +
                    ' ' +
                    r.path +
                    ' · ' +
                    (r.permission || (r.auth ? 'Authenticated' : 'Check route access'))
            );
        lines.push('');
    }
    lines.push('## Template references', '');
    for (const v of library.views)
        lines.push('- ' + v.ref + (v.uses.length ? ' → ' + v.uses.join(', ') : ''));
    download('application.md', new Blob([lines.join('\n')], { type: 'text/markdown' }));
}

function responseMapper(box) {
    const card = article('Map a JSON response', box),
        sample = node('textarea');
    sample.setAttribute('aria-label', 'Sample response');
    run(async () => {
        const { names } = await api('restSource');
        if (!names.length) {
            card.append(
                node('p', 'Configure STUDIO_REST_SOURCES with named HTTPS endpoints to load live JSON.')
            );
            return;
        }
        const line = bar(card),
            source = field(line, 'REST data source', names[0], names);
        line.append(
            button('Load external JSON', async () => {
                if (!confirm('Send a GET request to the configured source ' + source.value + '?')) return;
                sample.value = JSON.stringify(
                    (await api('restSource', { source: source.value })).sample,
                    null,
                    2
                );
            })
        );
    })();
    sample.rows = 4;
    sample.value = '[{"customer":{"name":"Example"},"total":42}]';
    card.append(
        node(
            'p',
            'Paste a JSON array or an object. Map nested properties to flat field names and export the reusable adapter.'
        ),
        sample
    );
    const list = node('div'),
        fields = [],
        result = node('div');
    const draw = orderedRows(list, fields, (row, item) => {
        const from = field(row, 'Property path', item.from),
            to = field(row, 'Destination key', item.to);
        from.oninput = () => (item.from = from.value);
        to.oninput = () => (item.to = to.value);
    });
    fields.push({ from: 'customer.name', to: 'customer' });
    draw();
    card.append(list);
    const mapRows = (input, fields) =>
        (Array.isArray(input) ? input : [input]).map((row) =>
            Object.fromEntries(
                fields.map(({ from, to }) => [
                    to,
                    from.split('.').reduce((v, k) => (v != null && Object.hasOwn(v, k) ? v[k] : null), row),
                ])
            )
        );
    function verify() {
        if (
            !fields.length ||
            fields.some((f) => !/^\w+(\.\w+)*$/.test(f.from) || !/^[a-zA-Z]\w*$/.test(f.to)) ||
            new Set(fields.map((f) => f.to)).size !== fields.length
        )
            throw Error('Choose valid property paths and distinct output keys.');
        result.replaceChildren();
        grid(result, mapRows(JSON.parse(sample.value), fields), false);
    }
    bar(
        card,
        button('Add mapping', () => {
            fields.push({ from: '', to: '' });
            draw();
        }),
        button('Preview mapping', verify),
        button('Export JS adapter', () => {
            verify();
            download(
                'map-response.mjs',
                new Blob([
                    'const mapRows = ' +
                        mapRows.toString() +
                        ';\nexport default input => mapRows(input,' +
                        JSON.stringify(fields) +
                        ');\n',
                ])
            );
        })
    );
    card.append(result);
}
