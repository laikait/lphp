'use strict';

function schemaSync(box, db, table, module) {
    const area = node('div');
    box.append(
        button('Compare module schema', async () => {
            const owner = module.value,
                name = table.value;
            const model = JSON.parse((await api('read', { module: owner, file: 'builder.json' })).content);
            if (model.table !== name) throw Error('Select the table for this module · ' + model.table);
            const columns = db.tables[name];
            const changes = [],
                additions = [];
            for (const f of model.fields) {
                const col = columns.find((c) => c.name === f.name);
                const status = col
                    ? col.type === f.type && col.nullable === !!f.nullable
                        ? 'Matches'
                        : 'Review type or nullability'
                    : f.references || f.relation
                      ? 'Add relationship separately'
                      : 'Add nullable column';
                if (status === 'Add nullable column')
                    additions.push({
                        ...f,
                        nullable: true,
                        default: '',
                        index: '',
                    });
                changes.push({
                    column: f.name,
                    expected: f.type,
                    database: col?.sql,
                    status,
                });
            }
            for (const c of columns)
                if (!model.fields.some((f) => f.name === c.name))
                    changes.push({
                        column: c.name,
                        database: c.sql,
                        status: 'Preserve',
                    });
            area.replaceChildren();
            grid(area, changes, false);
            if (additions.length)
                area.append(
                    button('Review additive migration', () =>
                        generate({
                            kind: 'migration',
                            module: owner,
                            table: name,
                            alter: true,
                            operation: 'add',
                            fields: additions,
                        })
                    )
                );
        }),
        area
    );
}

function orderedRows(host, items, render) {
    function draw() {
        host.replaceChildren();
        items.forEach((item, i) => {
            const box = article('', host);
            const move = (to) => {
                if (to < 0 || to >= items.length || to === i) return;
                items.splice(to, 0, items.splice(i, 1)[0]);
                draw();
            };
            const grip = node('strong', '↕ Step ' + (i + 1));
            grip.draggable = true;
            grip.ondragstart = (e) => e.dataTransfer.setData('application/x-step', i);
            box.ondragover = (e) => e.preventDefault();
            box.ondrop = (e) => {
                e.preventDefault();
                const from = e.dataTransfer.getData('application/x-step');
                if (from !== '' && items[from]) {
                    items.splice(i, 0, items.splice(Number(from), 1)[0]);
                    draw();
                }
            };
            const row = bar(box, grip);
            render(row, item, i);
            row.append(
                button('Earlier', () => move(i - 1)),
                button('Later', () => move(i + 1)),
                button('Remove', () => {
                    items.splice(i, 1);
                    draw();
                })
            );
        });
    }
    draw();
    return draw;
}

async function applicationPages() {
    const root = article('Publish a dashboard and account pages');
    const library = await api('viewLibrary');
    const scope = 'analytics.board';
    const latest = (await api('sharedDrafts', { scope })).items[0];
    const widgets = latest ? (await api('sharedDrafts', { scope, id: latest.id })).data.widgets : [];
    if (!root.isConnected) return;
    const line = bar(root);
    const module = field(line, 'New module path', 'Reports/Overview'),
        title = field(line, 'Page title', 'Overview'),
        path = field(line, 'Dashboard URL', '/overview'),
        role = field(line, 'Required role', 'manager');
    const navigation = field(root, 'Navigation links · Label=/path, Label=/path');
    const account = article('Account forms', root);
    account.append(
        node(
            'p',
            'The account page appears at your dashboard URL followed by /account. Supply local POST handlers from your application. Leave unused forms blank.'
        )
    );
    const row = bar(account),
        forms = {};
    for (const k of ['Login', 'Register', 'Recovery', 'Profile', 'Logout'])
        forms[k] = field(row, k + ' endpoint');
    account.append(
        button('Use LPHP Accounts routes', async () => {
            const runtime = await api('inspect');
            const paths = {
                Login: '/accounts/sign-in',
                Register: '/accounts/register',
                Recovery: '/accounts/password/forgot',
                Profile: '/accounts/me',
                Logout: '/accounts/me/sign-out',
            };
            if (!runtime.routes.some((r) => r.path === paths.Login))
                throw Error('Enable the Accounts starter and run its migrations before using this preset.');
            for (const [form, path] of Object.entries(paths)) forms[form].value = path;
            message(
                'Accounts returns JSON. Enable public registration and configure email before using Register and Recovery.'
            );
        })
    );
    const board = article('Data and logic', root);
    board.append(
        node(
            'p',
            'Pin queries in Query builder. Each selected widget runs once per page. Steps run for each returned row in order. Use a field key, a number or text starting with " as the second value. Keep and Exclude compare for equality. Templates receive rows, record and count.'
        )
    );
    board.append(button('Open Query builder', () => tool('Query builder')));
    const selected = [];
    for (const w of widgets) {
        const box = article(w.title, board),
            top = bar(box);
        const include = field(top, 'Publish widget', false, null, 'checkbox');
        const view = field(top, 'Render with template', '', ['', ...library.views.map((x) => x.ref)]);
        const keys = [...w.plan.columns.map((k) => k.replaceAll('.', '_'))];
        if (w.plan.aggregate || w.plan.operation) keys.push(w.plan.aggregate || 'calculated');
        box.append(node('p', 'Available fields · ' + keys.join(', ')));
        const steps = [],
            list = node('div');
        const draw = orderedRows(list, steps, (row, s, i) => {
            const bind = (label, key, options) => {
                const input = field(row, label, s[key], options);
                input.oninput = () => (s[key] = input.value);
                if (key === 'out') input.onchange = draw;
            };
            bind('Left field', 'left', [
                ...keys,
                ...steps
                    .slice(0, i)
                    .filter((x) => !['Keep', 'Exclude'].includes(x.op))
                    .map((x) => x.out),
            ]);
            bind('Action', 'op', ['+', '-', '*', '/', '=', '>', '<', 'Keep', 'Exclude']);
            bind('Second value', 'right');
            bind('Output variable', 'out');
            bind('If true', 'yes');
            bind('Otherwise', 'no');
        });
        box.append(
            list,
            button('Add logic step', () => {
                steps.push({
                    left: keys.at(-1),
                    op: '*',
                    right: '1',
                    out: 'result' + (steps.length + 1),
                    yes: 'Yes',
                    no: 'No',
                });
                draw();
            })
        );
        selected.push(() => (include.checked ? { ...w, view: view.value, steps } : null));
    }
    const read = () => ({
        path: path.value,
        title: title.value,
        role: role.value,
        forms: Object.fromEntries(
            Object.entries(forms)
                .filter(([, v]) => v.value)
                .map(([k, v]) => [k, v.value])
        ),
        links: Object.fromEntries(
            navigation.value
                .split(',')
                .filter(Boolean)
                .map((s) => s.split('=').map((v) => v.trim()))
        ),
        widgets: selected.map((fn) => fn()).filter(Boolean),
    });
    const simulation = article('Application simulator', root),
        controls = bar(simulation),
        actor = field(controls, 'Simulated role', 'manager'),
        output = node('div');
    simulation.append(
        node(
            'p',
            'Uses local query results. A simulated role only changes this preview. Publishing grants that role access to all matching rows.'
        ),
        output
    );
    controls.append(
        button('Simulate dashboard', async () => {
            output.replaceChildren();
            const portal = read(),
                result = await api('simulatePortal', {
                    role: actor.value,
                    portal,
                });
            output.append(node('h3', result.allowed ? 'Access granted' : 'Access denied'));
            if (!result.allowed) return;
            for (const [i, rows] of result.cards.entries()) {
                const w = portal.widgets[i],
                    card = article(w.title, output);
                grid(card, rows, false);
                if (w.view) {
                    const { html } = await api('previewLayout', {
                        layout: w.view,
                        sample: {
                            rows,
                            record: rows[0] || {},
                            count: rows.length,
                        },
                    });
                    const frame = node('iframe');
                    frame.sandbox = '';
                    frame.title = w.title;
                    frame.srcdoc = html;
                    card.append(frame);
                }
            }
        })
    );
    bar(
        root,
        button('Review application module', async () => {
            const name = module.value;
            const portal = read();
            const routes = (await api('inspect')).routes;
            for (const address of [portal.path, portal.path + '/account']) {
                if (routes.some((r) => r.method === 'GET' && r.path === address))
                    throw Error(
                        'A GET route already exists at ' + address + '. Choose another dashboard URL.'
                    );
            }
            return generate(
                {
                    module: name,
                    qualified: true,
                    kind: 'module',
                    parts: [],
                    portal,
                },
                () => {
                    panel.replaceChildren();
                    const ready = article('Application module created');
                    bar(
                        ready,
                        button('Download module ZIP', () => exportZip(name)),
                        button('Open module', () => openModule(name))
                    );
                }
            );
        })
    );
    const journey = article('Simulate a records workflow');
    journey.append(
        button('Load journey simulator', async (e) => {
            await journeySimulator(journey, library.screens);
            e.target.remove();
        })
    );
    if (!library.screens.length)
        journey.replaceChildren(node('p', 'Build a records screen to simulate its workflows.'));
}

function projectChanges(parent, input) {
    const box = article('Replace literal text across sources', parent);
    const replacement = field(box, 'Replacement');
    box.append(
        node(
            'p',
            'Review each module or shared template directory independently. Migrations, identity files and module blueprints stay unchanged.'
        )
    );
    const list = node('div');
    box.append(
        button('Find replacements', async () => {
            list.replaceChildren();
            const find = input.value;
            if (!find) throw Error('Enter text to find.');
            for (const module of [...project.modules, '@templates']) {
                if (!list.isConnected) return;
                const data = {
                    kind: 'replaceSources',
                    module,
                    find,
                    replacement: replacement.value,
                };
                try {
                    const { files } = await api('generate', data);
                    list.append(
                        button('Review ' + module + ' · ' + Object.keys(files).length + ' files', () =>
                            generate(data, () => tool('Search'))
                        )
                    );
                } catch (e) {
                    if (!['No changes to apply.', 'Choose a local source directory.'].includes(e.message))
                        list.append(node('p', module + ' · ' + e.message));
                }
            }
            if (!list.children.length) list.append(node('p', 'No editable matches.'));
        }),
        list
    );
}

async function gitSelection(box, module) {
    const { paths } = await api('selectCommit', { module });
    if (!paths.length) return;
    const section = article('Local commit', box);
    section.append(
        node(
            'p',
            'Commit the full working copy of selected tracked files. Other files keep their staged state. Stage new files in Git first.'
        )
    );
    const checks = paths.map((p) => field(section, p, false, null, 'checkbox'));
    const msg = field(section, 'Commit message'),
        out = node('div');
    section.append(
        button('Review commit', async () => {
            out.replaceChildren();
            const data = {
                module,
                selected: paths.filter((_, i) => checks[i].checked),
                message: msg.value,
            };
            const { diff, apply } = await api('selectCommit', data);
            out.append(
                node('strong', data.message),
                node('pre', diff),
                button('Commit reviewed files locally', async () => {
                    const result = await api('selectCommit', {
                        ...data,
                        apply,
                    });
                    await tool('Git');
                    message(result.output);
                })
            );
        }),
        out
    );
    section.oninput = () => out.replaceChildren();
}

function sourceOrganizer(box) {
    const module = chooseModule(box),
        row = bar(box),
        from = field(row, 'Move file or folder'),
        to = field(row, 'New path'),
        tree = node('div');
    box.append(
        node(
            'p',
            'Drag a file or folder onto its destination or type a new path. Moves affect source files only. Check namespaces and references after moving.'
        ),
        tree
    );
    const draw = () => {
        tree.replaceChildren();
        from.value = to.value = '';
        const files = index.catalog[module.value]?.files || [];
        const folders = new Set(['']);
        for (const path of files) {
            const parts = path.split('/');
            parts.pop();
            while (parts.length) {
                folders.add(parts.join('/'));
                parts.pop();
            }
        }
        const list = bar(tree);
        for (const path of [...folders, ...files]) {
            const control = button(
                (folders.has(path) ? '▸ ' : '') + (path || 'Root'),
                () => (from.value = path)
            );
            control.draggable = !!path;
            control.ondragstart = (e) => e.dataTransfer.setData('application/x-source', path);
            if (folders.has(path)) {
                control.ondragover = (e) => e.preventDefault();
                control.ondrop = (e) => {
                    e.preventDefault();
                    const item = e.dataTransfer.getData('application/x-source');
                    if (!item) return;
                    from.value = item;
                    to.value = [path, item.split('/').at(-1)].filter(Boolean).join('/');
                };
            }
            list.append(control);
        }
    };
    module.onchange = draw;
    draw();
    row.append(
        button('Review move', () =>
            generate(
                {
                    kind: 'moveSources',
                    module: module.value,
                    from: from.value,
                    to: to.value,
                },
                () => tool('Workspace')
            )
        )
    );
}

async function projectWorkspace() {
    await updateIndex();
    sourceOrganizer(article('File organizer'));
    const graph = article('Module graph');
    const links = Object.entries(index.catalog).flatMap(([m, info]) =>
        Object.keys(info.dependencies || {}).map((to) => ({
            from: project.ids[m],
            to,
        }))
    );
    if (links.length)
        relationshipMap(graph, links, (id) => {
            const target = project.modules.find((m) => project.ids[m] === id);
            if (target) return openModule(target);
        });
    else graph.append(node('p', 'No declared dependencies.'));
    const views = (await api('viewLibrary')).views;
    grid(
        article('Template usage'),
        views.map((v) => ({
            template: v.ref,
            includes: v.uses,
            usedBy: views.filter((x) => x.uses.includes(v.ref)).map((x) => x.ref),
        }))
    );
}

function sourceKey(module, file) {
    return 'studio.draft.' + project.workspace + '/' + module + '/' + file;
}
function keepDraft() {
    if (!project || !current || !file || $('editor').hidden) return;
    try {
        const key = sourceKey(current, file);
        if (dirty()) sessionStorage.setItem(key, JSON.stringify({ hash, text: code.value }));
        else sessionStorage.removeItem(key);
    } catch {
        message('The browser could not store a recovery copy.', true);
    }
}

function blueprintLibrary(box, group, engine, items, add, list) {
    const scope = 'application.starters',
        pick = field(box, 'Application blueprints', '', []);
    async function load() {
        const { items } = await api('sharedDrafts', { scope });
        pick.replaceChildren(...items.map((x) => new Option(x.label, x.id)));
    }
    bar(
        box,
        button('Save application blueprint', async () => {
            const data = {
                group: group.value,
                engine: engine.value,
                members: items.map((m) =>
                    Object.fromEntries(Object.entries(m).map(([k, v]) => [k, v.value]))
                ),
            };
            await api('sharedDrafts', { scope, label: group.value, data });
            await load();
        }),
        button('Load application blueprint', async () => {
            if (!pick.value) throw Error('Save an application first.');
            const { data } = await api('sharedDrafts', {
                scope,
                id: pick.value,
            });
            if (!confirm('Replace the application draft with ' + data.group + '?')) return;
            group.value = data.group;
            engine.value = data.engine;
            items.length = 0;
            list.replaceChildren();
            for (const m of data.members) {
                add(m.preset, m.name);
                items.at(-1).roles.value = m.roles;
                items.at(-1).requires.value = m.requires;
            }
        })
    );
    run(load)();
}

async function journeySimulator(parent, screens) {
    if (!screens.length) return;
    const box = article('Workflow journey', parent);
    const owner = field(box, 'Records screen', screens[0], screens);
    const state = node('textarea'),
        list = node('div'),
        output = node('div'),
        steps = [];
    state.setAttribute('aria-label', 'Starting record JSON');
    state.rows = 5;
    const runtime = await api('inspect');
    let model;
    const actions = () => [
        'View',
        'Create',
        'Update',
        ...(model.screen?.rules || []).filter((r) => r.event === 'button').map((r) => 'Action · ' + r.label),
    ];
    const draw = orderedRows(list, steps, (row, item) => {
        const role = field(row, 'Acting role', item.role, ['', ...runtime.roles]);
        role.options[0].textContent = 'Guest';
        role.onchange = () => (item.role = role.value);
        const action = field(row, 'Journey event', item.action, actions());
        action.onchange = () => (item.action = action.value);
    });
    function add() {
        steps.push({ role: runtime.roles[0] || '', action: 'View' });
        draw();
    }
    const load = async () => {
        const module = owner.value;
        const result = await api('read', { module, file: 'builder.json' });
        if (owner.value !== module) return;
        model = JSON.parse(result.content);
        state.value = JSON.stringify(
            Object.fromEntries(model.fields.map((f) => [f.name, f.default ?? ''])),
            null,
            2
        );
        steps.length = 0;
        output.replaceChildren();
        add();
    };
    owner.onchange = run(load);
    await load();
    box.append(
        node(
            'p',
            'Start with sample values and change roles between steps. This checks declared capabilities and rule conditions without dispatching requests, validating forms or delivering effects.'
        ),
        state,
        list
    );
    bar(
        box,
        button('Add journey step', add),
        button('Simulate workflow', () => {
            const record = JSON.parse(state.value);
            const trace = [];
            for (const { role, action } of steps) {
                const method = action === 'View' ? 'get' : action === 'Create' ? 'post' : 'put';
                const permission =
                    model.table +
                    '.' +
                    (model.split ? { get: 'view', post: 'create', put: 'update' }[method] : 'manage');
                const changes = [];
                const rules = (model.screen?.rules || []).filter((r) =>
                    r.event === 'button'
                        ? action === 'Action · ' + r.label
                        : ['Create', 'Update'].includes(action) &&
                          ['save', action.toLowerCase()].includes(r.event)
                );
                const allowed =
                    (model.methods || ['get', 'put', 'post']).includes(method) &&
                    runtime.grants[role]?.some(
                        (g) =>
                            g === permission ||
                            g === '*' ||
                            (g.endsWith('.*') && permission.startsWith(g.slice(0, -1)))
                    );
                if (allowed)
                    for (const r of rules) {
                        if (r.role && r.role !== role) continue;
                        const v = String(record[r.when] ?? '');
                        const match =
                            !r.when ||
                            (r.comparison === 'is not'
                                ? v !== r.equals
                                : r.comparison === 'above'
                                  ? v !== '' && +v > +r.equals
                                  : r.comparison === 'below'
                                    ? v !== '' && +v < +r.equals
                                    : v === r.equals);
                        const next = match ? r.value : r.otherwise;
                        if (next == null || next === '') continue;
                        record[r.target] = next;
                        changes.push(r.target + ' → ' + next);
                    }
                trace.push({
                    role: role || 'Guest',
                    action,
                    permission,
                    result: !allowed
                        ? 'No declared grant or route'
                        : changes.join(', ') || 'No field changes',
                });
            }
            output.replaceChildren();
            grid(output, trace, false);
            output.append(node('pre', JSON.stringify(record, null, 2)));
        })
    );
    box.append(output);
}
