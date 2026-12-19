'use strict';

function starterFields(preset) {
    const fields = screenStarters[preset].map(([label, kind, options], i) =>
        screenField(label, kind, options, !i)
    );
    if (preset === 'Quotations') {
        fields.forEach((f, i) => (f.section = i < 3 ? 'Customer' : i === 3 ? 'Item details' : 'Pricing'));
        Object.assign(fields[2], { dependsOn: 'region', choiceParents: ['North', 'South'] });
        Object.assign(fields[4], { required: true, nullable: false, minimum: '0' });
        Object.assign(fields[5], { required: true, nullable: false, minimum: '1' });
        fields[6].formula = { left: 'unit_price', op: '*', right: 'quantity' };
    }
    if (preset === 'Orders') {
        Object.assign(fields[3], {
            formula: { left: 'unit_price', op: '*', right: 'quantity' },
            editable: false,
            nullable: true,
        });
        fields[4].default = 'Draft';
    }
    return fields;
}
function approvalChain(names) {
    const roles = names
        .split(',')
        .map((v) => v.trim())
        .filter(Boolean);
    if (!roles.length || roles.length > 8 || new Set(roles).size !== roles.length)
        throw Error('Enter one to eight distinct roles separated by commas.');
    const states = roles.map((_, i) => 'Pending ' + (i + 1));
    const field = {
        ...screenField('Approval', 'Choice', [...states, 'Approved', 'Rejected'].join(',')),
        editable: false,
        default: states[0],
        nullable: false,
    };
    const rules = roles.flatMap((role, i) =>
        ['Approve', 'Reject'].map((label) => ({
            event: 'button',
            approval: true,
            role,
            label: label + ' · ' + role,
            when: 'approval',
            equals: states[i],
            target: 'approval',
            value: label === 'Approve' ? states[i + 1] || 'Approved' : 'Rejected',
        }))
    );
    return { field, rules };
}
function applicationBuilder(definition) {
    const box = article('Build a module group');
    box.append(
        node(
            'p',
            'Create a new application group with one review. Dependencies control load order. Choose the same group path in config/modules.php or enable recursive module discovery.'
        )
    );
    const row = bar(box),
        group = field(row, 'Application folder', 'Commerce'),
        engine = engineField(row, 'Application views', 'twig');
    const wizard = builderPanel(
        box,
        'Application wizard',
        'Application builder',
        'Choose a folder and template engine above. Generate editable CRUD screens, editor and reader roles, reports and an overview.'
    );
    const selection = bar(wizard);
    const presets = Object.keys(screenStarters).filter((k) => k !== 'Blank');
    const primary = field(selection, 'Primary screen', 'Contacts', presets);
    const primaryName = field(selection, 'Primary module', 'Customers');
    const secondary = field(selection, 'Related screen', 'Orders', presets);
    const secondaryName = field(selection, 'Related module', 'Orders');
    const mapping = bar(wizard);
    const local = field(mapping, 'Replace related field', '', []);
    const remote = field(mapping, 'Display primary field', '', []);
    function wizardFields() {
        for (const [select, preset] of [
            [local, secondary],
            [remote, primary],
        ]) {
            const fields = starterFields(preset.value).filter((f) =>
                select === local
                    ? ['text', 'email'].includes(f.widget)
                    : f.list && ['string', 'integer', 'decimal'].includes(f.type)
            );
            select.replaceChildren(...fields.map((f) => new Option(f.name, f.name)));
        }
    }
    primary.onchange = secondary.onchange = wizardFields;
    wizardFields();
    wizard.append(
        button('Build linked screens', () => {
            const first = primaryName.value.trim(),
                second = secondaryName.value.trim(),
                folder = group.value.trim();
            if (
                !/^[A-Za-z][A-Za-z0-9]*(\/[A-Za-z][A-Za-z0-9]*)*$/.test(folder) ||
                ![first, second].every((k) => /^[A-Za-z][A-Za-z0-9]*$/.test(k)) ||
                first.toLowerCase() === second.toLowerCase() ||
                !local.value ||
                !remote.value
            )
                throw Error('Check folder, distinct module names and both link fields.');
            if (!confirm('Replace the current group draft with these linked screens?')) return;
            populate(
                folder,
                [
                    { type: primary.value, label: first },
                    {
                        type: secondary.value,
                        label: second,
                        requires: first,
                        linkField: local.value,
                        column: first.toLowerCase() + '_id',
                        display: remote.value,
                    },
                ],
                {
                    roles: true,
                    reports: true,
                    overviewRole: (folder.replaceAll('/', '_') + '_' + first).toLowerCase() + '.editor',
                }
            );
            mapPanel.open = true;
            describeGroup();
            group.dispatchEvent(new Event('input', { bubbles: true }));
        })
    );
    const settings = bar(box);
    const roles = field(settings, 'Create editor and reader roles', false, null, 'checkbox');
    const reports = field(settings, 'Include reports and exports', false, null, 'checkbox');
    const overview = field(settings, 'Overview access role');
    overview.placeholder = 'Leave empty to skip navigation';
    const options = () => ({
        roles: roles.checked,
        reports: reports.checked,
        overviewRole: overview.value.trim(),
    });
    const permissions = node('p');
    box.append(permissions);
    let suggestedRole = '';
    function describe() {
        const prefix = group.value.trim().replaceAll('/', '_').toLowerCase();
        const first = items.length ? prefix + '_' + items[0].name.value.toLowerCase() + '.editor' : '';
        if (suggestedRole && overview.value === suggestedRole) overview.value = first;
        suggestedRole = first;
        const summaries = items.map((m) => {
            const table = prefix + '_' + m.name.value.toLowerCase();
            return table + '.editor / ' + table + '.reader';
        });
        permissions.textContent =
            (roles.checked
                ? 'Assign roles in your application. ' + summaries.join(' · ')
                : 'Assign record capabilities in your application.') +
            (overview.value.trim()
                ? ' · /' + prefix.replaceAll('_', '-') + '/overview requires ' + overview.value.trim()
                : '');
    }
    settings.oninput = group.oninput = describe;
    const list = node('div');
    box.append(list);
    const items = [];
    function add(preset, name) {
        const card = article('Module ' + (items.length + 1), list),
            line = bar(card);
        const item = {
            name: field(line, 'Module name', name),
            preset: field(
                line,
                'Screen starter',
                preset,
                Object.keys(screenStarters).filter((k) => k !== 'Blank')
            ),
            requires: field(line, 'Requires earlier module', '', []),
            roles: field(line, 'Approval roles in order'),
        };
        const extra = node('details');
        extra.append(node('summary', 'Custom fields'));
        card.append(extra);
        item.extras = node('input');
        item.extras.type = 'hidden';
        item.extras.value = '[]';
        const custom = node('div');
        extra.append(custom, item.extras);
        function redraw() {
            const entries = JSON.parse(item.extras.value);
            custom.replaceChildren();
            const sync = () => {
                item.extras.value = JSON.stringify(entries);
                item.extras.dispatchEvent(new Event('input', { bubbles: true }));
            };
            for (const entry of entries) {
                const line = bar(custom),
                    label = field(line, 'Field label', entry.label),
                    kind = field(line, 'Field type', entry.kind, [
                        'Short text',
                        'Email',
                        'Website',
                        'Paragraph',
                        'Whole number',
                        'Amount',
                        'Date',
                        'Checkbox',
                        'Switch',
                    ]),
                    required = field(line, 'Required', entry.required, null, 'checkbox');
                line.oninput = () => {
                    Object.assign(entry, {
                        label: label.value,
                        kind: kind.value,
                        required: required.checked,
                    });
                    sync();
                };
                line.append(
                    button('Remove field', () => {
                        entries.splice(entries.indexOf(entry), 1);
                        sync();
                        redraw();
                    })
                );
            }
            custom.append(
                button('Add custom field', () => {
                    entries.push({ label: '', kind: 'Short text', required: false });
                    sync();
                    redraw();
                })
            );
        }
        item.extras.onchange = redraw;
        redraw();
        const relation = bar(card);
        item.linkField = field(relation, 'Replace text with related record', '', []);
        item.display = field(relation, 'Related display column', '', []);
        item.column = field(relation, 'Foreign key name');
        item.requires.onchange = () => {
            item.linkField.value = '';
            refreshOptions();
        };
        item.linkField.onchange = () => {
            item.column.value = item.linkField.value.replace(/_number$/, '') + '_id';
            refreshOptions();
        };
        items.push(item);
        const detail = node('p');
        card.append(detail);
        const show = () =>
            (detail.textContent = starterFields(item.preset.value)
                .map((f) => f.label)
                .join(' · '));
        item.preset.onchange = () => {
            item.name.value = item.preset.value.replace(/ tickets/, 'Tickets');
            show();
            item.name.oninput();
        };
        item.name.oninput = () => {
            for (const m of items) {
                const option = m.requires.options[items.indexOf(item) + 1];
                if (option) option.value = item.name.value;
            }
            refreshOptions();
        };
        line.append(
            dangerButton('Remove module', () => {
                items.splice(items.indexOf(item), 1);
                card.remove();
                refreshOptions();
            })
        );
        refreshOptions();
        show();
    }
    function refreshOptions() {
        items.forEach((m, i) => {
            const previous = m.requires.value;
            m.requires.replaceChildren(
                new Option('Independent', ''),
                ...items.slice(0, i).map((n) => new Option(n.name.value, n.name.value))
            );
            m.requires.value = previous;
            m.requires.selectedIndex = Math.max(0, m.requires.selectedIndex);
            const parent = items[m.requires.selectedIndex - 1];
            const replace = (input, names, empty) => {
                const selected = input.value;
                input.replaceChildren(
                    ...(empty ? [new Option(empty, '')] : []),
                    ...names.map((n) => new Option(n, n))
                );
                if (names.includes(selected)) input.value = selected;
            };
            replace(
                m.linkField,
                starterFields(m.preset.value)
                    .filter((f) => ['text', 'email'].includes(f.widget))
                    .map((f) => f.name),
                'Dependency only'
            );
            if (!parent) m.linkField.value = '';
            if (!m.linkField.value) m.column.value = '';
            m.linkField.parentElement.parentElement.hidden = !parent;
            const available = parent
                ? starterFields(parent.preset.value)
                      .filter(
                          (f) =>
                              f.name !== parent.linkField.value &&
                              f.list &&
                              ['string', 'integer', 'decimal'].includes(f.type)
                      )
                      .map((f) => f.name)
                : [];
            replace(m.display, available);
            m.display.parentElement.hidden = m.column.parentElement.hidden = !m.linkField.value;
        });
        describe();
        if (mapPanel.open) describeGroup();
    }
    function populate(title, members, settings = {}) {
        suggestedRole = '';
        group.value = title;
        roles.checked = !!settings.roles;
        reports.checked = !!settings.reports;
        overview.value = settings.overviewRole || '';
        items.length = 0;
        list.replaceChildren();
        for (const m of members) {
            add(m.type || m.preset, m.label || m.name);
            const current = items.at(-1);
            current.extras.value = m.extras || '[]';
            current.extras.onchange();
            current.roles.value = m.roles || '';
            current.requires.value = m.requires || '';
            refreshOptions();
            current.linkField.value = m.linkField || '';
            current.column.value = m.column || '';
            refreshOptions();
            if (m.display) current.display.value = m.display;
        }
        if (mapPanel.open) describeGroup();
    }
    const restore = (saved) => {
        engine.value = saved.engine;
        populate(saved.group, saved.members || saved.items, saved);
    };
    const mapPanel = builderPanel(
        box,
        'Application map',
        'Dependencies',
        'Follow a dependency to its module. Each card opens the corresponding editor.'
    );
    const map = node('div');
    map.className = 'builderTiles';
    mapPanel.append(map);
    const mapStatus = builderNotice(mapPanel);
    function describeGroup() {
        map.replaceChildren();
        const names = new Set();
        const issues = [];
        for (const [i, m] of items.entries()) {
            const name = m.name.value.trim();
            if (!name || names.has(name.toLowerCase())) issues.push('Check module ' + (i + 1) + ' name');
            names.add(name.toLowerCase());
            if (m.linkField.value && (!m.column.value.trim() || !m.display.value))
                issues.push('Complete the link in ' + name);
            const card = button(name || 'Unnamed module', () => {
                m.name.focus();
                m.name.scrollIntoView({ block: 'center' });
            });
            const edge = m.requires.value
                ? m.linkField.value
                    ? (m.column.value || 'Choose a key') + ' → ' + m.requires.value + '.' + m.display.value
                    : 'Requires ' + m.requires.value
                : 'Independent';
            card.append(
                node('small', edge),
                node('small', m.preset.value + (m.roles.value ? ' · Approval enabled' : ''))
            );
            map.append(card);
        }
        const links = items.filter((m) => m.linkField.value).length;
        mapStatus.textContent = issues.length
            ? issues.join(' · ')
            : items.length + ' modules · ' + links + (links === 1 ? ' record link' : ' record links');
    }
    mapPanel.ontoggle = describeGroup;
    list.addEventListener('input', () => queueMicrotask(describeGroup));
    list.addEventListener('change', () => queueMicrotask(describeGroup));
    row.append(
        button('Service desk starter', () => {
            if (!confirm('Replace the application draft with Clients, Tickets and Appointments?')) return;
            populate(
                'ServiceDesk',
                [
                    { type: 'Contacts', label: 'Clients' },
                    {
                        type: 'Support tickets',
                        label: 'Tickets',
                        requires: 'Clients',
                        linkField: 'customer_email',
                        column: 'client_id',
                        display: 'email',
                    },
                    {
                        type: 'Appointments',
                        label: 'Appointments',
                        requires: 'Clients',
                        linkField: 'customer',
                        column: 'client_id',
                        display: 'full_name',
                    },
                ],
                { roles: true, reports: true, overviewRole: 'servicedesk_clients.editor' }
            );
            mapPanel.open = true;
            describeGroup();
        })
    );
    if (definition) populate(definition.title, definition.items, definition);
    else
        populate('Commerce', [
            { type: 'Contacts', label: 'Contacts' },
            { type: 'Orders', label: 'Orders', requires: 'Contacts' },
        ]);
    row.append(
        button('Billing starter', () => {
            if (!confirm('Replace the draft with Customers, Invoices and Payments?')) return;
            populate(
                'Billing',
                [
                    { type: 'Contacts', label: 'Customers' },
                    {
                        type: 'Invoices',
                        label: 'Invoices',
                        requires: 'Customers',
                        linkField: 'customer',
                        column: 'customer_id',
                        display: 'full_name',
                    },
                    {
                        type: 'Payments',
                        label: 'Payments',
                        requires: 'Invoices',
                        linkField: 'invoice_number',
                        column: 'invoice_id',
                        display: 'invoice_number',
                    },
                ],
                { roles: true, reports: true, overviewRole: 'billing_customers.editor' }
            );
        })
    );
    box.append(
        node(
            'p',
            'A related record adds a required foreign key. Users need read access to the parent. The billing starter records payments without charging customers.'
        )
    );
    blueprintLibrary(box, group, engine, items, options, restore);
    recoveryDraft(
        box,
        'application',
        () => ({
            ...options(),
            group: group.value,
            engine: engine.value,
            items: items.map((m) => Object.fromEntries(Object.entries(m).map(([k, v]) => [k, v.value]))),
        }),
        restore
    );
    function specification() {
        const members = items.map((m) => {
            const fields = starterFields(m.preset.value),
                rules = [];
            for (const entry of JSON.parse(m.extras.value)) {
                const f = screenField(entry.label.trim(), entry.kind, '', entry.required);
                if (!f.name || fields.some((column) => column.name === f.name))
                    throw Error('Give each field a unique name.');
                fields.push(f);
            }
            if (m.roles.value.trim()) {
                const chain = approvalChain(m.roles.value);
                fields.push(chain.field);
                rules.push(...chain.rules);
            }
            const link =
                m.requires.value && m.linkField.value
                    ? {
                          field: m.linkField.value,
                          display: m.display.value,
                          column: m.column.value.trim(),
                      }
                    : null;
            return { name: m.name.value, fields, rules, requires: m.requires.value, link };
        });
        return { group: group.value.trim(), engine: engine.value, members, ...options() };
    }
    const sandbox = node('section');
    bar(
        box,
        button('Add module', () => add('Inventory', 'Inventory')),
        button('Test application', () => applicationSandbox(sandbox, specification())),
        button('Export specification', () =>
            download(
                'application.json',
                new Blob([JSON.stringify(specification(), null, 2)], { type: 'application/json' })
            )
        ),
        primaryButton('Review application', async () => {
            const spec = specification(),
                { archive } = await api('assemble', spec);
            await reviewGroup(spec.group, archive);
        })
    );
    box.append(sandbox);
}
async function batchBuilder() {
    const box = article('Scheduled transitions');
    box.append(
        node(
            'p',
            'Each UTC run loops through matching records in ID order, changes their state and fires a hook per update. It writes directly to the table. Choose an editable choice field. Configure a scheduler and queue worker.'
        )
    );
    const { screens } = await api('viewLibrary');
    if (!screens.length) {
        box.append(node('p', 'Create a records screen first.'));
        return;
    }
    const row = bar(box),
        module = field(row, 'Records screen', screens[0], screens),
        column = field(row, 'State field', '', []),
        from = field(row, 'From state', '', []),
        to = field(row, 'To state', '', []);
    const job = field(row, 'Batch class', 'AdvanceBatch'),
        cron = field(row, 'UTC schedule', '0 6 * * *'),
        limit = field(row, 'Records per run', 50, null, 'number');
    const conditions = builderPanel(
        box,
        'Batch conditions',
        'Scheduled workflows',
        'All groups must match. Within a group any comparison may match. Updates run in one transaction. Hooks run afterward.'
    );
    const retry = field(conditions, 'Retry transient transaction failures twice', false, null, 'checkbox');
    let groups = [],
        columns = [];
    const rules = node('div');
    conditions.append(rules);
    function drawGroups() {
        rules.replaceChildren();
        groups.forEach((tests, i) => {
            const card = article('Match any · ' + (i + 1), rules);
            tests.forEach((test, j) => {
                const row = bar(card);
                for (const [n, label, options] of [
                    [0, 'Compare field', columns],
                    [1, 'Comparison', ['=', '!=', '<', '>', '<=', '>=']],
                    [2, 'Compare value'],
                ]) {
                    const control = field(row, label, test[n], options);
                    control.oninput = () => (test[n] = control.value);
                }
                row.append(
                    button('Remove condition', () => {
                        tests.splice(j, 1);
                        if (!tests.length) groups.splice(i, 1);
                        drawGroups();
                    })
                );
            });
            if (tests.length < 8)
                card.append(
                    button('Add alternative', () => {
                        tests.push([columns[0], '=', '']);
                        drawGroups();
                    })
                );
        });
    }
    conditions.append(
        button('Add condition group', () => {
            if (!columns.length || groups.length >= 8)
                throw Error('Choose a screen with readable fields and up to eight groups.');
            groups.push([[columns[0], '=', '']]);
            drawGroups();
        })
    );
    const review = primaryButton('Review scheduled job', () =>
        generate({
            kind: 'scheduleBatch',
            groups,
            retry: retry.checked,
            module: module.value,
            column: column.value,
            from: from.value,
            to: to.value,
            job: job.value,
            cron: cron.value,
            limit: limit.value,
        })
    );
    box.append(review);
    module.onchange = run(async () => {
        review.disabled = true;
        const name = module.value;
        const config = JSON.parse((await api('read', { module: name, file: 'builder.json' })).content);
        if (name !== module.value) return;
        columns = config.fields.filter((f) => !f.readRole).map((f) => f.name);
        groups = [];
        drawGroups();
        const choices = config.fields.filter(
            (f) => ['select', 'radio'].includes(f.widget) && f.editable !== false && !f.writeRole
        );
        column.replaceChildren(...choices.map((f) => new Option(f.name, f.name)));
        column.onchange = () => {
            const states =
                choices
                    .find((f) => f.name === column.value)
                    ?.choices.split(',')
                    .map((s) => s.trim()) || [];
            for (const el of [from, to]) el.replaceChildren(...states.map((s) => new Option(s, s)));
            to.selectedIndex = 1;
            review.disabled = states.length < 2;
        };
        column.onchange();
    });
    await module.onchange();
    recoveryDraft(
        box,
        'batch',
        () => [...[module, column, from, to, job, cron, limit].map((el) => el.value), groups, retry.checked],
        async (values) => {
            if (!screens.includes(values[0])) throw Error('The records screen is missing.');
            module.value = values[0];
            await module.onchange();
            groups = values[7] || [];
            retry.checked = !!values[8];
            drawGroups();
            column.value = values[1];
            column.onchange();
            [from, to, job, cron, limit].forEach((el, i) => (el.value = values[i + 2]));
        }
    );
}
function downloadData(filename, data) {
    download(filename, new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }));
}
async function analytics(boardOnly) {
    const box = article(boardOnly ? 'Live dashboard' : 'Build a data query');
    const { tables } = await api('dataView');
    const names = Object.keys(tables);
    if (!names.length) {
        box.append(node('p', 'No available tables. Connect a development database and run your migrations.'));
        return;
    }
    const scope = 'analytics.board';
    const catalog = async () => (await api('sharedDrafts', { scope })).items;
    const latest = (await catalog())[0];
    let widgets = latest ? (await api('sharedDrafts', { scope, id: latest.id })).data.widgets : [];
    let revision = latest?.id;
    const board = node('div');
    board.className = 'studioWidgets';
    const save = async () => {
        if ((await catalog())[0]?.id !== revision)
            throw Error('Dashboard changed. Reopen it to load the current copy.');
        const res = await api('sharedDrafts', { scope, label: 'Dashboard', data: { widgets } });
        revision = res.items[0].id;
    };
    const paint = async (host, plan, kind) => {
        const result = await api('dataView', { plan });
        host.replaceChildren();
        const { rows, labels } = result;
        if (kind === 'KPI') host.append(node('h2', String(rows[0]?.[labels.at(-1)] ?? '—')));
        else if (kind === 'Line') trendChart(host, rows, labels);
        else if (kind === 'Bars') {
            const values = rows.map((r) => Number(r[labels.at(-1)]));
            const max = Math.max(1, ...values.map(Math.abs));
            rows.forEach((r, i) => {
                const label = node('label', String(r[labels[0]]) + ' · ' + values[i]);
                const meter = node('meter');
                meter.max = max;
                meter.value = Math.abs(values[i]);
                label.append(meter);
                host.append(label);
            });
        } else grid(host, rows, false);
        const details = node('details');
        details.append(
            node('summary', 'Query and results'),
            node('pre', result.sql),
            button('Export rows', () => downloadData('results.json', rows))
        );
        templateMapping(
            details,
            labels.map((k) => k.replaceAll('.', '_'))
        );
        host.append(details);
    };
    let drag;
    const refresh = async () => {
        board.replaceChildren();
        if (!widgets.length) board.append(node('p', 'Pin a query to add the first widget.'));
        for (const [i, w] of widgets.entries()) {
            const card = article(w.title, board),
                body = node('div');
            card.draggable = true;
            const settings = node('details');
            settings.append(node('summary', 'Widget settings'));
            const caption = field(settings, 'Widget name', w.title),
                chart = field(settings, 'Chart type', w.kind, ['Table', 'Bars', 'KPI', 'Line']);
            const full = field(settings, 'Full row', w.full || false, null, 'checkbox');
            settings.append(
                button('Update widget', async () => {
                    w.title = caption.value;
                    w.kind = chart.value;
                    w.full = full.checked;
                    await save();
                    await refresh();
                })
            );
            card.append(settings);
            if (w.full) card.style.gridColumn = '1 / -1';
            const move = async (to) => {
                if (!widgets[to]) return;
                widgets.splice(to, 0, widgets.splice(i, 1)[0]);
                await save();
                await refresh();
            };
            card.ondragstart = (e) => {
                drag = i;
                e.dataTransfer.setData('text/plain', String(i));
            };
            card.ondragover = (e) => e.preventDefault();
            card.ondrop = run(async (e) => {
                e.preventDefault();
                if (!widgets[drag] || drag === i) return;
                widgets.splice(i, 0, widgets.splice(drag, 1)[0]);
                await save();
                await refresh();
            });
            card.ondragend = () => (drag = undefined);
            bar(
                card,
                button('Earlier', () => move(i - 1)),
                button('Later', () => move(i + 1)),
                dangerButton('Remove', async () => {
                    widgets.splice(i, 1);
                    await save();
                    await refresh();
                })
            );
            card.append(body);
            try {
                await paint(body, w.plan, w.kind);
            } catch (e) {
                body.textContent = e.message;
            }
            if (!board.isConnected) return;
        }
    };
    if (boardOnly) {
        const actions = bar(
            box,
            button('Add query', () => tool('Query builder')),
            button('Refresh widgets', refresh)
        );
        const auto = field(actions, 'Refresh every minute', false, null, 'checkbox');
        let timer;
        auto.onchange = () => {
            clearInterval(timer);
            if (auto.checked)
                timer = setInterval(() => {
                    if (!board.isConnected) return clearInterval(timer);
                    refresh();
                }, 60000);
        };
        box.append(board);
        await refresh();
        return;
    }
    const row = bar(box),
        table = field(row, 'Base table', names[0], names),
        join = field(row, 'Join table', '', ['', ...names]),
        outer = field(row, 'Left join', false, null, 'checkbox');
    const config = node('div'),
        result = node('div');
    box.append(config, result);
    let readQuery;
    const extra = node('div');
    config.before(extra);
    const draw = (saved) => {
        config.replaceChildren();
        result.replaceChildren();
        extra.replaceChildren();
        const edges = structuredClone(saved?.plan?.joins || []);
        const qualify = (t) => (tables[t] || []).map((c) => t + '.' + c);
        const a = qualify(table.value),
            b = qualify(join.value),
            all = [...a, ...b];
        const used = [table.value, join.value];
        const rebuild = () => {
            const state = readQuery();
            state.plan.joins = edges;
            draw(state);
        };
        edges.forEach((edge, i) => {
            const row = bar(extra);
            const local = field(row, 'From column', edge.left, all);
            const remote = field(row, 'To ' + edge.join, edge.right, qualify(edge.join));
            const outer = field(row, 'Keep unmatched', edge.leftJoin, null, 'checkbox');
            local.onchange = () => (edge.left = local.value);
            remote.onchange = () => (edge.right = remote.value);
            outer.onchange = () => (edge.leftJoin = outer.checked);
            row.append(
                button('Remove join chain', () => {
                    edges.splice(i);
                    rebuild();
                })
            );
            all.push(...qualify(edge.join));
            used.push(edge.join);
        });
        const remaining = names.filter((t) => !used.includes(t));
        if (join.value && edges.length < 3 && remaining.length) {
            const line = bar(extra),
                target = field(line, 'Additional table', remaining[0], remaining);
            line.append(
                button('Add join', () => {
                    edges.push({
                        join: target.value,
                        left: all[0],
                        right: qualify(target.value)[0],
                        leftJoin: false,
                    });
                    rebuild();
                })
            );
        }
        const keys = bar(config),
            left = field(keys, 'Local key', a[0], a),
            right = field(keys, 'Joined key', b[0], b);
        keys.hidden = !join.value;
        config.append(node('p', 'Choose output columns. With an aggregate, these become grouping columns.'));
        const cols = bar(config),
            selected = all.map((name) => field(cols, name, false, null, 'checkbox'));
        const calc = bar(config),
            agg = field(calc, 'Aggregate', 'COUNT', ['', 'COUNT', 'SUM', 'AVG', 'MIN', 'MAX']),
            measure = field(calc, 'Measure', all[0], all),
            operation = field(calc, 'Calculate', '', ['', '+', '-', '*', '/']),
            operand = field(calc, 'Second column', all[0], all);
        const minimum = field(calc, 'Minimum aggregate', '', null, 'number'),
            sortBy = field(calc, 'Order by', 'Value', ['Value', 'Label']);
        const filters = node('div');
        config.append(filters);
        const conditions = [];
        const filter = (savedFilter) => {
            const row = bar(filters),
                c = field(row, 'Filter column', all[0], all),
                op = field(row, 'Operator', '=', ['=', '<>', '>', '<', '>=', '<=', 'LIKE']),
                v = field(row, 'Filter value');
            if (savedFilter?.column) {
                c.value = savedFilter.column;
                op.value = savedFilter.op;
                v.value = savedFilter.value;
            }
            const read = () => ({ column: c.value, op: op.value, value: v.value });
            conditions.push(read);
            row.append(
                button('Remove filter', () => {
                    conditions.splice(conditions.indexOf(read), 1);
                    row.remove();
                })
            );
        };
        const opts = bar(config, button('Add filter', filter)),
            desc = field(opts, 'Descending', true, null, 'checkbox'),
            limit = field(opts, 'Rows', 25, null, 'number'),
            title = field(opts, 'Widget title', table.value),
            kind = field(opts, 'Presentation', 'Table', ['Table', 'KPI', 'Bars', 'Line']);
        const plan = () => ({
            table: table.value,
            join: join.value,
            joins: edges,
            minimum: minimum.value,
            sortBy: sortBy.value,
            leftJoin: outer.checked,
            left: left.value,
            right: right.value,
            columns: all.filter((_, i) => selected[i].checked),
            measure: measure.value,
            aggregate: agg.value,
            operation: operation.value,
            operand: operand.value,
            filters: conditions.map((f) => f()),
            descending: desc.checked,
            limit: limit.value,
        });
        readQuery = () => ({ plan: plan(), title: title.value, kind: kind.value });
        if (saved?.plan) {
            const p = saved.plan;
            for (const [k, el] of Object.entries({
                left,
                right,
                measure,
                operand,
                operation,
                limit,
                aggregate: agg,
            }))
                el.value = p[k] ?? '';
            minimum.value = p.minimum ?? '';
            sortBy.value = p.sortBy || 'Value';
            desc.checked = p.descending;
            selected.forEach((el, i) => (el.checked = p.columns.includes(all[i])));
            p.filters.forEach(filter);
            title.value = saved.title;
            kind.value = saved.kind;
        }
        bar(
            config,
            primaryButton('Run query', () => paint(result, plan(), kind.value)),
            button('Pin to dashboard', async () => {
                if (widgets.length >= 12) throw Error('Remove a widget before adding another.');
                const widget = { title: title.value, kind: kind.value, plan: plan() };
                await paint(result, widget.plan, widget.kind);
                widgets.push(widget);
                await save();
                await tool('Live dashboard');
            }),
            button('Download query', () => downloadData('query.json', plan()))
        );
    };
    const relations = builderPanel(
        box,
        'Join by relationship',
        'Relationships',
        'Start a new joined query from a declared database foreign key. Select columns and filters before running.'
    );
    relations.ontoggle = run(async () => {
        if (!relations.open || relations.dataset.loaded) return;
        const db = await api('database');
        for (const edge of db.relations) {
            const [a, x] = edge.from.split('.'),
                [b, y] = edge.to.split('.');
            if (a === b || !tables[a]?.includes(x) || !tables[b]?.includes(y)) continue;
            relations.append(
                button(edge.from + ' → ' + edge.to, () => {
                    table.value = a;
                    join.value = b;
                    draw({
                        title: a + ' and ' + b,
                        kind: 'Table',
                        plan: {
                            left: edge.from,
                            right: edge.to,
                            columns: [edge.from, edge.to],
                            filters: [],
                            aggregate: '',
                            limit: 25,
                        },
                    });
                    table.dispatchEvent(new Event('input', { bubbles: true }));
                })
            );
        }
        if (!relations.querySelector('button'))
            relations.append(node('p', 'No compatible foreign keys. Choose the join columns manually.'));
        relations.dataset.loaded = 'yes';
    });
    table.onchange = join.onchange = draw;
    draw();
    recoveryDraft(
        box,
        'query',
        () => readQuery(),
        (saved) => {
            if (!tables[saved.plan.table] || (saved.plan.join && !tables[saved.plan.join]))
                throw Error('The saved tables are no longer available.');
            table.value = saved.plan.table;
            join.value = saved.plan.join;
            outer.checked = saved.plan.leftJoin;
            draw(saved);
        }
    );
}
async function designShelf(host, read, current, insert, apply, library) {
    const box = node('details');
    box.append(node('summary', 'Project symbols and styles'));
    host.append(box);
    const symbols = library.views.filter((v) => ['Partial', 'Component'].includes(v.kind));
    if (symbols.length) {
        const refs = symbols.map((x) => x.ref),
            pick = field(box, 'Linked symbol', refs[0], refs);
        box.append(
            button('Insert linked component', () =>
                insert({ ...designBlock('Component'), reference: pick.value })
            )
        );
    }
    box.append(
        node(
            'p',
            'Linked components follow the source partial. Saved layers and style presets insert independent copies.'
        )
    );
    box.append(
        primaryButton('Review project palette', () => {
            const { background, ink, accent, theme, density, tokens } = read();
            return generate(
                {
                    module: '@templates',
                    kind: 'palette',
                    design: { background, ink, accent, theme, density, tokens },
                },
                () => message('Project palette saved. Link it under Page styles.')
            );
        })
    );
    const label = field(box, 'Preset title'),
        select = field(box, 'Project preset', '', []);
    const scope = 'design.shelf';
    const refresh = async () => {
        const { items } = await api('sharedDrafts', { scope });
        select.replaceChildren(...items.map((v) => new Option(v.label, v.id)));
    };
    const save = async (type) => {
        const { theme, background, ink, accent, density, width, tokens } = read();
        const value =
            type === 'Style'
                ? { theme: theme || {}, background, ink, accent, density, width, tokens }
                : current();
        if (!value || !label.value.trim()) throw Error('Name the preset and select a layer first.');
        await api('sharedDrafts', { scope, label: type + ' · ' + label.value, data: { type, value } });
        await refresh();
    };
    bar(
        box,
        button('Save layer', () => save('Layer')),
        button('Save styles', () => save('Style')),
        button('Use preset', async () => {
            if (!select.value) throw Error('Save or select a preset.');
            const { data } = await api('sharedDrafts', { scope, id: select.value });
            if (data.type === 'Style') apply(data.value);
            else insert(data.value);
        })
    );
    await refresh();
}

function testStudio(seed) {
    const box = article('Build a test scenario');
    box.append(
        node(
            'p',
            'Use a disposable application with test data. The local runner sends guest GET requests. Download a Playwright test for browser interactions, form submissions and workflow actions.'
        )
    );
    const header = bar(box),
        name = field(header, 'Scenario', 'Customer form'),
        path = field(header, 'Request path', '/health'),
        status = field(header, 'Expected status', 200, null, 'number');
    const type = field(header, 'Test type', 'API', ['API', 'Form', 'Workflow', 'Browser']);
    const list = node('div'),
        result = node('pre');
    box.append(list);
    const steps = [];
    function add(op, saved) {
        const line = bar(list);
        const operation = field(line, 'Action', op, [
            'Fill label',
            'Click button',
            'Choose option',
            'Check box',
            'See text',
            'Response contains',
        ]);
        const target = field(line, 'Label or text'),
            value = field(line, 'Input value');
        const update = () =>
            (value.parentElement.hidden = !['Fill label', 'Choose option'].includes(operation.value));
        operation.onchange = update;
        update();
        if (saved) {
            target.value = saved.target;
            value.value = saved.value;
        }
        const item = () => ({ action: operation.value, target: target.value, value: value.value });
        steps.push(item);
        line.append(
            button('Remove step', () => {
                line.remove();
                steps.splice(steps.indexOf(item), 1);
            })
        );
    }
    const reset = () => {
        list.replaceChildren();
        steps.length = 0;
        for (const op of {
            API: ['Response contains'],
            Form: ['Fill label', 'Click button', 'See text'],
            Workflow: ['Click button', 'See text'],
            Browser: ['See text'],
        }[type.value])
            add(op);
    };
    type.onchange = reset;
    reset();
    const limits = builderPanel(
        box,
        'Performance limits and suite files',
        'Test studio',
        'Limits apply to local guest checks. Leave blank to skip a limit. Suite files include paths and assertions, so review them before sharing.'
    );
    const threshold = bar(limits);
    const maxMs = field(threshold, 'Maximum duration (ms)', '', null, 'number');
    const maxQueries = field(threshold, 'Maximum SQL queries', '', null, 'number');
    maxMs.min = maxQueries.min = '0';
    maxMs.step = 'any';
    if (seed?.path) {
        name.value = 'GET ' + seed.path;
        path.value = seed.path;
        status.value = seed.status;
        maxMs.value = seed.maxMs;
        maxQueries.value = seed.maxQueries;
        limits.open = true;
        steps.length = 0;
        list.replaceChildren();
    }
    recoveryDraft(
        box,
        'test',
        () => ({
            name: name.value,
            type: type.value,
            status: status.value,
            path: path.value,
            steps: steps.map((f) => ({ ...f(), value: '' })),
        }),
        (saved) => {
            type.value = saved.type;
            name.value = saved.name;
            status.value = saved.status;
            path.value = saved.path;
            list.replaceChildren();
            steps.length = 0;
            for (const s of saved.steps) add(s.action, s);
        }
    );
    const read = () => {
        for (const field of [maxMs, maxQueries, status])
            if (!field.checkValidity()) throw Error('Check status and performance limits.');
        if (
            !Number.isInteger(Number(status.value)) ||
            Number(status.value) < 100 ||
            Number(status.value) > 599
        )
            throw Error('Choose a status from 100 to 599.');
        if (!/^\/(?!\/)[\w./?&=%+-]*$/.test(path.value)) throw Error('Use a local path starting with /.');
        const actions = steps.map((f) => f());
        if (actions.some((r) => !r.target.trim()))
            throw Error('Enter the label or expected text for each step.');
        if (type.value === 'API' && actions.some((a) => a.action !== 'Response contains'))
            throw Error('Choose a browser scenario for interactive steps.');
        return {
            name: name.value,
            path: path.value,
            status: Number(status.value),
            maxMs: maxMs.value === '' ? null : Number(maxMs.value),
            maxQueries: maxQueries.value === '' ? null : Number(maxQueries.value),
            type: type.value,
            actions,
        };
    };
    const generator = builderPanel(
        box,
        'Generate from routes and forms',
        'Test studio',
        'Inspect the registered GET routes. Guest expectations assume standard JSON access checks. Edit paths, expected status and sample values before running. Browser actions require a disposable signed-in session.'
    );
    const source = field(generator, 'Test module', project.modules[0], project.modules);
    const candidates = node('div');
    generator.append(candidates);
    const routeActions = bar(generator);
    routeActions.append(
        button('Inspect test routes', async () => {
            const owner = source.value;
            const data = await api('inspect');
            if (owner !== source.value) return;
            candidates.replaceChildren();
            const routes = data.routes.filter((r) => r.method === 'GET' && r.module === project.ids[owner]);
            if (!routes.length) candidates.append(node('p', 'No GET routes for this module.'));
            for (const route of routes) {
                const row = bar(candidates);
                const permission = Array.isArray(route.permission)
                    ? route.permission.join(', ')
                    : route.permission;
                const expected = route.auth || permission ? 401 : 200;
                row.append(
                    node('strong', route.path + ' · ' + (permission || (route.auth ? 'Signed in' : 'Guest')))
                );
                row.append(
                    button('Use guest check', () => {
                        name.value = route.name || route.path;
                        type.value = 'API';
                        path.value = route.path.replace(/\{\w+\}/g, '1');
                        status.value = expected;
                        list.replaceChildren();
                        steps.length = 0;
                        path.focus();
                    })
                );
            }
        })
    );
    source.onchange = () => candidates.replaceChildren();
    async function scaffold(workflow) {
        const doc = JSON.parse((await api('read', { module: source.value, file: 'builder.json' })).content);
        if (!doc.crud || doc.apiOnly) throw Error('Choose a visual module with a record form.');
        const actions = (doc.screen?.rules || []).filter((r) => r.event === 'button');
        if (workflow && !actions.length) throw Error('Choose a module with a workflow button.');
        const select = workflow ? actions[0] : null;
        name.value = source.value + ' · ' + (select?.label || 'Create');
        path.value = '/' + (doc.slug || doc.table.replaceAll('_', '-'));
        type.value = workflow ? 'Workflow' : 'Form';
        status.value = 200;
        list.replaceChildren();
        steps.length = 0;
        if (workflow) {
            add('Click button', { target: select.label, value: '' });
            add('See text', { target: select.value, value: '' });
        } else {
            for (const f of doc.fields) {
                if (
                    f.editable === false ||
                    f.condition ||
                    ![
                        'text',
                        'email',
                        'url',
                        'date',
                        'number',
                        'textarea',
                        'select',
                        'checkbox',
                        'toggle',
                    ].includes(f.widget)
                )
                    continue;
                const op =
                    f.widget === 'select'
                        ? 'Choose option'
                        : ['checkbox', 'toggle'].includes(f.widget)
                          ? 'Check box'
                          : 'Fill label';
                const value =
                    {
                        email: 'test@example.com',
                        url: 'https://example.com',
                        date: '2026-01-01',
                        number: '1',
                        select: (f.choices || '').split(',')[0].trim(),
                    }[f.widget] || 'Example';
                add(op, { target: f.label || f.name, value });
            }
            add('Click button', { target: 'Create', value: '' });
        }
        list.scrollIntoView({ block: 'nearest' });
    }
    routeActions.append(
        button('Draft form test', () => scaffold(false)),
        button('Draft workflow test', () => scaffold(true))
    );
    const suite = [],
        runs = node('div');
    box.append(runs);
    const execute = async (test) => {
        if (test.actions.some((a) => a.action !== 'Response contains'))
            throw Error('Use Download browser test for browser interactions.');
        const data = await api('request', { method: 'GET', path: test.path, body: '', confirm: 'request' });
        const missing = test.actions.filter((a) => !data.body.includes(a.target));
        if (test.maxMs != null && data.ms > test.maxMs)
            missing.push({ target: 'Duration exceeded ' + test.maxMs + ' ms' });
        if (test.maxQueries != null && data.queries.length > test.maxQueries)
            missing.push({ target: 'Query count exceeded ' + test.maxQueries });
        return {
            name: test.name,
            path: test.path,
            outcome: data.status === test.status && !missing.length ? 'Passed' : 'Failed',
            status: data.status,
            ms: data.ms,
            queries: data.queries.length,
            missing: missing.map((a) => a.target).join(', '),
        };
    };
    const drawSuite = () => {
        runs.replaceChildren();
        if (!suite.length) return;
        grid(
            runs,
            suite.map((t, i) => ({
                name: t.name,
                path: t.path,
                status: t.status,
                assertions: t.actions.length,
                'Max ms': t.maxMs ?? '—',
                'Max queries': t.maxQueries ?? '—',
                remove: button('Remove case', () => {
                    suite.splice(i, 1);
                    drawSuite();
                }),
            })),
            false
        );
        const start = primaryButton('Run regression suite', async () => {
            const snapshot = suite.slice();
            start.disabled = true;
            const results = [];
            try {
                for (const test of snapshot) {
                    if (!start.isConnected) return;
                    try {
                        results.push(await execute(test));
                    } catch (error) {
                        results.push({
                            name: test.name,
                            path: test.path,
                            outcome: 'Error',
                            status: '',
                            ms: '',
                            queries: '',
                            missing: error.message,
                        });
                    }
                }
                if (!start.isConnected) return;
                report.replaceChildren(
                    node(
                        'strong',
                        results.filter((r) => r.outcome === 'Passed').length +
                            ' / ' +
                            results.length +
                            ' checks passed'
                    )
                );
                grid(report, results, false);
                report.append(
                    button('Download regression results', () => downloadData('regression.json', results))
                );
            } finally {
                start.disabled = false;
            }
        });
        const report = node('div');
        runs.append(start, report);
    };
    const transfer = bar(limits);
    const file = field(transfer, 'Guest suite', '', null, 'file');
    file.accept = '.json';
    transfer.append(
        button('Import cases', async () => {
            const source = file.files[0];
            if (!source || source.size > 250000) throw Error('Choose a Studio guest suite up to 250 KB.');
            const data = JSON.parse(await source.text());
            if (
                data.format !== 'studio-guests-1' ||
                !Array.isArray(data.tests) ||
                !data.tests.length ||
                suite.length + data.tests.length > 20
            )
                throw Error('Choose a valid suite. The combined limit is 20 cases.');
            const incoming = data.tests.map((t) => {
                if (
                    typeof t.name !== 'string' ||
                    typeof t.path !== 'string' ||
                    !/^\/(?!\/)[\w./?&=%+-]*$/.test(t.path) ||
                    !Number.isInteger(t.status) ||
                    t.status < 100 ||
                    t.status > 599 ||
                    (t.maxMs != null && (!Number.isFinite(t.maxMs) || t.maxMs < 0)) ||
                    (t.maxQueries != null && (!Number.isInteger(t.maxQueries) || t.maxQueries < 0)) ||
                    !Array.isArray(t.actions) ||
                    t.actions.length > 100 ||
                    t.actions.some(
                        (a) =>
                            a.action !== 'Response contains' ||
                            typeof a.target !== 'string' ||
                            !a.target.trim()
                    )
                )
                    throw Error('Import local GET cases with text assertions and valid limits.');
                return {
                    name: t.name,
                    path: t.path,
                    status: t.status,
                    type: 'API',
                    maxMs: t.maxMs,
                    maxQueries: t.maxQueries,
                    actions: t.actions.map((a) => ({ action: 'Response contains', target: a.target })),
                };
            });
            suite.push(...incoming);
            drawSuite();
        }),
        button('Export cases', () => {
            if (!suite.length) throw Error('Add guest cases first.');
            downloadData('guest-suite.json', { format: 'studio-guests-1', tests: suite });
        })
    );
    bar(
        box,
        button('Add step', () => add('See text')),
        button('Add guest case', () => {
            const test = read();
            if (suite.length >= 20 || test.actions.some((a) => a.action !== 'Response contains'))
                throw Error('Use up to 20 guest GET cases with response assertions.');
            suite.push(test);
            drawSuite();
        }),
        button('Run guest check', async () => {
            const row = await execute(read());
            result.textContent =
                row.outcome +
                ' · HTTP ' +
                row.status +
                ' · ' +
                row.ms +
                ' ms' +
                (row.missing ? ' · Missing ' + row.missing : '');
        }),
        button('Download browser test', () => {
            const scenario = read();
            const source = `import { test, expect } from '@playwright/test';
const scenario = ${JSON.stringify(scenario, null, 2)};
test(scenario.name, async ({page,request}) => {
    const api = scenario.type === 'API';
    const response = api ? await request.get(scenario.path) : await page.goto(scenario.path);
    expect(response.status()).toBe(scenario.status);
    for (const {action,target,value} of scenario.actions) {
        switch(action) {
            case 'Fill label': await page.getByLabel(target,{exact:true}).fill(value); break;
            case 'Choose option': await page.getByLabel(target,{exact:true}).selectOption({label:value}); break;
            case 'Check box': await page.getByLabel(target,{exact:true}).check(); break;
            case 'Click button': await page.getByRole('button',{name:target,exact:true}).click(); break;
            case 'See text': await expect(page.getByText(target,{exact:true}).first()).toBeVisible(); break;
            case 'Response contains': expect(await response.text()).toContain(target); break;
        }
    }
});
`;
            download(
                (screenKey(name.value) || 'scenario') + '.spec.mjs',
                new Blob([source], { type: 'text/javascript' })
            );
        })
    );
    box.append(result);
}
async function prepareRelease() {
    const box = article('Check a module release');
    const module = chooseModule(box),
        output = node('div');
    box.append(
        node(
            'p',
            'Check the local runtime, source and dependencies before creating an installable module ZIP. Install required modules on the target first. This step never deploys files.'
        )
    );
    const probe = builderPanel(
        box,
        'Target runtime compatibility',
        'Operations',
        'Run the downloaded CLI script with PHP on the target and redirect its output to runtime.json. The script reads version, extensions and PDO drivers only. Import the JSON here before deployment.'
    );
    const probeRow = bar(probe);
    const driver = field(probeRow, 'Required PDO driver', 'sqlite', ['sqlite', 'mysql', 'pgsql', 'sqlsrv']);
    const probeFile = field(probeRow, 'Target runtime JSON', '', null, 'file');
    probeFile.accept = '.json';
    const checkResults = node('div');
    probe.append(checkResults);
    let compatibility;
    probeRow.append(
        button('Download runtime probe', () => {
            const php = `<?php
if (PHP_SAPI !== 'cli') exit(1);
echo json_encode([
    'format'=>'lphp-runtime-1',
    'php'=>PHP_VERSION,
    'extensions'=>get_loaded_extensions(),
    'drivers'=>class_exists(PDO::class) ? PDO::getAvailableDrivers() : [],
], JSON_PRETTY_PRINT), PHP_EOL;
`;
            download('studio-runtime.php', new Blob([php], { type: 'text/plain' }));
        }),
        button('Compare target', async () => {
            const file = probeFile.files[0];
            if (!file || file.size > 64000) throw Error('Select the runtime probe JSON file.');
            const data = JSON.parse(await file.text());
            if (
                data.format !== 'lphp-runtime-1' ||
                !/^\d+\.\d+\.\d+/.test(data.php) ||
                ![data.extensions, data.drivers].every(
                    (values) => Array.isArray(values) && values.every((v) => typeof v === 'string')
                )
            )
                throw Error('Invalid target runtime report.');
            const [major, minor] = data.php.split('.').map(Number);
            const tests = [{ requirement: 'PHP ^8.2', actual: data.php, pass: major === 8 && minor >= 2 }];
            for (const extension of ['intl', 'json', 'mbstring', 'pdo']) {
                const pass = data.extensions.map((e) => e.toLowerCase()).includes(extension);
                tests.push({ requirement: extension, actual: pass ? 'Installed' : 'Missing', pass });
            }
            tests.push({
                requirement: 'PDO ' + driver.value,
                actual: data.drivers.join(', '),
                pass: data.drivers.includes(driver.value),
            });
            compatibility = { checks: tests, ready: tests.every((t) => t.pass) };
            checkResults.replaceChildren(
                node('strong', compatibility.ready ? 'Base requirements met' : 'Resolve target requirements')
            );
            grid(
                checkResults,
                tests.map((t) => ({
                    requirement: t.requirement,
                    actual: t.actual,
                    result: t.pass ? 'Pass' : 'Failed',
                })),
                false
            );
            checkResults.append(
                button('Download comparison', () => downloadData('runtime-check.json', compatibility))
            );
        })
    );
    driver.onchange = probeFile.onchange = () => {
        compatibility = null;
        checkResults.replaceChildren();
    };
    const audit = node('div');
    const readiness = primaryButton('Check entire project', async () => {
        const result = await api('projectReadiness');
        audit.replaceChildren(node('h3', result.ready ? 'Project checks passed' : 'Review project findings'));
        grid(audit, result.checks);
        bar(
            audit,
            button('Download checks', () => downloadData('project-readiness.json', result)),
            button('Module recovery', () => tool('Backups')),
            button('Config history', () => tool('Config manager')),
            button('Compare environment', () => tool('Environment manager'))
        );
    });
    box.append(readiness, audit);
    const suite = field(box, 'Release tests', 'Readiness only', [
        'Readiness only',
        'Module PHPUnit',
        'Project PHPUnit',
    ]);
    const validation = field(box, 'Check configuration and migration status', false, null, 'checkbox');
    const smoke = field(box, 'Guest smoke checks');
    smoke.placeholder = '/health=200, /account=302';
    const budgets = builderPanel(
        box,
        'Performance budgets',
        'Operations',
        'Apply these limits to each guest smoke check. Leave blank to measure without a limit.'
    );
    const limits = bar(budgets);
    const duration = field(limits, 'Maximum duration (ms)', '', null, 'number');
    const count = field(limits, 'Query budget', '', null, 'number');
    duration.min = 1;
    count.min = 0;
    let generation = 0;
    const invalidate = () => {
        generation++;
        output.replaceChildren();
    };
    const environment = field(box, 'Target environment', 'Staging', ['Staging', 'Production', 'Development']);
    const required = field(box, 'Required config files');
    required.placeholder = 'database.php, features.php';
    const deployment = field(box, 'Migration strategy', 'Review only', [
        'Review only',
        'Run before switch',
        'Run after switch',
    ]);
    const profile = () => ({
        environment: environment.value,
        suite: suite.value,
        validate: validation.checked,
        smoke: smoke.value,
        files: required.value,
        migration: deployment.value,
        duration: duration.value,
        queries: count.value,
    });
    const scope = () => 'release-profile.' + module.value + '.' + environment.value;
    for (const control of [suite, validation, smoke, environment, required, deployment, duration, count])
        control.oninput = invalidate;
    bar(
        box,
        button('Save release profile', async () => {
            await api('sharedDrafts', { scope: scope(), label: environment.value, data: profile() });
            message('Saved local checks and deployment settings.');
        }),
        button('Load release profile', async () => {
            const id = scope();
            const { items } = await api('sharedDrafts', { scope: id });
            if (!items.length) throw Error('No profile saved for this module and environment.');
            const { data } = await api('sharedDrafts', { scope: id, id: items[0].id });
            if (scope() !== id) return;
            invalidate();
            suite.value = data.suite;
            validation.checked = data.validate;
            smoke.value = data.smoke;
            required.value = data.files;
            deployment.value = data.migration;
            duration.value = data.duration ?? '';
            count.value = data.queries ?? '';
        })
    );
    const configFiles = () => [
        ...new Set(
            required.value
                .split(',')
                .map((p) => p.trim())
                .filter(Boolean)
        ),
    ];
    const reportFor = (module, build = false) =>
        api('releaseReport', { module, build, configFiles: configFiles() });
    const check = async () => {
        const selected = module.value;
        if (!duration.checkValidity() || !count.checkValidity()) throw Error('Check the performance limits.');
        const maxMs = duration.value,
            maxQueries = count.value;
        const paths = smoke.value
            .split(',')
            .map((s) => s.trim())
            .filter(Boolean)
            .map((s) => {
                const m = s.match(/^(\/[a-z0-9_/-]*)=([1-5]\d\d)$/i);
                if (!m || m[1].includes('//'))
                    throw Error('Use local paths and expected statuses such as /health=200.');
                return { path: m[1], status: Number(m[2]) };
            });
        if ((maxMs || maxQueries) && !paths.length) throw Error('Add a smoke check to measure performance.');
        if (paths.length > 10) throw Error('Use up to ten smoke checks.');
        const commands = validation.checked ? ['config:validate', 'migrate:status'] : [];
        if (suite.value !== 'Readiness only')
            commands.push(suite.value === 'Module PHPUnit' ? 'test:module' : 'test');
        if (
            (commands.length || paths.length) &&
            !confirm(
                'Run the selected checks on this development checkout? Tests and requests can change application data.'
            )
        )
            return;
        invalidate();
        const ticket = generation;
        const progress = node('p', 'Checking release inputs…');
        output.append(progress);
        const report = await reportFor(selected);
        const measurements = [];
        report.performance = measurements;
        report.profile = profile();
        const jobs = [
            ...commands.map((command) => [
                command,
                async () => {
                    const result = await api('command', {
                        command,
                        confirm: command,
                        module: command === 'test:module' ? selected : '',
                    });
                    return [
                        result.exit === 0 && !/No tests executed/i.test(result.output),
                        'Exit ' + result.exit + ' · ' + result.ms + ' ms',
                        result.output,
                    ];
                },
            ]),
            ...paths.map(({ path, status }) => [
                'GET ' + path,
                async () => {
                    const result = await api('request', {
                        confirm: 'request',
                        method: 'GET',
                        path,
                        html: true,
                    });
                    const queries = result.queries.length;
                    const within =
                        (!maxMs || result.ms <= Number(maxMs)) &&
                        (!maxQueries || queries <= Number(maxQueries));
                    measurements.push({ path, ms: result.ms, queries, limits: within ? 'Pass' : 'Exceeded' });
                    return [
                        result.status === status && within,
                        'Expected ' +
                            status +
                            ' · received ' +
                            result.status +
                            (!within ? ' · Performance budget exceeded' : ''),
                    ];
                },
            ]),
        ];
        for (const [name, execute] of jobs) {
            if (ticket !== generation) return;
            progress.textContent = 'Running ' + name + '…';
            try {
                const [ok, details, log] = await execute();
                report.checks.push({ check: name, result: ok ? 'Pass' : 'Failed', details });
                if (!ok && log && ticket === generation) output.append(node('pre', log));
                if (!ok) report.ready = false;
            } catch (error) {
                report.checks.push({ check: name, result: 'Failed', details: error.message });
                report.ready = false;
            }
        }
        if (ticket !== generation) return;
        if (jobs.length) {
            const current = await reportFor(selected);
            if (!current.ready || report.digest !== current.digest) {
                report.ready = false;
                report.checks.push({
                    check: 'Release inputs',
                    result: 'Failed',
                    details: 'Recheck sources and runtime after testing.',
                });
            }
        }
        if (ticket !== generation) return;
        progress.textContent = report.ready
            ? 'Ready for package review'
            : 'Resolve failed checks before packaging';
        if (selected !== module.value) return;
        const failures = report.checks.filter((c) => c.result === 'Failed').length;
        output.append(
            node(
                'h3',
                report.checks.length + ' checks · ' + failures + ' failed · ' + report.profile.environment
            )
        );
        if (measurements.length) grid(output, measurements, false);
        grid(output, report.checks, false);
        if (report.routeAccess?.length) {
            const access = builderPanel(
                output,
                'Review route access',
                'Permissions',
                'Verify guest access and CSRF exemptions. Route metadata excludes application hooks and record-level checks.'
            );
            grid(access, report.routeAccess, false);
        }
        output.append(button('Download readiness report', () => downloadData('readiness.json', report)));
        if (report.ready) {
            const plan = node('details');
            plan.append(node('summary', 'Deployment plan'));
            const backup = field(plan, 'Database backup reference');
            const rollback = field(plan, 'Previous release identifier');
            plan.append(
                node('p', 'Enter identifiers only. Keep credentials and backup files outside the plan.'),
                button('Export deployment plan', async () => {
                    if (!backup.value.trim() || !rollback.value.trim())
                        throw Error('Provide the backup and previous release identifiers.');
                    const current = await reportFor(selected);
                    if (
                        ticket !== generation ||
                        !current.ready ||
                        current.digest !== report.digest ||
                        selected !== module.value
                    )
                        throw Error('Rerun readiness checks before exporting.');
                    if (compatibility && !compatibility.ready)
                        throw Error('Resolve failed target requirements first.');
                    downloadData('deployment-plan.json', {
                        compatibility: compatibility || 'Not checked',
                        environment: environment.value,
                        report,
                        steps: [
                            'Verify dependencies and package contents',
                            'Check database backup',
                            'Review pending SQL',
                            'Install the reviewed package',
                            'Migration strategy · ' + report.profile.migration,
                            'Run smoke tests',
                        ],
                        rollback: {
                            release: rollback.value,
                            backup: backup.value,
                            steps: [
                                'Stop writes',
                                'Restore previous release',
                                'Restore compatible database state',
                                'Verify routes and queue workers',
                            ],
                        },
                    });
                }),
                reviewNotes('release.' + selected + '.' + report.digest)
            );
            output.append(plan);
        }
        if (report.ready)
            output.append(
                button('Build release ZIP', async () => {
                    const result = await reportFor(selected, true);
                    if (ticket !== generation || !result.ready || result.digest !== report.digest)
                        throw Error('The release inputs changed. Run checks again.');
                    download(
                        selected.replaceAll('/', '-') + '-' + report.version + '.zip',
                        new Blob([Uint8Array.from(atob(result.archive), (c) => c.charCodeAt(0))], {
                            type: 'application/zip',
                        })
                    );
                })
            );
    };
    module.onchange = invalidate;
    box.append(primaryButton('Run readiness checks', check), output);
}

function trendChart(host, rows, labels) {
    if (!rows.length) {
        host.append(node('p', 'No records'));
        return;
    }
    const values = rows.map((row) => Number(row[labels.at(-1)]));
    if (!values.every(Number.isFinite)) throw Error('Choose a numeric last column.');
    const low = Math.min(0, ...values),
        range = Math.max(0, ...values) - low || 1;
    const svg = (name, attrs) => {
        const el = document.createElementNS('http://www.w3.org/2000/svg', name);
        for (const [key, value] of Object.entries(attrs)) el.setAttribute(key, value);
        return el;
    };
    const chart = svg('svg', {
        viewBox: '0 0 400 140',
        role: 'img',
        'aria-label': labels.at(-1) + ' by ' + labels[0],
        width: '100%',
    });
    const points = values.map((v, i) => [
        8 + (384 * i) / Math.max(1, values.length - 1),
        132 - (124 * (v - low)) / range,
    ]);
    chart.append(
        svg('polyline', {
            points: points.join(' '),
            fill: 'none',
            stroke: 'var(--accent)',
            'stroke-width': 3,
        })
    );
    points.forEach(([cx, cy], i) => {
        const dot = svg('circle', { cx, cy, r: 4, fill: 'var(--accent)' }),
            title = svg('title', {});
        title.textContent = rows[i][labels[0]] + ' · ' + values[i];
        dot.append(title);
        chart.append(dot);
    });
    host.append(
        chart,
        node(
            'p',
            rows[0][labels[0]] +
                ' → ' +
                rows.at(-1)[labels[0]] +
                ' · ' +
                Math.min(...values) +
                ' – ' +
                Math.max(...values)
        )
    );
}

function applicationSandbox(host, spec) {
    const names = spec.members.map((m) => m.name);
    if (!names.length || names.some((n) => !n.trim()) || new Set(names).size !== names.length)
        throw Error('Provide unique module names first.');
    const records = new Map(names.map((n) => [n, []]));
    let sequence = 1;
    host.replaceChildren(
        node('h3', 'Application sandbox'),
        node(
            'p',
            'Use test data only. SQLite checks send these rows to a temporary local database. Reopen after editing the specification. Permissions and side effects do not run here.'
        )
    );
    const controls = bar(host),
        active = field(controls, 'Test module', names[0], names),
        role = field(controls, 'Test access', 'Editor', ['Editor', 'Reader']),
        body = node('div');
    const report = node('div');
    host.append(report, body);
    const verify = field(controls, 'Validate writes in SQLite', false, null, 'checkbox');
    const check = async () => {
        report.replaceChildren();
        const result = await api('sandbox', { spec, rows: Object.fromEntries(records) });
        report.append(node('strong', 'Temporary SQLite checks passed · transaction rolled back'));
        grid(report, result.tables, false);
    };
    controls.append(
        button('Check test database', check),
        button('Reset data', () => {
            report.replaceChildren();
            for (const rows of records.values()) rows.length = 0;
            render();
        }),
        button('Close sandbox', () => host.replaceChildren())
    );
    active.onchange = role.onchange = () => render();
    function render(current = null) {
        body.replaceChildren();
        const m = spec.members.find((v) => v.name === active.value),
            rows = records.get(m.name),
            editor = role.value === 'Editor';
        if (editor) {
            const form = bar(body),
                inputs = new Map();
            for (const f of m.fields) {
                if (!f.editable) continue;
                const relation = m.link?.field === f.name;
                const choices = relation
                    ? ['', ...(records.get(m.requires) || []).map((row) => String(row.id))]
                    : f.widget === 'select'
                      ? ['', ...f.choices.split(',').map((s) => s.trim())]
                      : null;
                const input = field(
                    form,
                    f.label,
                    current?.[f.name] ?? f.default ?? '',
                    choices,
                    ['toggle', 'checkbox'].includes(f.widget)
                        ? 'checkbox'
                        : f.widget === 'textarea'
                          ? 'text'
                          : f.widget
                );
                if (relation)
                    for (const row of records.get(m.requires) || [])
                        Array.from(input.options).find((o) => o.value === String(row.id)).textContent =
                            row[m.link.display] || '#' + row.id;
                input.required = f.required || relation;
                if (f.type === 'decimal') input.step = '0.01';
                inputs.set(f.name, input);
            }
            form.append(
                button(current ? 'Update record' : 'Add test record', async () => {
                    const data = {};
                    for (const [name, input] of inputs) {
                        if (!input.reportValidity()) return;
                        data[name] = input.type === 'checkbox' ? input.checked : input.value;
                    }
                    for (const f of m.fields)
                        if (f.formula)
                            data[f.name] = screenAmount(
                                data[f.formula.left],
                                f.formula.op,
                                data[f.formula.right]
                            );
                        else if (!f.editable) data[f.name] = f.default || '';
                    const copy = rows.slice();
                    if (current) rows[rows.indexOf(current)] = { ...current, ...data };
                    else rows.push({ ...data, id: sequence++ });
                    report.replaceChildren();
                    try {
                        if (verify.checked) await check();
                    } catch (error) {
                        rows.splice(0, rows.length, ...copy);
                        throw error;
                    }
                    render();
                })
            );
        }
        for (const row of rows) {
            const line = bar(body);
            line.append(
                node(
                    'span',
                    '#' +
                        row.id +
                        ' · ' +
                        m.fields.map((f) => f.label + ' = ' + (row[f.name] ?? '')).join(' · ')
                )
            );
            if (editor)
                line.append(
                    button('Edit', () => render(row)),
                    dangerButton('Delete', () => {
                        if (
                            spec.members.some(
                                (child) =>
                                    child.requires === m.name &&
                                    child.link &&
                                    records
                                        .get(child.name)
                                        .some((v) => v[child.link.field] === String(row.id))
                            )
                        )
                            throw Error('Remove linked test records first.');
                        report.replaceChildren();
                        rows.splice(rows.indexOf(row), 1);
                        render();
                    })
                );
        }
    }
    render();
}
