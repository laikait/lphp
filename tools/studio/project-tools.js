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
                    .filter((f) => f.widget === 'text')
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
            current.roles.value = m.roles || '';
            current.requires.value = m.requires || '';
            refreshOptions();
            current.linkField.value = m.linkField || '';
            current.column.value = m.column || '';
            refreshOptions();
            if (m.display) current.display.value = m.display;
        }
    }
    const restore = (saved) => {
        engine.value = saved.engine;
        populate(saved.group, saved.members || saved.items, saved);
    };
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
    bar(
        box,
        button('Add module', () => add('Inventory', 'Inventory')),
        primaryButton('Review application', async () => {
            const members = items.map((m) => {
                const fields = starterFields(m.preset.value),
                    rules = [];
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
            const folder = group.value.trim();
            const { archive } = await api('assemble', {
                group: folder,
                engine: engine.value,
                members,
                ...options(),
            });
            await reviewGroup(folder, archive);
        })
    );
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
    const review = primaryButton('Review scheduled job', () =>
        generate({
            kind: 'scheduleBatch',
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
        () => [module, column, from, to, job, cron, limit].map((el) => el.value),
        async (values) => {
            if (!screens.includes(values[0])) throw Error('The records screen is missing.');
            module.value = values[0];
            await module.onchange();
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

function testStudio() {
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
            type: type.value,
            actions,
        };
    };
    const suite = [],
        runs = node('div');
    box.append(runs);
    const execute = async (test) => {
        if (test.actions.some((a) => a.action !== 'Response contains'))
            throw Error('Use Download browser test for browser interactions.');
        const data = await api('request', { method: 'GET', path: test.path, body: '', confirm: 'request' });
        const missing = test.actions.filter((a) => !data.body.includes(a.target));
        return {
            name: test.name,
            path: test.path,
            outcome: data.status === test.status && !missing.length ? 'Passed' : 'Failed',
            status: data.status,
            ms: data.ms,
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
    });
    const scope = () => 'release-profile.' + module.value + '.' + environment.value;
    for (const control of [suite, validation, smoke, environment, required, deployment])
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
                    return [result.status === status, 'Expected ' + status + ' · received ' + result.status];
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
        grid(output, report.checks, false);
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
                    downloadData('deployment-plan.json', {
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
