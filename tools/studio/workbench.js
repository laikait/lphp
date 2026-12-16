'use strict';
const panel = $('panel');
const tools = {
    Dashboard: '▦',
    'Application builder': '⬡',
    'Application pages': '▤',
    'Query builder': '⌕',
    'Live dashboard': '▥',
    'Scheduled workflows': '◷',
    'Test studio': '✓',
    'Release preparation': '⇧',
    'Visual builder': '✧',
    Search: '⌕',
    Workspace: '▦',
    Templates: '▧',
    Media: '▣',
    Dependencies: '⇢',
    Git: '⑂',
    Backups: '↶',
    Database: '▤',
    Routes: '⇄',
    'Workflow runs': '↻',
    Documentation: '☷',
    Documents: '▧',
    Operations: '◷',
    Integrations: '⇆',
    'API client': '↗',
    Permissions: '◇',
    Translations: '文',
    Inspector: '◎',
    Cache: '◫',
    Commands: '›_',
    Tests: '✓',
    Logs: '≡',
    'Project settings': '⚙',
    Extensions: '◇',
    Packages: '⬡',
};
for (const [name, icon] of Object.entries(tools)) {
    const b = button(name, () => tool(name));
    b.prepend(node('span', icon));
    b.dataset.tool = name;
    $('tools').append(b);
}
setExperience();
function theme(value) {
    document.documentElement.dataset.theme = value;
    localStorage.setItem('studioTheme', value);
    code.theme();
}
theme(localStorage.getItem('studioTheme') || 'light');
$('theme').onclick = () => theme(document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark');
function article(title, parent = panel) {
    const el = node('article');
    if (title) el.append(node('h2', title));
    parent.append(el);
    return el;
}
function bar(parent, ...items) {
    const el = node('div');
    el.className = 'bar';
    el.append(...items);
    parent.append(el);
    return el;
}
function grid(parent, rows, filter = true) {
    const wrap = node('div');
    wrap.className = 'scroll';
    if (!rows.length) {
        parent.append(node('p', 'No entries.'));
        return;
    }
    const table = node('table');
    const keys = Object.keys(rows[0]);
    const head = table.createTHead().insertRow();
    for (const key of keys) head.append(node('th', key));
    const body = table.createTBody();
    for (const row of rows) {
        const tr = body.insertRow();
        for (const key of keys) {
            const value = row[key];
            const cell = tr.insertCell();
            if (value instanceof Node) cell.append(value);
            else
                cell.textContent =
                    value == null ? '—' : typeof value === 'object' ? JSON.stringify(value) : String(value);
        }
    }
    if (filter) {
        const filterBox = field(parent, 'Filter entries');
        filterBox.oninput = () => {
            for (const tr of body.rows)
                tr.hidden = !tr.textContent.toLowerCase().includes(filterBox.value.toLowerCase());
        };
    }
    wrap.append(table);
    parent.append(wrap);
}
async function updateIndex() {
    index = await api('index');
    window.studioSymbols = [...new Set(index.symbols.map((s) => s.name))];
}
function chooseModule(parent) {
    return field(parent, 'Module', current || project.modules[0], project.modules);
}
async function component(module, kind) {
    await openModule(module);
    $('kind').value = kind;
    build(false);
}
async function dashboard() {
    const cards = node('div');
    cards.className = 'cards';
    panel.append(cards);
    function card(text, count, fn) {
        const b = button('', fn);
        b.className = 'card';
        b.append(node('span', text), node('strong', count));
        cards.append(b);
    }
    const all = Object.entries(index.catalog);
    const problems = all.flatMap(([module, details]) =>
        details.problems.map((problem) => ({ module, problem }))
    );
    card('Application modules', all.length, () => tool('Inspector'));
    card(
        'Source files',
        all.reduce((n, [, m]) => n + m.files.length, 0),
        () => palette('files')
    );
    card('Module issues', problems.length, () => tool('Inspector'));
    card('Blueprints', all.filter(([, m]) => m.files.includes('builder.json')).length, () =>
        tool('Packages')
    );
    const cols = node('div');
    cols.className = 'columns';
    panel.append(cols);
    const start = article('Start building', cols);
    start.append(node('p', 'Studio ' + project.studioVersion));
    const tour = node('details');
    tour.append(
        node('summary', 'First project walkthrough'),
        node(
            'p',
            'Start with Orders in the Visual builder. Try create and Fulfill order in the preview, then review the generated files. Apply only in your development checkout. Check pending migrations in Commands before running them.'
        ),
        node(
            'p',
            'For a shared page, open Templates. Choose the project destination, enter client/shop as the folder and home as the view name. Add a heading, preview both desktop and mobile, then review the source.'
        )
    );
    start.append(tour);
    bar(
        start,
        button('New module', () => build(true)),
        button('Visual builder', () => tool('Visual builder')),
        button('CRUD wizard', () => {
            build(true);
            $('preset').value = 'CRUD';
            preset();
        }),
        button('Find file', () => palette('files'))
    );
    const env = article('Development environment', cols);
    env.append(node('p', 'LPHP ' + project.version + '  ·  PHP ' + project.php + '  ·  Local workspace'));
    bar(
        env,
        button('Inspect runtime', () => tool('Inspector')),
        button('Migration status', () => tool('Commands', 'migrate:status'))
    );
    const recentModules = article('Modules');
    grid(
        recentModules,
        [...recent(), ...project.modules.filter((m) => !recent().includes(m))].map((module) => {
            const m = index.catalog[module];
            return {
                module: button(module, () => openModule(module)),
                version: m.version,
                files: m.files.length,
                migrations: m.files.filter((f) => f.startsWith('Database/Migrations/')).length,
                status: m.problems.length ? m.problems.length + ' issues' : 'Checked',
                action: button('Add component', () => component(module, 'http')),
            };
        }),
        all.length > 8
    );
    if (problems.length) grid(article('Problems'), problems, false);
    const cached = sessionStorage.getItem('studioRuntime');
    if (cached) {
        const snapshot = JSON.parse(cached);
        env.append(
            node(
                'p',
                'Last inspection · ' +
                    snapshot.routes +
                    ' routes · ' +
                    snapshot.connections +
                    ' connections · ' +
                    snapshot.services +
                    ' services'
            )
        );
    }
}
async function tool(name, option) {
    cacheTab();
    show('panel', name, 'Studio / ' + (name === 'Dashboard' ? 'Overview' : 'Developer tools'));
    panel.replaceChildren();
    for (const tab of $('tools').children) tab.classList.toggle('selected', tab.dataset.tool === name);
    if (name === 'Dashboard' || name === 'Inspector' || name === 'Database' || name === 'Routes')
        await updateIndex();
    if ($('title').textContent !== name) return;
    if (name === 'Application builder') return applicationBuilder();
    if (name === 'Application pages') return applicationPages();
    if (name === 'Scheduled workflows') return batchBuilder();
    if (name === 'Query builder' || name === 'Live dashboard') return analytics(name === 'Live dashboard');
    if (name === 'Test studio') return testStudio();
    if (name === 'Release preparation') return prepareRelease();
    if (name === 'Dashboard') return dashboard();
    if (name === 'Visual builder') return visualBuilder(option);
    if (name === 'Workflow runs') return workflowRuns();
    if (name === 'Documents') return documentsStudio();
    if (name === 'Operations') return operationsStudio();
    if (name === 'Documentation') return moduleManual();
    if (name === 'Integrations') return integrationBuilder();
    if (name === 'Media') return mediaManager();
    if (name === 'Templates') return viewDesigner(option);
    if (name === 'Git' || name === 'Backups') return moduleHistory(name === 'Git');
    if (name === 'Dependencies') {
        await updateIndex();
        return dependencyManager((await api('viewLibrary')).views);
    }
    if (name === 'Workspace') return projectWorkspace();
    if (name === 'Search') {
        const box = article('Search application modules');
        const input = field(box, 'Find text');
        const output = article('Matches');
        const search = run(async () => {
            const { matches } = await api('search', { query: input.value });
            output.replaceChildren(node('h2', matches.length + ' matches · first 250'));
            grid(
                output,
                matches.map(({ module, file, line, text }) => ({
                    source: button(module + '/' + file + ' · ' + line, () => openModule(module, file, line)),
                    text,
                })),
                false
            );
        });
        input.onkeydown = (e) => {
            if (e.key === 'Enter') search();
        };
        box.append(button('Search', search));
        projectChanges(box,input);
        input.focus();
        return;
    }
    if (name === 'Commands' || name === 'Tests') return commands(name, option);
    if (name === 'Project settings') return projectDefaults();
    if (name === 'Extensions') return extensionPanel();
    if (name === 'Packages') return packages();
    if (name === 'Translations') return translations();
    if (name === 'Database') return database();
    if (name === 'API client') return client(option);
    if (name === 'Cache') {
        const box = article('Cache files');
        bar(
            box,
            ...['cache:clear', 'cache:warm', 'cache:rebuild'].map((cmd) =>
                button(cmd, () => tool('Commands', cmd))
            )
        );
        const data = await api('cache');
        box.append(node('p', 'Up to 500 local files in system/Cache. Contents stay private.'));
        grid(box, data.files);
        return;
    }
    if (name === 'Logs') {
        const box = article('Local application logs');
        const first = await api('logs');
        if (!first.files.length) {
            box.append(node('p', 'No logs in system/Logs.'));
            return;
        }
        const file = field(box, 'Log file', first.files[0], first.files);
        const query = field(box, 'Filter lines');
        const output = node('pre');
        let text = first.output;
        const filter = () =>
            (output.textContent = text
                .split('\n')
                .filter((line) => line.toLowerCase().includes(query.value.toLowerCase()))
                .join('\n'));
        query.oninput = filter;
        const read = run(async () => {
            text = (await api('logs', { file: file.value })).output;
            filter();
            output.scrollTop = output.scrollHeight;
        });
        file.onchange = read;
        box.append(button('Refresh', read), output);
        filter();
        output.scrollTop = output.scrollHeight;
        return;
    }
    if (name === 'Permissions') {
        const box = article('Access declarations');
        const module = chooseModule(box);
        bar(
            box,
            button('New capability or role', () => component(module.value, 'permission')),
            button('Edit module.php', () => openModule(module.value))
        );
        roleMatrix(box, module, await api('inspect'));
        const result = await api('command', { command: 'auth:access' });
        box.append(node('pre', result.output));
        return;
    }
    if (name === 'Routes') {
        const box = article('Route builder');
        const module = chooseModule(box);
        bar(
            box,
            button('Add route and handler', () => component(module.value, 'route')),
            button('Open module.php', () => openModule(module.value)),
            button('Export OpenAPI', () => tool('Commands', 'openapi:export'))
        );
    } else {
        const info = article('Dependencies and module checks');
        const rows = Object.entries(index.catalog).map(([m, meta]) => ({
            module: button(m, () => openModule(m)),
            id: project.ids[m],
            version: meta.version,
            requires:
                Object.entries(meta.dependencies)
                    .map(([id, v]) => '→ ' + id + ' ' + v)
                    .join('  ') || 'None',
            customized: meta.customized?.join(', ') || '—',
            problems: meta.problems.join(' · ') || '—',
        }));
        grid(info, rows, false);
        const dependencies = Object.entries(index.catalog).flatMap(([module, meta]) =>
            Object.keys(meta.dependencies).map((target) => ({ from: project.ids[module], to: target }))
        );
        if (dependencies.length)
            relationshipMap(info, dependencies, (name) =>
                openModule(
                    project.modules.find(
                        (m) => project.ids[m] === name || project.identities[m]?.aliases.includes(name)
                    ) || name
                )
            );
    }
    const runtime = await api('inspect');
    if ($('title').textContent !== name) return;
    sessionStorage.setItem(
        'studioRuntime',
        JSON.stringify({
            routes: runtime.routes.length,
            connections: runtime.connections.length,
            services: runtime.services.length,
        })
    );
    if (name === 'Routes') {
        const listeners = article('Request lifecycle hooks');
        grid(
            listeners,
            runtime.hooks.filter((h) => h.event.startsWith('dispatch.') || h.event.startsWith('request.')),
            false
        );
        grid(
            article('Registered routes'),
            runtime.routes.map((r) => {
                const owner = project.modules.find((m) => project.ids[m] === r.module);
                const actions = node('div');
                actions.className = 'bar';
                actions.append(button('Test', () => tool('API client', r)));
                if (owner && index.catalog[owner]?.managedRoutes.includes(r.name)) {
                    actions.append(
                        button('Edit', async () => {
                            await component(owner, 'route');
                            editingRoute = r.name;
                            $('name').value = r.name;
                            for (const [key, control] of Object.entries(registration)) {
                                if (control.type === 'checkbox') control.checked = !!r[key];
                                else control.value = r[key] ?? '';
                            }
                            $('registration').append(
                                button('Review removal', () => generate({ ...draft(), remove: true }))
                            );
                        })
                    );
                } else if (owner) actions.append(button('Source', () => openModule(owner)));
                return { ...r, action: actions };
            })
        );
        return;
    }
    const box = article('Runtime registry');
    const list = node('div');
    function showList(key) {
        list.replaceChildren();
        grid(list, runtime[key]);
    }
    bar(
        box,
        ...['hooks', 'filters', 'services', 'routes'].map((k) =>
            button(k + ' · ' + runtime[k].length, () => showList(k))
        )
    );
    box.append(list);
    showList('hooks');
}
async function commands(name, selected) {
    const tests = name === 'Tests';
    const box = article(tests ? 'PHPUnit' : 'Laika console');
    const options = tests
        ? ['test:module', 'test']
        : [...project.commands.read, ...project.commands.write.filter((k) => !k.startsWith('test'))];
    const cmd = field(box, tests ? 'Test suite' : 'Command', selected || options[0], options);
    const owner = chooseModule(box);
    const output = node('pre', 'Ready');
    const description = node('p');
    const sync = () => {
        owner.parentElement.hidden = !['db:seed', 'test:module'].includes(cmd.value);
        description.textContent =
            {
                migrate: 'Runs all pending migrations on the default connection.',
                'migrate:rollback': 'Reverses the entire last batch and may permanently remove data.',
                'db:seed': 'Runs every seeder in the selected module.',
                test: 'Runs the entire project test suite.',
                'test:module': 'Runs Tests/ in the selected module.',
            }[cmd.value] || '';
    };
    cmd.onchange = sync;
    sync();
    const submit = button('Run', async () => {
        const command = cmd.value;
        const module = owner.parentElement.hidden ? '' : owner.value;
        if (
            project.commands.write.includes(command) &&
            !confirm(
                'Run ' +
                    command +
                    ' ' +
                    module +
                    '? ' +
                    description.textContent +
                    ' This can change your local project or database.'
            )
        )
            return;
        submit.disabled = true;
        output.textContent = 'Running…';
        try {
            const result = await api('command', { command, module, confirm: command });
            output.textContent = 'Exit ' + result.exit + ' · ' + result.ms + ' ms\n\n' + result.output;
        } finally {
            submit.disabled = false;
        }
    });
    box.append(description);
    if (tests)
        bar(
            box,
            submit,
            button('Generate module test', () => component(owner.value, 'test'))
        );
    else
        bar(
            box,
            submit,
            ...['migrate --pretend', 'migrate:status', 'db:seed', 'cache:clear'].map((k) =>
                button(k, () => {
                    cmd.value = k;
                    sync();
                })
            )
        );
    box.append(output);
    if (selected && project.commands.read.includes(selected)) submit.click();
}
async function database() {
    const box = article('Schema explorer');
    const module = chooseModule(box);
    bar(
        box,
        button('New migration', () => component(module.value, 'migration')),
        button('Pending SQL', () => tool('Commands', 'migrate --pretend')),
        button('History', () => tool('Commands', 'migrate:status'))
    );
    const db = await api('database');
    if ($('title').textContent !== 'Database') return;
    const names = Object.keys(db.tables);
    if (!names.length) {
        box.append(node('p', 'No tables on the default connection.'));
        return;
    }
    const table = field(box, db.driver + ' · table', names[0], names);
    schemaSync(box, db, table, module);
    const output = article('Columns');
    let page = 0;
    const rows = article('Records · selected columns');
    const browse = run(async () => {
        const data = await api('database', { table: table.value, page });
        rows.replaceChildren(node('h2', 'Page ' + (page + 1)));
        grid(rows, data.rows);
        bar(
            rows,
            button('Previous', () => {
                if (page) {
                    page--;
                    return browse();
                }
            }),
            button('Next', () => {
                if (data.rows.length === 25) {
                    page++;
                    return browse();
                }
            })
        );
    });
    function columns() {
        page = 0;
        rows.replaceChildren(button('Browse records', browse));
        const cols = db.tables[table.value];
        output.replaceChildren(node('h2', 'Columns'));
        grid(output, cols, false);
        schemaTools(output, db, module, table);
        bar(
            output,
            button('Alter table', async () => {
                const name = table.value;
                await component(module.value, 'migration');
                $('table').value = name;
                $('alter').checked = true;
                $('operation').value = 'rename';
                $('oldColumn').value = cols.find((c) => c.name !== 'id')?.name || '';
                sync();
            }),
            button('Import into visual builder', () => importRecordScreen(db, table.value)),
            button('Build from table', () => {
                if (!cols.some((c) => c.name === 'id'))
                    throw new Error('An auto-incrementing id column is required.');
                const fields = cols
                    .filter((c) => !['id', 'created_at', 'updated_at', 'deleted_at'].includes(c.name))
                    .map((c) => ({
                        ...c,
                        default: '',
                        references:
                            db.relations
                                .find((r) => r.from === table.value + '.' + c.name)
                                ?.to.split('.')[0] || '',
                    }));
                blueprint({
                    module: table.value
                        .split('_')
                        .map((w) => w[0].toUpperCase() + w.slice(1))
                        .join(''),
                    table: table.value,
                    fields,
                    existing: true,
                    timestamps: ['created_at', 'updated_at'].every((name) =>
                        cols.some((c) => c.name === name)
                    ),
                    soft: cols.some((c) => c.name === 'deleted_at'),
                });
                message(
                    'Review inferred types, defaults and relationships. The existing table will be reused.'
                );
            }),
            button('Compare blueprint', async () => {
                const bp = JSON.parse(
                    (await api('read', { module: module.value, file: 'builder.json' })).content
                );
                const all = new Set([...cols.map((c) => c.name), ...bp.fields.map((c) => c.name)]);
                grid(
                    output,
                    [...all].map((column) => ({
                        column,
                        database: cols.find((c) => c.name === column)?.sql,
                        blueprint: bp.fields.find((c) => c.name === column)?.type,
                    })),
                    false
                );
            })
        );
    }
    table.onchange = columns;
    columns();
    const map = article('Relationships');
    tableDiagram(map, db, module, (name) => {
        table.value = name.split('.')[0];
        columns();
        output.scrollIntoView();
    });
}
function client(route) {
    const box = article('Local request and query profiler');
    box.append(
        node(
            'p',
            'Dispatch a guest request through LPHP. Normal route permissions and CSRF checks apply. No external URLs.'
        )
    );
    const method = field(box, 'Method', route?.method || 'GET', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
    const path = field(box, 'Path', route?.path || '/health');
    const body = node('textarea');
    body.value = route?.body || '{}';
    body.setAttribute('aria-label', 'JSON body');
    const result = article('Response');
    runtimePanel(box, path);
    box.append(
        body,
        button('Send request', async () => {
            if (body.value) JSON.parse(body.value);
            if (
                method.value !== 'GET' &&
                !confirm(
                    'Dispatch ' + method.value + ' ' + path.value + '? This may modify application data.'
                )
            )
                return;
            const res = await api('request', {
                method: method.value,
                path: path.value,
                body: body.value,
                confirm: 'request',
            });
            let text = res.body;
            try {
                text = JSON.stringify(JSON.parse(text), null, 2);
            } catch {}
            result.replaceChildren(
                node('h2', res.status + ' · ' + res.ms + ' ms · ' + res.type),
                node('pre', text),
                node('h2', res.queries.length + ' queries')
            );
            profile(result, res);
            grid(result, res.queries, false);
        })
    );
}
async function translations() {
    const box = article('Translation manager');
    const module = chooseModule(box);
    const target = node('div');
    box.append(target);
    const load = run(async () => {
        const { languages } = await api('languages', { module: module.value });
        target.replaceChildren();
        const locale = field(target, 'Locale', 'en');
        const list = node('div');
        const entries = new Map();
        function add(key = '', value = '') {
            const row = bar(list);
            const k = field(row, 'Key', key),
                v = field(row, 'Translation', value);
            entries.set(row, [k, v]);
            row.append(
                button('Remove', () => {
                    entries.delete(row);
                    row.remove();
                })
            );
        }
        function populate() {
            entries.clear();
            list.replaceChildren();
            const values = languages[locale.value] || {};
            for (const key of new Set(Object.values(languages).flatMap((v) => Object.keys(v))))
                add(key, values[key] || '');
        }
        locale.onchange = populate;
        bar(
            target,
            ...Object.keys(languages).map((l) =>
                button(l, () => {
                    locale.value = l;
                    populate();
                })
            )
        );
        target.append(
            node('p', 'Empty entries show missing translations. Changing locale reloads the saved values.'),
            list
        );
        populate();
        bar(
            target,
            button('Add key', () => add()),
            button('Review translation', () => {
                const values = Object.fromEntries([...entries.values()].map(([k, v]) => [k.value, v.value]));
                if (Object.keys(values).length !== entries.size)
                    throw new Error('Duplicate translation key.');
                return generate({ kind: 'translation', module: module.value, locale: locale.value, values });
            })
        );
    });
    module.onchange = load;
    await load();
}
async function exportZip(module) {
    const { archive, manifest } = await api('export', { module });
    download(
        module.replace('/', '-') + '-' + manifest.version + '.zip',
        new Blob([Uint8Array.from(atob(archive), (c) => c.charCodeAt(0))], { type: 'application/zip' })
    );
}
function packages() {
    const box = article('Source packages');
    const module = chooseModule(box);
    box.append(
        node(
            'p',
            'Packages include supported UTF-8 sources only. Review third-party PHP before installing. Upgrades keep extra files and preserve existing migrations.'
        )
    );
    bar(
        box,
        button('Export ZIP', () => exportZip(module.value)),
        button('Duplicate', () => {
            build(true);
            $('preset').value = 'Duplicate';
            preset();
            $('copy').value = module.value;
        })
    );
    const groups = [
        ...new Set(
            project.modules.flatMap((path) =>
                path
                    .split('/')
                    .slice(1)
                    .map((_, idx) =>
                        path
                            .split('/')
                            .slice(0, idx + 1)
                            .join('/')
                    )
            )
        ),
    ];
    if (groups.length) {
        const row = bar(box),
            group = field(row, 'Group', groups[0], groups);
        row.append(
            button('Export group ZIP', async () => {
                const { archive } = await api('exportGroup', { group: group.value });
                download(
                    group.value.replaceAll('/', '-') + '.zip',
                    new Blob([Uint8Array.from(atob(archive), (c) => c.charCodeAt(0))], {
                        type: 'application/zip',
                    })
                );
            })
        );
    }
    const pick = field(box, 'Studio ZIP', '', null, 'file');
    pick.accept = '.zip';
    const info = node('div');
    box.append(info);
    pick.onchange = run(async () => {
        info.replaceChildren();
        if (pick.files[0].size > 6000000) throw new Error('ZIP size limit is 6 MB.');
        const archive = await new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result.split(',')[1]);
            reader.onerror = reject;
            reader.readAsDataURL(pick.files[0]);
        });
        const { manifest, installed } = await api('package', { archive });
        if (manifest.format === 2) {
            info.append(
                node('p', 'Group · ' + manifest.module),
                button('Review group installation', () => reviewGroup(manifest.module, archive))
            );
            return;
        }
        info.append(
            node('pre', JSON.stringify(manifest, null, 2)),
            button(installed ? 'Review upgrade' : 'Review installation', () =>
                generate({ kind: installed ? 'upgrade' : 'install', module: manifest.module, archive })
            )
        );
    });
    const last = JSON.parse(localStorage.getItem('lastChange') || '{}');
    const id = field(box, 'Change ID to undo', last.revision || '');
    box.append(
        node(
            'p',
            'Undo restores source files only. Roll back applied migrations separately before removing their files.'
        ),
        button('Preview undo', () => generate({ module: module.value, kind: 'undo', revision: id.value }))
    );
}
$('export').onclick = run(() => exportZip(current));
$('databaseStart').onclick = run(() => tool('Database'));
$('zipStart').onclick = run(() => tool('Packages'));
async function palette(mode = 'all', value = '') {
    await updateIndex();
    const options = [];
    if (mode === 'all') {
        options.push(['New module', () => build(true)]);
        for (const name of Object.keys(tools)) options.push([name, () => tool(name)]);
    }
    if (mode === 'symbols') {
        for (const s of index.symbols)
            options.push([
                s.name + ' · ' + s.module + '/' + s.file + ' #' + s.line,
                () => openModule(s.module, s.file, s.line),
            ]);
    } else
        for (const [m, meta] of Object.entries(index.catalog))
            for (const path of meta.files) options.push([m + '/' + path, () => openModule(m, path)]);
    const find = $('find');
    find.value = value;
    find.oninput = () => {
        $('results').replaceChildren(
            ...options
                .filter(([label]) => label.toLowerCase().includes(find.value.toLowerCase()))
                .slice(0, 80)
                .map(([label, action]) =>
                    button(label, () => {
                        $('palette').close();
                        return action();
                    })
                )
        );
    };
    find.onkeydown = (e) => {
        if (e.key === 'Enter') $('results').firstChild?.click();
    };
    find.oninput();
    $('palette').showModal();
    find.focus();
}
$('quick').onclick = run(() => palette());
document.addEventListener(
    'keydown',
    (e) => {
        if (document.querySelector('dialog[open]')) return;
        const k = e.key.toLowerCase();
        if (e.key === 'Escape' && document.body.classList.contains('studioFocus')) {
            focusStudio(false);
            return;
        }
        if (e.key === 'F2') {
            e.preventDefault();
            $('focusStudio').click();
            return;
        }
        if ((e.ctrlKey || e.metaKey) && e.altKey && ['z', 'y'].includes(k)) {
            e.preventDefault();
            e.stopPropagation();
            run(() => travelDesigns(k === 'y' || e.shiftKey))();
            return;
        }
        if ((e.ctrlKey || e.metaKey) && builderKeys && !$('panel').hidden) {
            const edit = e.composedPath()[0];
            if (k === 's') {
                e.preventDefault();
                e.stopPropagation();
                if (edit.matches('input,textarea') || edit.isContentEditable) edit.blur();
                builderKeys.review.click();
                return;
            }
            if (['z', 'y'].includes(k) && !edit.matches('input,textarea,select') && !edit.isContentEditable) {
                e.preventDefault();
                e.stopPropagation();
                builderKeys[k === 'y' || e.shiftKey ? 'redo' : 'undo'].click();
                return;
            }
        }
        if (e.key === 'F12' && !$('editor').hidden) {
            e.preventDefault();
            $('definition').click();
            return;
        }
        if (!(e.ctrlKey || e.metaKey)) return;
        if (['k', 'p', 's'].includes(k) || (e.shiftKey && k === 'f')) {
            e.preventDefault();
            e.stopPropagation();
            if (k === 's') {
                if (dirty()) $('save').click();
            } else if (k === 'f') run(() => tool('Search'))();
            else run(() => palette(k === 'p' ? 'files' : 'all'))();
        }
    },
    true
);
updateLibrary();
run(refresh)();

function relationshipMap(parent, edges, open) {
    if (!edges.length) return;
    const diagram = node('div');
    diagram.className = 'diagram';
    const nodes = new Map();
    const add = (label, side) => {
        const key = side + label;
        if (!nodes.has(key)) {
            const el = button(label, () => open(label));
            el.className = side;
            el.style.gridRow = 1 + [...nodes.values()].filter((n) => n.className === side).length;
            nodes.set(key, el);
            diagram.append(el);
        }
        return nodes.get(key);
    };
    const lines = edges.map((e) => [add(e.from, 'left'), add(e.to, 'right')]);
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    diagram.append(svg);
    parent.append(diagram);
    function draw() {
        svg.replaceChildren();
        for (const [a, b] of lines) {
            const x = a.offsetLeft + a.offsetWidth,
                y = a.offsetTop + a.offsetHeight / 2;
            const x2 = b.offsetLeft,
                y2 = b.offsetTop + b.offsetHeight / 2;
            const mid = (x + x2) / 2;
            const path = document.createElementNS(svg.namespaceURI, 'path');
            path.setAttribute('d', `M${x} ${y} C${mid} ${y} ${mid} ${y2} ${x2} ${y2} m-7 -4 l7 4 -7 4`);
            svg.append(path);
        }
    }
    const watcher = new ResizeObserver(() => {
        if (diagram.isConnected) draw();
        else watcher.disconnect();
    });
    watcher.observe(diagram);
}

function tableDiagram(parent, db, module, open) {
    const names = Object.keys(db.tables);
    const parents = names.filter((name) => db.tables[name].some((c) => c.name === 'id'));
    if (parents.length) {
        const controls = bar(parent);
        const first = field(controls, 'Parent table', parents[0], parents);
        const mode = field(controls, 'Relationship', 'One to many', [
            'One to many',
            'One to one',
            'Many to many',
        ]);
        const second = field(controls, 'Other table', parents[1] || parents[0], parents);
        second.parentElement.hidden = true;
        mode.onchange = () => (second.parentElement.hidden = mode.value !== 'Many to many');
        controls.append(
            button('Draft migration', async () => {
                const pivot = mode.value === 'Many to many';
                if (pivot && first.value === second.value) throw new Error('Choose two different tables.');
                const refs = pivot ? [first.value, second.value] : [first.value];
                await component(module.value, 'migration');
                $('table').value = pivot ? refs.join('_') : '';
                $('fields').replaceChildren();
                for (const name of refs)
                    addField({
                        name: name + '_id',
                        type: 'bigInteger',
                        references: name,
                        index: mode.value === 'One to one' ? 'unique' : 'index',
                    });
                if (pivot) {
                    $('timestamps').checked = false;
                    $('composite').value = refs.map((n) => n + '_id').join(', ');
                    $('unique').checked = true;
                    $('extras').querySelector('details').open = true;
                }
                sync();
                $('table').focus();
            })
        );
        parent.append(
            node(
                'p',
                'Draft a new child table or a junction table. Check that each referenced id is compatible with bigInteger.'
            )
        );
    }
    parent.append(
        node(
            'p',
            'Drag table headers or use arrow keys to arrange tables. Select a column to inspect its table.'
        )
    );
    const viewport = node('div'),
        board = node('div');
    viewport.className = 'diagramViewport';
    board.className = 'diagramBoard';
    viewport.append(board);
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    board.append(svg);
    const ports = new Map(),
        cards = [];
    const lines = db.relations.map(({ from, to }) => {
        const path = document.createElementNS(svg.namespaceURI, 'path');
        svg.append(path);
        return { from, to, path };
    });
    function draw() {
        let width = 0,
            height = 0;
        for (const card of cards) {
            width = Math.max(width, card.offsetLeft + card.offsetWidth + 60);
            height = Math.max(height, card.offsetTop + card.offsetHeight + 36);
        }
        board.style.width = width + 'px';
        board.style.height = height + 'px';
        for (const { from, to, path } of lines) {
            const a = ports.get(from),
                b = ports.get(to);
            if (!a || !b) continue;
            const left = a.parentNode,
                right = b.parentNode;
            const x = left.offsetLeft + left.offsetWidth,
                y = left.offsetTop + a.offsetTop + a.offsetHeight / 2;
            const end = right.offsetLeft > x ? right.offsetLeft : right.offsetLeft + right.offsetWidth;
            const bottom = right.offsetTop + b.offsetTop + b.offsetHeight / 2;
            path.setAttribute(
                'd',
                `M${x} ${y} C${x + 58} ${y},${end + (end === right.offsetLeft ? -58 : 58)} ${bottom},${end} ${bottom}`
            );
        }
    }
    function place(card, x, y) {
        card.style.left = Math.max(0, x) + 'px';
        card.style.top = Math.max(0, y) + 'px';
    }
    function reset() {
        let y = 20;
        cards.forEach((card, i) => {
            if (i && i % 3 === 0) y += Math.max(...cards.slice(i - 3, i).map((c) => c.offsetHeight)) + 32;
            place(card, 16 + (i % 3) * 274, y);
        });
        draw();
    }
    parent.append(button('Reset layout', reset), viewport);
    for (const name of names) {
        const card = node('div'),
            handle = node('button', name);
        card.className = 'diagramTable';
        handle.className = 'diagramHandle';
        card.append(handle);
        cards.push(card);
        board.append(card);
        handle.onpointerdown = (e) => {
            handle.setPointerCapture(e.pointerId);
            const dx = e.clientX - card.offsetLeft,
                dy = e.clientY - card.offsetTop;
            handle.onpointermove = (move) => {
                place(card, move.clientX - dx, move.clientY - dy);
                draw();
            };
            handle.onlostpointercapture = () => (handle.onpointermove = null);
        };
        handle.onkeydown = (e) => {
            const delta = { ArrowLeft: [-15, 0], ArrowRight: [15, 0], ArrowUp: [0, -15], ArrowDown: [0, 15] }[
                e.key
            ];
            if (!delta) return;
            e.preventDefault();
            place(card, card.offsetLeft + delta[0], card.offsetTop + delta[1]);
            draw();
        };
        for (const col of db.tables[name]) {
            const key = name + '.' + col.name;
            const ref = db.relations.find((edge) => edge.from === key);
            const row = button(col.name + (ref ? ' → ' + ref.to : ''), () => open(name));
            row.title = row.textContent;
            ports.set(key, row);
            card.append(row);
        }
    }
    reset();
}

function moduleTree(modules, selected, handler) {
    const root = $('modules');
    root.replaceChildren();
    const branches = new Map([['', root]]);
    function dropTarget(el, group) {
        el.ondragover = (e) => {
            if (e.dataTransfer.types.includes('application/x-lphp-module')) {
                e.preventDefault();
                el.classList.add('dropHere');
            }
        };
        el.ondragleave = () => el.classList.remove('dropHere');
        el.ondrop = run((e) => {
            e.preventDefault();
            e.stopPropagation();
            el.classList.remove('dropHere');
            const from = e.dataTransfer.getData('application/x-lphp-module');
            if (!modules.includes(from)) return;
            const path = [group, from.split('/').pop()].filter(Boolean).join('/');
            if (path !== from) renameDialog(from, path);
        });
    }
    dropTarget($('moduleRoot'), '');
    for (const path of modules) {
        const parts = path.split('/'),
            leaf = parts.pop();
        let group = '';
        for (const part of parts) {
            const parent = branches.get(group);
            group = group ? group + '/' + part : part;
            if (branches.has(group)) continue;
            const branch = node('details'),
                summary = node('summary', part),
                key = 'collapsed:' + group;
            branch.open = selected.startsWith(group + '/') || localStorage.getItem(key) !== 'yes';
            branch.ontoggle = () => localStorage.setItem(key, branch.open ? 'no' : 'yes');
            summary.title = 'Drop a module here to preview a move to ' + group;
            dropTarget(summary, group);
            branch.append(summary);
            parent.append(branch);
            branches.set(group, branch);
        }
        const leafButton = button(leaf, () => handler(path));
        leafButton.dataset.module = path;
        leafButton.title = path + ' · ' + project.ids[path];
        leafButton.classList.toggle('selected', path === selected);
        leafButton.draggable = project.ids[path] !== 'Shared';
        leafButton.ondragstart = (e) => e.dataTransfer.setData('application/x-lphp-module', path);
        branches.get(group).append(leafButton);
    }
}
function dependencyManager(views) {
    const box = article('Module dependencies');
    const controls = bar(box);
    const owner = chooseModule(controls),
        options = node('div'),
        chart = node('div');
    box.append(options, chart);
    function draw() {
        const module = owner.value,
            source = project.ids[module],
            edges = [];
        options.replaceChildren();
        chart.replaceChildren();
        dependencyImpact(chart, source, index.catalog, views);
        const existing = index.catalog[module]?.dependencies || {};
        const ids = Object.values(project.ids).filter((id) => id !== source);
        const targets = [...new Set([...Object.keys(existing), ...ids])];
        if (!targets.length) {
            options.append(node('p', 'Create a second module to connect it.'));
            return;
        }
        const form = bar(options);
        const target = field(form, 'Requires', targets[0], targets);
        const version = field(form, 'Version constraint', '*');
        const edit = (remove) =>
            generate({
                module,
                kind: 'dependency',
                target: target.value,
                constraint: version.value.trim() || '*',
                remove,
            });
        const remove = button('Remove requirement', () => edit(true));
        form.append(
            button('Review requirement', () => edit(false)),
            remove
        );
        target.onchange = () => {
            version.value = existing[target.value] || '*';
            remove.disabled = !(target.value in existing);
        };
        target.onchange();
        for (const [path, meta] of Object.entries(index.catalog)) {
            for (const to of Object.keys(meta.dependencies)) edges.push({ from: project.ids[path], to });
        }
        if (!edges.length)
            chart.append(node('p', 'No literal requirements found. Add a requirement to start the diagram.'));
        else {
            chart.append(
                node(
                    'p',
                    'Select a source or destination to edit a connection. Computed and optional requirements stay in the source editor.'
                )
            );
            relationshipMap(chart, edges, (id) => {
                if ([...target.options].some((opt) => opt.value === id) && id in existing) {
                    target.value = id;
                    target.onchange();
                    return;
                }
                const match = project.modules.find((path) => project.ids[path] === id);
                if (match) {
                    owner.value = match;
                    draw();
                }
            });
        }
    }
    owner.onchange = draw;
    draw();
}
async function moduleHistory(isGit) {
    const box = article(isGit ? 'Git · local module changes' : 'Restore source backups');
    const owner = chooseModule(box);
    if (!isGit) owner.add(new Option('Project · templates/', '@templates'));
    const output = node('div');
    box.append(output);
    async function load() {
        const module = owner.value;
        if (!module) return;
        const data = await api(isGit ? 'git' : 'backups', { module });
        if (module !== owner.value) return;
        output.replaceChildren();
        if (isGit) {
            await gitBranches(output);
            await gitSelection(output,module);
            output.append(
                node(
                    'p',
                    'Working tree and staged changes. New, untracked files appear in status.'
                ),
                node('pre', data.status || 'No local changes.')
            );
            for (const [key, label] of [
                ['working', 'Working tree'],
                ['staged', 'Staged'],
            ]) {
                if (!data[key]) continue;
                output.append(node('h3', label));
                const diff = node('pre');
                diff.className = 'gitPatch';
                for (const line of data[key].split('\n')) {
                    const span = node('span', line + '\n');
                    span.className = line.startsWith('+') ? 'added' : line.startsWith('-') ? 'removed' : '';
                    diff.append(span);
                }
                output.append(diff);
            }
            return;
        }
        output.append(
            node(
                'p',
                'Restoring creates a new backup. Changes that remove files require review. Roll back applied database migrations separately.'
            )
        );
        timeline(output, module, data.items);
        for (const item of data.moves) {
            const row = article(item.backup, output);
            row.append(
                node(
                    'p',
                    'Return to ' +
                        item.from +
                        ' · ' +
                        item.id +
                        '. This runs a new refactor and preserves subsequent edits.'
                ),
                button('Review reverse move', () => renameDialog(module, item.from, item.id))
            );
        }
        if (!data.moves.length && !data.items.length)
            output.append(node('p', 'No source backups for this module.'));
        for (const item of data.items) {
            const row = article(item.revision, output);
            row.append(node('p', item.files.join(' · ')));
            if (item.reason) {
                row.append(node('p', item.reason));
                continue;
            }
            const request = { module, kind: 'undo', revision: item.revision };
            const actions = bar(
                row,
                button('Review restore', () => generate(request))
            );
            if (!item.creates)
                actions.append(
                    button('Restore now', async () => {
                        cacheTab();
                        for (const path of item.files) {
                            const tab = tabs.get(module + '/' + path);
                            if (tab && tab.state.doc.toString() !== tab.original)
                                throw new Error('Close edited tabs before restoring.');
                        }
                        const { apply, stamp } = await api('generate', request);
                        const result = await api('generate', { ...request, apply, stamp });
                        for (const path of item.files) tabs.delete(module + '/' + path);
                        await refresh();
                        await load();
                        message('Restored ' + item.revision + ' · Recovery backup ' + result.revision);
                    })
                );
        }
    }
    owner.onchange = run(load);
    bar(box, button('Refresh', load));
    await load();
}
async function reviewGroup(group, archive) {
    const { files, before, apply } = await api('installGroup', { group, archive });
    review(
        files,
        before,
        async () => {
            await api('installGroup', { group, archive, apply });
            $('review').close();
            await refresh();
            await tool('Dashboard');
            message('Installed ' + group + '. Check modules.paths before booting the group.');
        },
        'Install group'
    );
    $('reviewTitle').textContent = 'Install modules/' + group + ' · ' + Object.keys(files).length + ' files';
}
