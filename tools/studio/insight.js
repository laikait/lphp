'use strict';

// The diagram and the form edit the same ordered rules.
function flowDiagram(host, rules, draw) {
    const view = node('section');
    view.className = 'studioFlow';
    host.append(view);
    let drag;
    const move = (from, to) => {
        if (from === to || !rules[from] || !rules[to]) return;
        rules.splice(to, 0, rules.splice(from, 1)[0]);
        draw();
    };
    const paint = () => {
        view.replaceChildren();
        if (!rules.length) return;
        view.append(
            node('h3', 'Execution order'),
            node('p', 'Drag a row to change priority. Select any node to edit its settings.')
        );
        rules.forEach((rule, i) => {
            const row = bar(view);
            row.draggable = true;
            row.ondragstart = (e) => {
                drag = i;
                e.dataTransfer.setData('text/plain', String(i));
            };
            row.ondragover = (e) => e.preventDefault();
            row.ondrop = (e) => {
                e.preventDefault();
                move(drag, i);
            };
            row.ondragend = () => (drag = undefined);
            const inputs = host.querySelectorAll('.recordRule')[i];
            const link = (text, label) => {
                const btn = button(text, () => {
                    const control = [...inputs.querySelectorAll('label')]
                        .find((el) => el.textContent.startsWith(label))
                        ?.querySelector('input,select');
                    if (control?.closest('details')) control.closest('details').open = true;
                    control?.focus();
                });
                if (row.children.length) row.append(node('span', '→'));
                row.append(btn);
            };
            link(
                i + 1 + ' · ' + (rule.label || rule.event),
                rule.event === 'button' ? 'Button label' : 'Run on'
            );
            link(workflowDescription(rule), 'If field');
            link(rule.target + ' = ' + rule.value, 'Set field');
            if (rule.otherwise) link('Else · ' + rule.otherwise, 'Otherwise set');
            for (const [key, label] of [
                ['hook', 'Event'],
                ['email', 'Notify'],
                ['webhook', 'Outgoing HTTPS'],
            ])
                if (rule[key]) link(key, label);
        });
    };
    host.oninput = host.onchange = paint;
    paint();
}
function connectColumns(parent, db, table, key, target) {
    const diagram = node('div');
    diagram.className = 'studioFlow';
    parent.append(diagram);
    const render = () => {
        diagram.replaceChildren(
            node('p', 'Drag a column onto the referenced ID or select both ends with the keyboard.')
        );
        const line = bar(diagram);
        for (const option of key.options) {
            const pick = button(table.value + '.' + option.value, () => {
                key.value = option.value;
                render();
            });
            pick.setAttribute('aria-pressed', String(option.selected));
            pick.draggable = true;
            pick.ondragstart = (e) => e.dataTransfer.setData('application/x-studio-column', option.value);
            line.append(pick);
        }
        const end = bar(diagram);
        end.append(node('span', '→'));
        for (const option of target.options) {
            const pick = button(option.value + '.id', () => {
                target.value = option.value;
                render();
            });
            pick.setAttribute('aria-pressed', String(option.selected));
            pick.ondragover = (e) => e.preventDefault();
            pick.ondrop = (e) => {
                e.preventDefault();
                const column = e.dataTransfer.getData('application/x-studio-column');
                if ([...key.options].some((o) => o.value === column)) {
                    key.value = column;
                    pick.click();
                }
            };
            end.append(pick);
        }
        if (key.value && target.value) {
            const sql = (name, column) => db.tables[name].find((c) => c.name === column).sql;
            const left = sql(table.value, key.value),
                right = sql(target.value, 'id');
            diagram.append(
                node(
                    'strong',
                    table.value +
                        '.' +
                        key.value +
                        ' (' +
                        left +
                        ') → ' +
                        target.value +
                        '.id (' +
                        right +
                        ')' +
                        (left === right ? '' : ' · Check type compatibility')
                )
            );
        }
    };
    key.onchange = target.onchange = render;
    render();
}
function dependencyImpact(host, id, catalog, views) {
    const reverse = new Map();
    for (const [path, meta] of Object.entries(catalog))
        for (const required of Object.keys(meta.dependencies)) {
            if (!reverse.has(required)) reverse.set(required, []);
            reverse.get(required).push(path);
        }
    const paths = new Map([[id, [id]]]),
        rows = [];
    for (const [to, chain] of paths)
        for (const path of reverse.get(to) || []) {
            const from = project.ids[path],
                next = [from, ...chain];
            if (from === id) {
                rows.push({ module: path, impact: 'Cycle', chain: next.join(' → ') });
                continue;
            }
            if (paths.has(from)) continue;
            paths.set(from, next);
            rows.push({
                module: path,
                impact: chain.length === 1 ? 'Direct' : 'Indirect',
                chain: next.join(' → '),
                open: button('Inspect', () => openModule(path)),
            });
        }
    host.append(node('h3', 'Impact of changing ' + id));
    if (rows.length) grid(host, rows, false);
    else host.append(node('p', 'No declared dependents.'));
    const affected = new Set(views.filter((view) => project.ids[view.module] === id).map((view) => view.ref));
    const users = new Map();
    for (const view of views)
        for (const ref of view.uses) {
            if (!users.has(ref)) users.set(ref, []);
            users.get(ref).push(view);
        }
    const consumers = [];
    for (const ref of affected)
        for (const view of users.get(ref) || []) {
            if (affected.has(view.ref)) continue;
            affected.add(view.ref);
            consumers.push({
                template: view.ref,
                uses: ref,
                open: view.editable
                    ? button('Open design', () => tool('Templates', { module: view.module, view: view.name }))
                    : 'Source only',
            });
        }
    if (consumers.length) {
        host.append(node('h3', 'Affected template designs'));
        grid(host, consumers, false);
    }
}
function roleMatrix(box, owner, access) {
    const row = bar(box);
    const editing = field(row, 'Edit existing role', false, null, 'checkbox');
    const existing = field(row, 'Source role', '', ['', ...access.roles]);
    const note = node('p');
    box.append(note);
    const name = field(row, 'New role name');
    const grants = new Map();
    const capabilities = [
        ...new Set([...access.capabilities, ...Object.values(access.grants).flat()]),
    ].sort();
    const inheritance = builderPanel(
        box,
        'Role inheritance and simulator',
        'Permissions',
        'A new role can inherit existing roles. The simulation combines inherited and direct grants. Route-specific checks still apply.'
    );
    const parents = node('div');
    parents.className = 'providerChoices';
    inheritance.append(parents);
    const choices = access.roles.map((key) => [
        key,
        field(parents, 'Inherit ' + key, false, null, 'checkbox'),
    ]);
    const selectedParents = () => choices.filter(([, el]) => el.checked).map(([key]) => key);
    const decision = node('div');
    inheritance.append(
        button('Simulate route access', () => {
            const roles = editing.checked
                ? access.declarations[existing.value]?.inherits || []
                : selectedParents();
            const effective = new Set([
                ...roles.flatMap((r) => access.grants[r] || []),
                ...[...grants].filter(([, el]) => el.checked).map(([k]) => k),
            ]);
            decision.replaceChildren(
                node('p', 'Effective grants · ' + ([...effective].join(', ') || 'None'))
            );
            grid(
                decision,
                access.routes
                    .map((r) => ({
                        ...r,
                        required: [r.permission].flat().filter((value) => typeof value === 'string' && value),
                    }))
                    .filter((r) => r.required.length)
                    .map((r) => ({
                        route: r.method + ' ' + r.path,
                        required: r.required.join(' + '),
                        capability: r.required.every((permission) =>
                            [...effective].some(
                                (g) =>
                                    g === '*' ||
                                    g === permission ||
                                    (g.endsWith('.*') && permission.startsWith(g.slice(0, -1)))
                            )
                        )
                            ? 'Granted'
                            : 'Denied',
                    }))
            );
        }),
        decision
    );
    box.addEventListener('change', (e) => {
        if (!decision.contains(e.target)) decision.replaceChildren();
    });
    const rows = capabilities.map((cap) => {
        const wrap = node('div');
        grants.set(cap, field(wrap, cap, false, null, 'checkbox'));
        return { grant: wrap, roles: access.roles.filter((r) => access.grants[r].includes(cap)).join(', ') };
    });
    // Checkboxes here change grants. Keep a single selection model.
    grid(box, rows, true, { selectable: false });
    editing.onchange = existing.onchange = () => {
        const role = access.declarations[existing.value];
        name.disabled = editing.checked;
        parents.hidden = editing.checked;
        const selected = editing.checked ? role?.direct : access.grants[existing.value];
        if (editing.checked && role) {
            const path = project.modules.find((path) => project.ids[path] === role.module);
            if (path) owner.value = path;
        }
        note.textContent = editing.checked
            ? 'Change direct grants only. Inherited roles · ' + (role?.inherits.join(', ') || 'None')
            : 'Copy effective grants to a new role or select them below.';
        for (const [key, input] of grants) input.checked = Array.isArray(selected) && selected.includes(key);
    };
    editing.onchange();
    box.append(
        primaryButton('Review role grants', () => {
            const editRole = editing.checked,
                role = editRole ? existing.value : name.value.trim();
            if (!role) throw Error('Choose or name a role.');
            return generate(
                {
                    kind: 'permission',
                    module: owner.value,
                    role,
                    editRole,
                    previous: access.declarations[role]?.direct,
                    inherits: editRole ? [] : selectedParents(),
                    grants: [...grants].filter(([, v]) => v.checked).map(([k]) => k),
                },
                () => tool('Permissions')
            );
        })
    );
}
function profile(host, res) {
    const total = res.queries.reduce((sum, q) => sum + q.ms, 0);
    const barEl = node('progress');
    barEl.max = Math.max(res.ms, total, 0.001);
    barEl.value = total;
    barEl.setAttribute('aria-label', 'Database share of request time');
    host.append(
        node(
            'p',
            'Database ' +
                total.toFixed(2) +
                ' ms · Other ' +
                Math.max(0, res.ms - total).toFixed(2) +
                ' ms · Peak memory ' +
                (res.peak / 1048576).toFixed(1) +
                ' MB'
        ),
        barEl
    );
    const grouped = new Map();
    for (const q of res.queries) {
        const key = JSON.stringify([q.connection, q.sql]);
        const entry = grouped.get(key) || { connection: q.connection, sql: q.sql, count: 0, total: 0 };
        entry.count++;
        entry.total += q.ms;
        grouped.set(key, entry);
    }
    if (res.queries.some((q) => Number.isFinite(q.startMs))) {
        const timeline = node('details');
        timeline.className = 'queryTimeline';
        timeline.append(node('summary', 'SQL timeline · ' + res.queries.length + ' statements'));
        for (const [index, q] of res.queries.entries()) {
            const item = node('details');
            const title = node(
                'summary',
                index + 1 + ' · ' + q.connection + ' · ' + q.startMs + ' ms → ' + q.ms + ' ms duration'
            );
            const track = node('div'),
                duration = node('span');
            duration.style.left = (100 * q.startMs) / barEl.max + '%';
            duration.style.width = (100 * q.ms) / barEl.max + '%';
            track.append(duration);
            title.append(track);
            item.append(title, node('pre', q.sql));
            timeline.append(item);
        }
        host.append(timeline);
    }
    if (grouped.size) {
        host.append(node('h3', 'Query costs'));
        grid(
            host,
            [...grouped.values()]
                .sort((a, b) => b.total - a.total)
                .map(({ total, ...q }) => ({ ...q, ms: total.toFixed(3) })),
            false
        );
    }
}
async function moduleManual() {
    const box = article('Module documentation'),
        row = bar(box),
        owner = chooseModule(row),
        body = node('div');
    row.append(button('Download application reference', applicationManual));
    box.append(body);
    await updateIndex();
    const runtime = await api('inspect');
    const draw = run(async () => {
        const path = owner.value,
            id = project.ids[path],
            meta = index.catalog[path];
        const config = meta.files.includes('builder.json')
            ? JSON.parse((await api('read', { module: path, file: 'builder.json' })).content)
            : {};
        if (owner.value !== path) return;
        const routes = runtime.routes.filter((r) => r.module === id);
        const lines = [
            '# ' + id,
            meta.description || '',
            'Module directory · modules/' + path,
            '## Requirements',
            ...Object.entries(meta.dependencies).map(([m, v]) => '- ' + m + ' ' + v),
            '## Fields',
            ...(config.fields || []).map(
                (f) => '- ' + f.name + ' · ' + f.type + (f.nullable ? ' · optional' : ' · required')
            ),
            '## Workflows',
            ...(config.screen?.rules || []).map(
                (r) =>
                    '- ' +
                    [
                        r.label || r.event,
                        r.when && [r.when, r.comparison || 'is', r.equals].join(' '),
                        r.target + ' = ' + r.value,
                        r.otherwise && 'otherwise ' + r.otherwise,
                    ]
                        .filter(Boolean)
                        .join(' → ')
            ),
            '## Routes',
            ...routes.map(
                (r) =>
                    '- ' +
                    r.method +
                    ' ' +
                    r.path +
                    ' · ' +
                    (r.permission || (r.auth ? 'Authenticated' : 'Check route access'))
            ),
            '## Files',
            ...meta.files.map((f) => '- ' + f),
        ];
        const md = lines.join('\n');
        body.replaceChildren(
            button('Download Markdown', () =>
                download(id + '.md', new Blob([md], { type: 'text/markdown' }))
            ),
            node('pre', md),
            node('h3', 'Interactive routes')
        );
        grid(
            body,
            routes.map((r) => ({
                method: r.method,
                path: r.path,
                handler: r.handler,
                permission: r.permission,
                action: button('Open request', () => tool('API client', r)),
            }))
        );
    });
    owner.onchange = draw;
    await draw();
}

function profileComparison(parent, res, request, baselines) {
    const key = request.method + ' ' + request.path;
    const sample = {
        Duration: res.ms,
        Queries: res.queries.length,
        'SQL time': Number(res.queries.reduce((total, q) => total + q.ms, 0).toFixed(2)),
        'Peak MiB': Number((res.peak / 1048576).toFixed(2)),
    };
    const panel = builderPanel(
        parent,
        'Compare request performance',
        'Operations',
        'Baselines last until you leave the API client. Use equivalent request data for each comparison. Only the method and path are matched.'
    );
    const result = node('div');
    panel.append(result);
    function render() {
        const previous = baselines.get(key);
        result.replaceChildren();
        if (!previous) {
            result.append(
                node('p', 'Pin this response, then send the same request again to see the difference.')
            );
            return;
        }
        grid(
            result,
            Object.entries(sample).map(([metric, value]) => {
                const change = Number((value - previous[metric]).toFixed(2));
                return {
                    Metric: metric + (['Duration', 'SQL time'].includes(metric) ? ' (ms)' : ''),
                    Baseline: previous[metric],
                    Current: value,
                    Change: (change > 0 ? '+' : '') + change,
                };
            }),
            false,
            { selectable: false }
        );
    }
    const line = bar(
        panel,
        button('Pin baseline', () => {
            baselines.set(key, sample);
            render();
        }),
        button('Clear baseline', () => {
            baselines.delete(key);
            render();
        })
    );
    if (request.method === 'GET')
        line.append(
            primaryButton('Create regression case', () =>
                tool('Test studio', {
                    path: request.path,
                    status: res.status,
                    maxMs: Math.ceil(Math.max(1, res.ms) * 1.25),
                    maxQueries: res.queries.length,
                })
            )
        );
    panel.open = baselines.has(key);
    render();
}
