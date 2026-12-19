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
            const unused = changes.filter(
                (c) =>
                    c.status === 'Preserve' &&
                    !['id', 'created_at', 'updated_at', 'deleted_at'].includes(c.column)
            );
            if (unused.length) {
                const row = bar(area),
                    drop = field(row, 'Database-only column', '', ['', ...unused.map((c) => c.column)]),
                    confirmation = field(row, 'Confirm data loss · table.column');
                row.append(
                    dangerButton('Review irreversible drop', () => {
                        if (!drop.value || confirmation.value !== name + '.' + drop.value)
                            throw Error('Type the exact table.column to review a permanent drop.');
                        return generate({
                            kind: 'migration',
                            module: owner,
                            table: name,
                            alter: true,
                            operation: 'drop',
                            column: drop.value,
                            confirmDrop: confirmation.value,
                        });
                    })
                );
            }
            if (additions.length) {
                const pick = node('fieldset');
                pick.append(node('legend', 'Add nullable columns'));
                area.append(pick);
                const inputs = additions.map((f) =>
                    field(pick, f.name + ' · ' + f.type, true, null, 'checkbox')
                );
                function request() {
                    if (module.value !== owner || table.value !== name)
                        throw Error('Compare the new selection first.');
                    const fields = additions.filter((f, i) => inputs[i].checked);
                    if (!fields.length) throw Error('Choose a column to add.');
                    return {
                        kind: 'migration',
                        module: owner,
                        table: name,
                        alter: true,
                        operation: 'add',
                        fields,
                    };
                }
                const plan = node('pre');
                bar(
                    area,
                    button('Preview database SQL', async () => {
                        const sql = await api('simulateMigration', { ...request(), driver: db.driver });
                        plan.textContent = ['Apply', ...sql.up, 'Rollback', ...sql.down].join('\n');
                    }),
                    primaryButton('Review additive migration', () => generate(request()))
                );
                pick.onchange = () => plan.replaceChildren();
                area.append(plan);
            }
        }),
        area
    );
}

function orderedRows(host, items, render, removable = true) {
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
            actionGroup(
                row,
                button('Earlier', () => move(i - 1)),
                button('Later', () => move(i + 1)),
                ...(removable
                    ? [
                          dangerButton('Remove', () => {
                              items.splice(i, 1);
                              draw();
                          }),
                      ]
                    : [])
            );
        });
    }
    draw();
    return draw;
}

async function applicationPages(owner = '') {
    const recovery = owner?.recovery;
    if (recovery) owner = recovery.owner;
    const root = article('Publish a dashboard and account pages');
    const library = await api('viewLibrary');
    await updateIndex();
    const options = project.modules.filter((m) => index.catalog[m]?.files.includes('Http/Portal.php'));
    const edit = field(root, 'Edit published page', owner, ['', ...options]);
    edit.options[0].textContent = 'Create new page';
    edit.onchange = run(() => tool('Application pages', edit.value));
    const opened = owner ? await api('openPortal', { module: owner }) : null;
    const stored = recovery?.portal || opened?.portal;
    if (opened?.custom.length)
        root.append(
            node(
                'p',
                'Custom files are protected. Choose a new module path and URL to create a copy. ' +
                    opened.custom.join(', ')
            )
        );
    const scope = 'analytics.board';
    const latest = (await api('sharedDrafts', { scope })).items[0];
    const pinned = latest ? (await api('sharedDrafts', { scope, id: latest.id })).data.widgets : [];
    if (!root.isConnected) return;
    const widgets = [
        ...(stored?.widgets || []),
        ...pinned.filter(
            (w) =>
                !stored?.widgets.some(
                    (v) => v.title === w.title && JSON.stringify(w.plan) === JSON.stringify(v.plan)
                )
        ),
    ];
    const tables = widgets.length ? (await api('dataView')).tables : {};
    const line = bar(root);
    const module = field(line, 'New module path', owner || 'Reports/Overview'),
        title = field(line, 'Page title', stored?.title || 'Overview'),
        path = field(line, 'Dashboard URL', stored?.path || '/overview'),
        role = field(line, 'Required role', stored?.role || 'manager');
    if (recovery) module.value = recovery.module;
    const navigation = field(
        root,
        'Navigation links · Label=/path, Label=/path',
        Object.entries(stored?.links || {})
            .map(([k, v]) => k + '=' + v)
            .join(', ')
    );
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
        forms[k] = field(row, k + ' endpoint', stored?.forms[k] || '');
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
        const include = field(top, 'Publish widget', !!stored?.widgets.includes(w), null, 'checkbox');
        const view = field(top, 'Render with template', w.view || '', [
            ...new Set(['', w.view || '', ...library.views.map((x) => x.ref)]),
        ]);
        const scopeFields = {};
        const bindRow = bar(box);
        for (const [key, label] of Object.entries({
            owner: 'Current user ID',
            tenant: 'Identity tenant_id',
            filter: 'Exact URL filter',
            detail: 'Record URL key',
        })) {
            const choices = ['', ...(tables[w.plan.table] || []).map((c) => w.plan.table + '.' + c)];
            if (w[key] && !choices.includes(w[key])) choices.push(w[key]);
            scopeFields[key] = field(bindRow, label, w[key] || '', choices);
        }
        const keys = [...w.plan.columns.map((k) => k.replaceAll('.', '_'))];
        if (w.plan.aggregate || w.plan.operation) keys.push(w.plan.aggregate || 'calculated');
        box.append(node('p', 'Available fields · ' + keys.join(', ')));
        const steps = structuredClone(w.steps || []),
            list = node('div');
        const draw = orderedRows(list, steps, (row, s, i) => {
            const bind = (label, key, options) => {
                const input = field(row, label, s[key], options);
                input.oninput = () => (s[key] = input.value);
                if (key === 'out' || key === 'op' || key === 'when')
                    input.onchange = () => {
                        if (key === 'op') {
                            delete s.repeat;
                            delete s.when;
                        }
                        draw();
                    };
                return input;
            };
            const variables = [
                ...keys,
                ...steps
                    .slice(0, i)
                    .filter((x) => !['Keep', 'Exclude'].includes(x.op))
                    .map((x) => x.out),
            ];
            bind('Left field', 'left', variables);
            bind('Action', 'op', ['+', '-', '*', '/', '=', '>', '<', 'Keep', 'Exclude']);
            bind('Second value', 'right');
            if (['Keep', 'Exclude'].includes(s.op)) return;
            bind('Output variable', 'out');
            if (['=', '>', '<'].includes(s.op)) {
                bind('If true', 'yes');
                bind('Otherwise', 'no');
            } else {
                const repeat = field(row, 'Iterations', s.repeat ?? 1, null, 'number');
                repeat.min = 1;
                repeat.max = 36;
                repeat.oninput = () => (s.repeat = Number(repeat.value));
            }
            bind('Run when', 'when', ['', ...variables]).options[0].textContent = 'Every row';
            if (s.when) {
                s.equals ??= '';
                bind('Equals text', 'equals');
                row.append(node('small', 'Otherwise the output keeps the left field.'));
            }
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
        selected.push(() =>
            include.checked
                ? {
                      ...w,
                      view: view.value,
                      steps,
                      ...Object.fromEntries(Object.entries(scopeFields).map(([k, v]) => [k, v.value])),
                  }
                : null
        );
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
    recoveryDraft(
        root,
        'pages.' + owner,
        () => ({ module: module.value, owner, portal: read(), revision: opened?.revision }),
        (saved) => {
            if (saved.revision !== opened?.revision)
                throw Error('The saved page has changed. Open the current version.');
            return tool('Application pages', { recovery: saved });
        }
    );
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
    const examples = {};
    if (widgets.length)
        for (const key of ['owner', 'tenant', 'filter', 'detail'])
            examples[key] = field(controls, 'Sample ' + key);
    examples.name = field(controls, 'Sample display name', 'Alex');
    const device = field(controls, 'Application viewport', 'Desktop', ['Desktop', 'Tablet', 'Phone']);
    const frame = node('iframe');
    frame.title = 'Application page preview';
    frame.sandbox = '';
    frame.className = 'applicationFrame';
    const scroll = node('div');
    scroll.className = 'scroll';
    scroll.append(frame);
    device.onchange = () =>
        (frame.style.width = { Desktop: 1200, Tablet: 768, Phone: 390 }[device.value] + 'px');
    device.onchange();
    let pending = 0;
    async function simulate(account = false) {
        const ticket = ++pending;
        output.replaceChildren();
        const portal = read();
        const result = await api('simulatePortal', {
            account,
            role: actor.value,
            sample: Object.fromEntries(Object.entries(examples).map(([k, v]) => [k, v.value])),
            portal,
        });
        if (ticket !== pending) return;
        output.append(node('h3', result.allowed ? 'Access granted' : 'Access denied'));
        if (!result.allowed) return;
        frame.srcdoc =
            `<!doctype html><meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'none'; base-uri 'none'"><style>body{font:16px system-ui;padding:1rem;color:#192b47}nav,form{display:flex;gap:12px;flex-wrap:wrap}td,th,section,input{padding:8px}table{border-collapse:collapse}td,th{border:1px solid #ccd5e5}</style><main inert>` +
            result.html +
            '</main>';
        output.append(scroll);
        for (const [i, rows] of result.cards.entries())
            grid(article(portal.widgets[i].title, output), rows, false);
        if (!account)
            for (const [label, url] of Object.entries(portal.links)) {
                output.append(
                    button('Inspect ' + label, () => tool('API client', { method: 'GET', path: url }))
                );
            }
    }
    controls.append(
        button('Simulate dashboard', () => simulate()),
        button('Preview account', () => simulate(true)),
        button('Preview guest', () => {
            actor.value = '';
            return simulate(true);
        }),
        button('Preview member', () => {
            actor.value = role.value;
            return simulate();
        })
    );
    simulation.append(
        node(
            'small',
            'Preview navigation uses the controls above. Forms are inactive. Inspect links in the local API client as a guest.'
        )
    );
    root.addEventListener('input', (e) => {
        if (e.target !== device && !output.contains(e.target)) {
            pending++;
            output.replaceChildren();
        }
    });
    bar(
        root,
        primaryButton('Review application module', async () => {
            const name = module.value;
            const portal = read();
            const updating = !!owner && name === owner;
            const routes = (await api('inspect')).routes.filter(
                (r) =>
                    !updating ||
                    r.module !== project.ids[owner] ||
                    ![
                        opened.portal.path,
                        opened.portal.path + '/account',
                        opened.portal.path + '/record/{record}',
                    ].includes(r.path)
            );
            for (const address of [portal.path, portal.path + '/account', portal.path + '/record/{record}']) {
                if (routes.some((r) => r.method === 'GET' && r.path === address))
                    throw Error(
                        'A GET route already exists at ' + address + '. Choose another dashboard URL.'
                    );
            }
            return generate(
                {
                    module: name,
                    qualified: true,
                    kind: updating ? 'updatePortal' : 'module',
                    revision: opened?.revision,
                    parts: [],
                    portal,
                },
                () => {
                    panel.replaceChildren();
                    const ready = article(
                        updating ? 'Application module updated' : 'Application module created'
                    );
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

function projectChanges(parent, input, whole) {
    const box = article('Replace literal text across sources', parent);
    const replacement = field(box, 'Replacement');
    const selectedScope = field(box, 'Source scope', 'Entire project', [
        'Entire project',
        'Modules',
        'Shared templates',
    ]);
    const manifest = node('div');
    box.append(manifest);
    box.append(
        node(
            'p',
            'Replacements are case sensitive and respect Whole words. Review each module or shared template directory independently. Migrations, identity files and module blueprints stay unchanged.'
        )
    );
    const list = node('div');
    box.append(
        button('Find replacements', async () => {
            list.replaceChildren();
            const find = input.value;
            if (!find) throw Error('Enter text to find.');
            const replacementText = replacement.value,
                exactWord = whole.checked;
            const scopes = [
                ...(selectedScope.value === 'Shared templates' ? [] : project.modules),
                ...(selectedScope.value === 'Modules' ? [] : ['@templates']),
            ];
            const paths = [];
            manifest.replaceChildren();
            for (const module of scopes) {
                if (!list.isConnected) return;
                const data = {
                    kind: 'replaceSources',
                    module,
                    find,
                    replacement: replacementText,
                    whole: exactWord,
                };
                try {
                    const { files } = await api('generate', data);
                    paths.push(...Object.keys(files).map((file) => module + '/' + file));
                    const section = node('details');
                    section.append(node('summary', module + ' · ' + Object.keys(files).length + ' files'));
                    const choices = Object.keys(files).map((file) => [
                        file,
                        field(section, file, true, null, 'checkbox'),
                    ]);
                    manifest.append(section);
                    const review = button('', () =>
                        generate({ ...data, selectedPaths: selection() }, () => tool('Search'))
                    );
                    const selection = () =>
                        choices.filter(([, check]) => check.checked).map(([file]) => file);
                    section.onchange = () => {
                        const count = selection().length;
                        review.textContent = 'Review ' + module + ' · ' + count + ' files';
                        review.disabled = !count;
                    };
                    section.onchange();
                    list.append(review);
                } catch (e) {
                    if (!['No changes to apply.', 'Choose a local source directory.'].includes(e.message))
                        list.append(node('p', module + ' · ' + e.message));
                }
            }
            if (paths.length)
                manifest.prepend(
                    button('Export affected paths · ' + paths.length, () =>
                        download(
                            'studio-refactor.json',
                            new Blob(
                                [
                                    JSON.stringify(
                                        { find, replacement: replacementText, whole: exactWord, paths },
                                        null,
                                        2
                                    ),
                                ],
                                { type: 'application/json' }
                            )
                        )
                    )
                );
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
        primaryButton('Review move', () =>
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

function blueprintLibrary(box, group, engine, items, options, restore) {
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
                ...options(),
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
            restore(data);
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
