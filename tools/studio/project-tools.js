'use strict';

function starterFields(preset) {
    const fields = screenStarters[preset].map(([label, kind, options], i) =>
        screenField(label, kind, options, !i)
    );
    if (preset === 'Quotations') {
        fields.forEach((f,i)=>f.section=i<3?'Customer':i===3?'Item details':'Pricing');
        Object.assign(fields[2],{dependsOn:'region',choiceParents:['North','South']});
        Object.assign(fields[4],{required:true,nullable:false,minimum:'0'});
        Object.assign(fields[5],{required:true,nullable:false,minimum:'1'});
        fields[6].formula={left:'unit_price',op:'*',right:'quantity'};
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
function applicationBuilder() {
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
            refreshOptions();
        };
        item.name.oninput = refreshOptions;
        line.append(
            button('Remove module', () => {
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
        });
    }
    add('Contacts', 'Contacts');
    add('Orders', 'Orders');
    items[1].requires.selectedIndex = 1;
    blueprintLibrary(box,group,engine,items,add,list);
    bar(
        box,
        button('Add module', () => add('Inventory', 'Inventory')),
        button('Review application', async () => {
            const members = items.map((m) => {
                const fields = starterFields(m.preset.value),
                    rules = [];
                if (m.roles.value.trim()) {
                    const chain = approvalChain(m.roles.value);
                    fields.push(chain.field);
                    rules.push(...chain.rules);
                }
                return { name: m.name.value, fields, rules, requires: m.requires.value };
            });
            const folder = group.value.trim();
            const { archive } = await api('assemble', { group: folder, engine: engine.value, members });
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
    const review = button('Review scheduled job', () =>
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
                button('Remove', async () => {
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
    const draw = () => {
        config.replaceChildren();
        result.replaceChildren();
        const qualify = (t) => (tables[t] || []).map((c) => t + '.' + c);
        const a = qualify(table.value),
            b = qualify(join.value),
            all = [...a, ...b];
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
        const filters = node('div');
        config.append(filters);
        const conditions = [];
        const filter = () => {
            const row = bar(filters),
                c = field(row, 'Filter column', all[0], all),
                op = field(row, 'Operator', '=', ['=', '<>', '>', '<', '>=', '<=', 'LIKE']),
                v = field(row, 'Filter value');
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
            kind = field(opts, 'Presentation', 'Table', ['Table', 'KPI', 'Bars']);
        const plan = () => ({
            table: table.value,
            join: join.value,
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
        bar(
            config,
            button('Run query', () => paint(result, plan(), kind.value)),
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
        button('Review project palette', () => {
            const { background, ink, accent } = read();
            return generate(
                { module: '@templates', kind: 'palette', design: { background, ink, accent } },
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
        const { theme, background, ink, accent, density, width } = read();
        const value =
            type === 'Style' ? { theme: theme || {}, background, ink, accent, density, width } : current();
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
    function add(op) {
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
    bar(
        box,
        button('Add step', () => add('See text')),
        button('Run guest check', async () => {
            const test = read();
            if (test.actions.some((a) => a.action !== 'Response contains'))
                throw Error('Use Download browser test for browser interactions.');
            const data = await api('request', {
                method: 'GET',
                path: test.path,
                body: '',
                confirm: 'request',
            });
            const missing = test.actions.filter((a) => !data.body.includes(a.target));
            result.textContent =
                (data.status === test.status && !missing.length ? 'Passed' : 'Failed') +
                ' · HTTP ' +
                data.status +
                ' · ' +
                data.ms +
                ' ms' +
                missing.map((m) => '\nMissing ' + m.target).join('');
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
    const check = async () => {
        output.replaceChildren();
        const selected = module.value;
        const report = await api('releaseReport', { module: selected });
        if (selected !== module.value) return;
        grid(output, report.checks, false);
        output.append(button('Download readiness report', () => downloadData('readiness.json', report)));
        if (report.ready)
            output.append(
                button('Build release ZIP', async () => {
                    const result = await api('releaseReport', { module: selected, build: true });
                    if (!result.ready || result.digest !== report.digest)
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
    module.onchange = () => output.replaceChildren();
    box.append(button('Run readiness checks', check), output);
}
