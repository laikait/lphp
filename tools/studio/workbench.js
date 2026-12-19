'use strict';
const panel = $('panel');
const tools = {
    Dashboard: 'M3 3h7v9H3zM14 3h7v5h-7zM3 16h7v5H3zM14 12h7v9h-7z',
    Projects: 'M3 6q0-2 2-2h5l3 3h6q2 0 2 2v9q0 2-2 2H5q-2 0-2-2zM3 10h18',
    Versions: 'M3 5v5h5M3 10a9 9 0 1 1 1 7M12 7v5l3 2',
    'Design library': 'M3 4h5v16H3zM11 4v16M14 5l4-1 4 15-4 1z',
    Relationships: 'M3 3h7v6H3zM14 15h7v6h-7zM10 6h7v9M6 9v9h8',
    'Studio workspace': 'M3 4h18v16H3zM3 9h18M9 9v11',
    'Application builder': 'M12 2l9 5-9 5-9-5zM3 12l9 5 9-5M3 17l9 5 9-5',
    'Application pages': 'M7 3h13v14H7zM4 7v14h12M10 7h7m-7 4h4',
    'Query builder': 'M3 5h18l-7 8v6l-4 2v-8z',
    'Live dashboard': 'M3 19h18M5 15v-4m5 4V5m5 10V8m5 7v-3',
    'Scheduled workflows': 'M4 5h16v16H4zM8 3v4m8-4v4M4 10h16M9 15l2 2 4-4',
    'Test studio': 'M9 3h6m-5 0v7l-6 9q-1 2 1 2h14q2 0 1-2l-6-9V3M8 14h8',
    'Release preparation': 'M12 16V3m-5 5 5-5 5 5M4 14v6h16v-6',
    'Visual builder': 'M4 20l3-7L17 3l4 4-10 10zM14 6l4 4M4 20h16',
    Search: 'M18 10a7.5 7.5 0 1 1-15 0 7.5 7.5 0 1 1 15 0M16 16l5 5',
    Workspace: 'M3 4h18v16H3zM9 4v16m3-11 2 3-2 3m5-6v6',
    Templates: 'M3 4h18v16H3zM3 10h18m-7 0v10',
    Media: 'M3 4h18v16H3zM3 17l6-6 5 5 3-3 4 4M16 8h.1',
    Dependencies: 'M9 3h6v5H9zM3 16h6v5H3zM15 16h6v5h-6zM12 8v4m-6 4v-4h12v4',
    Git: 'M8 5a2 2 0 1 1-4 0 2 2 0 1 1 4 0M6 7v10m2 2a2 2 0 1 1-4 0 2 2 0 1 1 4 0M20 6a2 2 0 1 1-4 0 2 2 0 1 1 4 0M18 8q0 6-6 6t-6 3',
    Backups: 'M3 4h18v5H3zM5 9v11h14V9m-9 5h4',
    Database: 'M4 6a8 3 0 1 0 16 0 8 3 0 1 0-16 0v12a8 3 0 0 0 16 0V6M4 12a8 3 0 0 0 16 0',
    Routes: 'M3 6h12l-3-3m3 3-3 3M21 18H9l3-3m-3 3 3 3',
    'Workflow runs': 'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M10 8l6 4-6 4z',
    Documentation: 'M12 6Q7 3 2 5v14q5-2 10 1 5-3 10-1V5q-5-2-10 1v14',
    Documents: 'M5 3h9l5 5v13H5zM14 3v6h5m-11 4h8m-8 4h6',
    Operations: 'M2 12h5l3-8 4 16 3-8h5',
    Integrations: 'M9 3v5m6-5v5M6 8h12v3a6 6 0 0 1-12 0zM12 17v4',
    'API client': 'M8 6l-6 6 6 6M16 6l6 6-6 6M14 4l-4 16',
    Permissions: 'M12 2l8 4v5q0 7-8 11-8-4-8-11V6zM8 11l3 3 5-5',
    Translations: 'M2 6h12M8 3v3m3 0q0 7-8 11M5 9q2 4 5 5m1 7 5-12 5 12m-8-4h6',
    Inspector: 'M3 10V4h6m6 0h6v6m0 5v5h-6m-6 0H3v-5m6-3h6m-3-3v6',
    Cache: 'M4 10a8 8 0 0 1 15-2l1 2m0-6v6h-6M20 14a8 8 0 0 1-15 2l-1-2m0 6v-6h6',
    Commands: 'M3 4h18v16H3zM7 9l3 3-3 3m6 0h4',
    Tests: 'M4 6l2 2 3-4m3 2h8M4 13l2 2 3-4m3 2h8M4 20h16',
    Logs: 'M4 5h16M4 10h11M4 15h16M4 20h8',
    'Project settings': 'M3 7h5m4 0h9M8 5h4v4H8zM3 17h11m4 0h3m-7-2h4v4h-4z',
    'Config manager': 'M8 4H6v6l-3 2 3 2v6h2M16 4h2v6l3 2-3 2v6h-2M10 12h4',
    'Environment manager': 'M5 10h14v11H5zM8 10V7a4 4 0 0 1 8 0v3m-4 4v3',
    Extensions: 'M4 5h6a2 2 0 1 1 4 0h5v6a2 2 0 1 1 0 4v5H4z',
    Packages: 'M12 2l9 5v10l-9 5-9-5V7zM3 7l9 5 9-5m-9 5v10M8 5l9 5',
};
function studioIcon(path) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const line = document.createElementNS(svg.namespaceURI, 'path');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('studioIcon');
    line.setAttribute('d', path);
    svg.append(line);
    return svg;
}
for (const [name, icon] of Object.entries(tools)) {
    const b = button(name, () => tool(name));
    b.prepend(studioIcon(icon));
    b.dataset.tool = name;
    $('tools').append(b);
}
$('quick').replaceChildren(
    studioIcon(tools.Search),
    node('span', 'Find files or actions'),
    node('kbd', 'Ctrl K')
);
$('theme').replaceChildren(studioIcon('M20 15A9 9 0 0 1 9 3a9.2 9.2 0 1 0 11 12z'), 'Theme');
$('studioSettings').prepend(studioIcon(tools['Project settings']));
setExperience();
workspaceNavigation();
studioAppearance();
document.querySelector('.skipLink').onclick = (event) => {
    event.preventDefault();
    const destination = panel.hidden ? $('title') : panel.querySelector('.designHeader') || $('title');
    destination.focus();
};
$('sidebarToggle').append(studioIcon('M3 4h18v16H3zM9 4v16'));
$('sidebarToggle').onclick = () => {
    localStorage.setItem('studio.collapsed', document.body.classList.contains('sidebarClosed') ? '0' : '1');
    studioAppearance();
};
$('homeStudio').onclick = run(() => tool('Dashboard'));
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
// Wrap related actions as a unit when their fields need another line.
function actionGroup(parent, ...buttons) {
    const group = node('div');
    group.className = 'actionGroup';
    group.append(...buttons);
    parent.append(group);
    return group;
}
function grid(parent, rows, filter = true, { selectable = true, sortable = true } = {}) {
    const empty = node('p', 'No entries.');
    empty.className = 'emptyState';
    if (!rows.length) {
        parent.append(empty);
        return;
    }
    const keys = Object.keys(rows[0]);
    const wrap = node('div');
    wrap.className = 'scroll dataGrid';
    const table = node('table');
    const head = table.createTHead().insertRow();
    const body = table.createTBody();
    const interactive = !parent.closest('.screenPreview');
    const many = interactive && rows.length > 1;
    const controls = bar(parent);
    controls.classList.add('tableTools');
    const search = filter ? field(controls, 'Filter entries') : null;
    const columns = node('details');
    columns.append(node('summary', 'Columns'));
    const visible = keys.map(() => true);
    const selected = new Set();
    let order = -1,
        direction = 1,
        page = 0,
        matches = [],
        shown = [];
    const compare = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
    const all = node('input');
    all.type = 'checkbox';
    all.setAttribute('aria-label', 'Select page');
    if (many && selectable) {
        const cell = node('th');
        cell.append(all);
        head.append(cell);
    }
    const headings = keys.map((key, i) => {
        const th = node('th');
        th.scope = 'col';
        const label = key || 'Actions';
        th.append(
            many && sortable
                ? button(label, () => {
                      direction = order === i ? -direction : 1;
                      order = i;
                      page = 0;
                      render();
                  })
                : label
        );
        head.append(th);
        const toggle = field(columns, label, true, null, 'checkbox');
        toggle.setAttribute('aria-label', 'Show column ' + label);
        toggle.onchange = () => {
            if (!toggle.checked && visible.filter(Boolean).length === 1) {
                toggle.checked = true;
                return;
            }
            th.hidden = !toggle.checked;
            visible[i] = toggle.checked;
            if (!toggle.checked && order === i) order = -1;
            page = 0;
            render();
        };
        return th;
    });
    // Only materialize the active page. Retain supplied controls and their event handlers.
    const entries = rows.map((row, index) => ({ row, index }));
    function cellText(entry, i) {
        const value = entry.row[keys[i]];
        if (value instanceof Node) return value.textContent;
        return value == null ? '—' : typeof value === 'object' ? JSON.stringify(value) : String(value);
    }
    function renderRow(entry) {
        const { row, index } = entry;
        const tr = node('tr');
        if (many && selectable) {
            const check = node('input');
            check.type = 'checkbox';
            check.setAttribute('aria-label', 'Select row ' + (index + 1));
            tr.insertCell().append(check);
            check.onchange = () => {
                if (check.checked) selected.add(index);
                else selected.delete(index);
                update();
            };
        }
        keys.forEach((key, i) => {
            const cell = tr.insertCell();
            const value = row[key];
            cell.hidden = !visible[i];
            if (value instanceof Node) cell.append(value);
            else cell.textContent = cellText(entry, i);
        });
        return tr;
    }
    const count = node('small');
    count.setAttribute('role', 'status');
    const limit = field(controls, 'Results per page', '25', ['10', '25', '50', '100']);
    limit.parentElement.hidden = rows.length <= 10;
    const prev = button('‹', () => {
        page--;
        render();
    });
    const next = button('›', () => {
        page++;
        render();
    });
    prev.setAttribute('aria-label', 'Previous results page');
    next.setAttribute('aria-label', 'Next results page');
    function values() {
        // Export only visible text. Never serialize controls or underlying record objects.
        return matches
            .filter((entry) => selected.has(entry.index))
            .map((entry) =>
                Object.fromEntries(
                    keys.flatMap((key, i) => {
                        const value = entry.row[key];
                        const controls = 'button,input,select,textarea';
                        if (
                            !visible[i] ||
                            (value instanceof Element &&
                                (value.matches(controls) || value.querySelector(controls)))
                        )
                            return [];
                        return [[key, cellText(entry, i)]];
                    })
                )
            );
    }
    const copy = button('Copy selected', async () => {
        await navigator.clipboard.writeText(JSON.stringify(values(), null, 2));
        message('Selection copied as JSON.');
    });
    const save = button('Export selected', () => downloadData('studio-selection.json', values()));
    const clear = button('Clear selection', () => {
        selected.clear();
        update();
    });
    const bulk = bar(parent, copy, save, clear);
    function update() {
        let checked = 0;
        if (many && selectable)
            shown.forEach((entry, i) => {
                const selectedRow = selected.has(entry.index);
                body.rows[i].cells[0].firstChild.checked = selectedRow;
                if (selectedRow) checked++;
            });
        all.checked = checked > 0 && checked === shown.length;
        all.indeterminate = !all.checked && checked > 0;
        all.disabled = !shown.length;
        bulk.hidden = !selected.size;
        count.textContent =
            (shown.length ? page * limit.value + 1 + '–' + (page * limit.value + shown.length) : '0') +
            ' of ' +
            matches.length +
            (selected.size ? ' · ' + selected.size + ' selected' : '');
    }
    all.onchange = () => {
        for (const { index } of shown) {
            if (all.checked) selected.add(index);
            else selected.delete(index);
        }
        update();
    };
    function render() {
        const query = search?.value.trim().toLowerCase();
        matches = query
            ? entries.filter((entry) =>
                  keys.some((_, i) => visible[i] && cellText(entry, i).toLowerCase().includes(query))
              )
            : entries.slice();
        if (query && selected.size) {
            const filtered = new Set(matches.map((entry) => entry.index));
            for (const index of selected) if (!filtered.has(index)) selected.delete(index);
        }
        if (sortable)
            headings.forEach((th, i) =>
                th.setAttribute(
                    'aria-sort',
                    order !== i ? 'none' : direction > 0 ? 'ascending' : 'descending'
                )
            );
        if (order >= 0)
            matches.sort((a, b) => direction * compare.compare(cellText(a, order), cellText(b, order)));
        const start = page * limit.value;
        shown = interactive ? matches.slice(start, start + Number(limit.value)) : matches;
        body.replaceChildren(...shown.map(renderRow));
        prev.disabled = !page;
        next.disabled = start + shown.length >= matches.length;
        prev.hidden = next.hidden = matches.length <= Number(limit.value);
        empty.hidden = !!shown.length;
        wrap.scrollTop = 0;
        update();
    }
    limit.onchange = () => {
        page = 0;
        render();
    };
    if (search) search.oninput = limit.onchange;
    if (keys.length > 1) controls.append(columns);
    controls.append(count, prev, next);
    if (!interactive) {
        controls.remove();
        bulk.remove();
    }
    controls.hidden = !many && !filter;
    empty.textContent = 'No matching entries. Try another filter or show more columns.';
    wrap.append(table);
    parent.append(wrap, empty);
    render();
}
async function updateIndex() {
    index = await api('index');
    const signatures = new Map();
    for (const symbol of index.symbols) {
        const matches = signatures.get(symbol.name) || [];
        if (matches.length < 8)
            matches.push(symbol.signature + ' · ' + symbol.module + '/' + symbol.file + ':' + symbol.line);
        signatures.set(symbol.name, matches);
    }
    window.studioSignatures = new Map([...signatures].map(([name, items]) => [name, items.join('\n')]));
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
    function card(text, count, icon, fn) {
        const b = button('', fn);
        b.className = 'card';
        b.append(studioIcon(icon), node('span', text), node('strong', count));
        cards.append(b);
    }
    const all = Object.entries(index.catalog);
    const problems = all.flatMap(([module, details]) =>
        details.problems.map((problem) => ({ module, problem }))
    );
    card('Application modules', all.length, tools['Application builder'], () => tool('Inspector'));
    card(
        'Source files',
        all.reduce((n, [, m]) => n + m.files.length, 0),
        tools.Documents,
        () => palette('files')
    );
    card('Module issues', problems.length, tools.Operations, () => tool('Inspector'));
    card('Blueprints', all.filter(([, m]) => m.files.includes('builder.json')).length, tools.Templates, () =>
        tool('Packages')
    );
    const cols = node('div');
    cols.className = 'columns';
    panel.append(cols);
    cols.classList.add('dashboardPanels');
    const start = article('Start building', cols);
    start.className = 'startPanel';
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
    tour.append(button('Start guided build', () => guidedBuild(0)));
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
    env.className = 'environmentPanel';
    env.append(node('p', 'LPHP ' + project.version + '  ·  PHP ' + project.php + '  ·  Local workspace'));
    bar(
        env,
        primaryButton('Inspect runtime', () => tool('Inspector')),
        button('Migration status', () => tool('Commands', 'migrate:status'))
    );
    installChecklist(env);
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
    for (const tab of $('tools').children) {
        tab.classList.toggle('selected', tab.dataset.tool === name);
        if (tab.dataset.tool === name) tab.setAttribute('aria-current', 'page');
        else tab.removeAttribute('aria-current');
    }
    if (name === 'Dashboard' || name === 'Inspector' || name === 'Database' || name === 'Routes')
        await updateIndex();
    if ($('title').textContent !== name) return;
    if (name === 'Projects') return projectCenter();
    if (name === 'Versions') return sourceVersions(option);
    if (name === 'Design library') return designCenter();
    if (name === 'Relationships') return relationshipsStudio();
    if (name === 'Studio workspace') return workspaceOptions(option);
    if (name === 'Application builder') return applicationBuilder(option);
    if (name === 'Application pages') return applicationPages(option);
    if (name === 'Scheduled workflows') return batchBuilder();
    if (name === 'Query builder' || name === 'Live dashboard') return analytics(name === 'Live dashboard');
    if (name === 'Test studio') return testStudio(option);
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
        const whole = field(box, 'Whole words', !!option, null, 'checkbox');
        const output = article('Matches');
        const search = run(async () => {
            const { matches } = await api('search', { query: input.value, whole: whole.checked });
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
        box.append(primaryButton('Search', search));
        projectChanges(box, input, whole);
        input.focus();
        if (typeof option === 'string' && option) {
            input.value = option;
            await search();
        }
        return;
    }
    if (name === 'Commands' || name === 'Tests') return commands(name, option);
    if (name === 'Project settings') return projectDefaults();
    if (name === 'Config manager') return configManager(option);
    if (name === 'Environment manager') return environmentManager(option);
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
            primaryButton('New capability or role', () => component(module.value, 'permission')),
            button('Edit module.php', () => openModule(module.value))
        );
        roleMatrix(box, module, await api('inspect'));
        const result = await api('command', { command: 'auth:access' });
        box.append(node('pre', result.output));
        return;
    }
    let routeCatalog = [];
    if (name === 'Routes') {
        const box = article('Route builder');
        const module = chooseModule(box);
        bar(
            box,
            primaryButton('Add route and handler', () => component(module.value, 'route')),
            button('Open module.php', () => openModule(module.value)),
            button('Export OpenAPI', () => tool('Commands', 'openapi:export'))
        );
        const order = builderPanel(
            box,
            'Route registration order',
            'Routes',
            'Drag the handle or use Earlier and Later. Only unchanged Studio registrations move. Check overlapping paths before applying.'
        );
        const rows = node('div');
        order.append(rows);
        function arrange() {
            rows.replaceChildren();
            const owner = module.value,
                names = [...(index.catalog[owner]?.managedRoutes || [])];
            if (names.length < 2) {
                rows.append(node('p', 'This module needs two managed routes to reorder.'));
                return;
            }
            const list = node('div');
            rows.append(list);
            orderedRows(
                list,
                names,
                (line, name) => {
                    const route = routeCatalog.find(
                        (r) => r.module === project.ids[owner] && r.name === name
                    );
                    line.append(
                        node('strong', name),
                        node('span', route ? route.method + ' ' + route.path : 'Unregistered')
                    );
                },
                false
            );
            rows.append(
                button('Review route order', () =>
                    generate({ kind: 'orderRoutes', module: owner, names: [...names] }, () => tool('Routes'))
                )
            );
        }
        order.ontoggle = () => {
            if (order.open) arrange();
        };
        module.addEventListener('change', arrange);
        const publish = builderPanel(
            box,
            'Generate a page controller',
            'Templates',
            'Use a saved project or module view. Review the new GET route and PHP controller together.'
        );
        publish.ontoggle = run(async () => {
            if (!publish.open || publish.dataset.loaded) return;
            const library = await api('viewLibrary');
            if (!library.views.length) throw Error('Save a template first.');
            publish.dataset.loaded = 'yes';
            pageBuilder(publish, bar(publish), module, library);
        });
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
    routeCatalog = runtime.routes;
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
                                dangerButton('Review removal', () => generate({ ...draft(), remove: true }))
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
const commandResults = [];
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
    const saved = builderPanel(
        box,
        'Recent output',
        'Commands',
        'Up to ten command results are kept in this tab until reload.'
    );
    const results = node('div');
    const renderHistory = () => {
        results.replaceChildren();
        for (const result of commandResults)
            results.append(
                button(result.title, () => {
                    output.textContent = result.text;
                })
            );
    };
    saved.append(
        results,
        button('Forget output', () => {
            commandResults.length = 0;
            renderHistory();
        })
    );
    renderHistory();
    let running;
    const cancel = button('Cancel command', () => {
        if (running && confirm('Stop the PHP process? Changes already made may remain.')) running.abort();
    });
    cancel.hidden = true;
    const history = [],
        transcript = node('pre');
    let cursor = 0;
    const submit = primaryButton('Run', async () => {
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
            running = new AbortController();
            cancel.hidden = false;
            const result = await api(
                'command',
                { command, module, confirm: command, cancellable: true },
                running.signal
            );
            if (!tests) {
                history.push(command);
                cursor = history.length;
                transcript.textContent = (
                    transcript.textContent +
                    '$ php laika ' +
                    command +
                    (module ? ' ' + module : '') +
                    '\n' +
                    result.output +
                    '\nExit ' +
                    result.exit +
                    '\n'
                ).slice(-64000);
            }
            output.textContent = 'Exit ' + result.exit + ' · ' + result.ms + ' ms\n\n' + result.output;
            commandResults.unshift({
                title:
                    new Date().toLocaleTimeString() +
                    ' · ' +
                    command +
                    ' ' +
                    module +
                    ' · Exit ' +
                    result.exit,
                text: output.textContent.slice(0, 64000),
            });
            commandResults.length = Math.min(commandResults.length, 10);
            renderHistory();
        } catch (e) {
            if (e.name !== 'AbortError') {
                output.textContent = e.message;
                throw e;
            }
            output.textContent = 'Cancellation requested. Check application state before retrying.';
        } finally {
            running = null;
            cancel.hidden = true;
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
    submit.after(cancel);
    if (!tests) {
        const terminal = node('details');
        terminal.append(
            node('summary', 'Command line'),
            node(
                'p',
                'Use Tab to complete, arrows for history and Enter to run. Choose the module above for db:seed.'
            )
        );
        const input = field(terminal, 'php laika');
        input.autocomplete = 'off';
        const hint = node('p');
        const match = () => options.filter((o) => o.startsWith(input.value.trim()));
        input.oninput = () => {
            hint.textContent = match().join(' · ') || 'Choose a listed command.';
            if (options.includes(input.value.trim())) {
                cmd.value = input.value.trim();
                sync();
            }
        };
        input.onkeydown = (e) => {
            if (e.key === 'Tab' && !e.shiftKey && match().length === 1 && input.value !== match()[0]) {
                e.preventDefault();
                input.value = match()[0];
                input.oninput();
            } else if (['ArrowUp', 'ArrowDown'].includes(e.key)) {
                e.preventDefault();
                cursor = Math.max(0, Math.min(history.length, cursor + (e.key === 'ArrowUp' ? -1 : 1)));
                input.value = history[cursor] || '';
                input.oninput();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                input.oninput();
                if (options.includes(input.value.trim()) && !e.repeat) submit.click();
            }
        };
        terminal.append(
            hint,
            transcript,
            button('Clear history', () => {
                history.length = cursor = 0;
                transcript.textContent = '';
                input.value = '';
                input.oninput();
            })
        );
        input.oninput();
        box.append(terminal);
    }
    box.append(output);
    if (selected && project.commands.read.includes(selected)) submit.click();
}
async function database() {
    const box = article('Schema explorer');
    const module = chooseModule(box);
    bar(
        box,
        primaryButton('New migration', () => component(module.value, 'migration')),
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
    const baselines = new Map();
    const box = article('Local request and query profiler');
    box.append(
        node(
            'p',
            'Dispatch a local request through LPHP. Normal route permissions and CSRF checks apply. No external URLs.'
        )
    );
    const method = field(box, 'Method', route?.method || 'GET', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
    const path = field(box, 'Path', route?.path || '/health');
    const body = node('textarea');
    body.value = route?.body || '{}';
    body.setAttribute('aria-label', 'JSON body');
    const options = builderPanel(
        box,
        'Request options',
        'API client',
        'Use a disposable local development token. Studio clears it on send. Authentication depends on the application’s authentication settings.'
    );
    const auth = field(options, 'Authentication', 'Guest', ['Guest', 'Bearer']);
    const token = field(options, 'Local bearer token', '', null, 'password');
    token.autocomplete = 'off';
    token.parentElement.hidden = true;
    auth.onchange = () => {
        token.value = '';
        token.parentElement.hidden = auth.value === 'Guest';
    };
    const params = node('div');
    options.append(
        params,
        button('Add query parameter', () => {
            const row = bar(params);
            field(row, 'Parameter name');
            field(row, 'Parameter value');
            row.append(button('Remove', () => row.remove()));
        })
    );
    const expected = field(options, 'Expected response status', '', null, 'number');
    expected.min = 100;
    expected.max = 599;
    const pointer = field(options, 'JSON field path');
    pointer.placeholder = 'data.items';
    const result = article('Response');
    runtimePanel(box, path);
    box.append(
        body,
        primaryButton('Send request', async () => {
            if (body.value) JSON.parse(body.value);
            if (
                method.value !== 'GET' &&
                !confirm(
                    'Dispatch ' + method.value + ' ' + path.value + '? This may modify application data.'
                )
            )
                return;
            if (!expected.checkValidity()) throw Error('Use a status between 100 and 599.');
            const query = new URLSearchParams();
            for (const row of params.children) {
                const [name, value] = row.querySelectorAll('input');
                if (!name.value.trim()) throw Error('Name each parameter.');
                query.append(name.value.trim(), value.value);
            }
            const request = {
                method: method.value,
                path: path.value + (query.size ? (path.value.includes('?') ? '&' : '?') + query : ''),
            };
            const bearer = auth.value === 'Bearer' ? token.value.trim() : '';
            if (auth.value === 'Bearer' && !bearer) throw Error('Enter a local token for this request.');
            token.value = '';
            const status = expected.value,
                key = pointer.value.trim();
            const res = await api('request', {
                ...request,
                bearer,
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
            if (!bearer) profileComparison(result, res, request, baselines);
            let value;
            try {
                value = JSON.parse(res.body);
            } catch {}
            for (const part of key ? key.split('.') : [])
                value = value != null && Object.hasOwn(value, part) ? value[part] : undefined;
            if (status || key) {
                const pass = (!status || Number(status) === res.status) && (!key || value !== undefined);
                result.prepend(
                    node(
                        'h3',
                        (pass ? 'Passed' : 'Failed') +
                            ' · ' +
                            [status && 'HTTP ' + status, key && 'JSON ' + key].filter(Boolean).join(' · ')
                    )
                );
            }
            if (key && value !== undefined) result.append(node('pre', JSON.stringify(value, null, 2)));
            const record = Array.isArray(value) ? value[0] : value;
            if (record && typeof record === 'object')
                templateMapping(
                    result,
                    Object.keys(record).filter((k) => typeof record[k] !== 'object' || record[k] === null)
                );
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
                dangerButton('Remove', () => {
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
        const compare = node('details');
        compare.append(node('summary', 'Compare translations'));
        const other = field(compare, 'Reference locale', Object.keys(languages)[0], Object.keys(languages));
        const filter = field(compare, 'Missing or mismatched only', false, null, 'checkbox');
        const report = node('div');
        compare.append(report);
        function compareLanguages() {
            if (!compare.open) return;
            const ref = languages[other.value] || {};
            const draft = Object.fromEntries([...entries.values()].map(([k, v]) => [k.value, v.value]));
            const tokens = (s) =>
                [...s.matchAll(/\{\{?\s*([a-zA-Z_]\w*)\s*\}\}?|:([a-zA-Z_]\w*)/g)]
                    .map((m) => m[1] || m[2])
                    .sort()
                    .join(',');
            const rows = [...new Set([...Object.keys(ref), ...Object.keys(draft)])].map((key) => {
                const reference = Object.hasOwn(ref, key) ? ref[key] : '',
                    translation = Object.hasOwn(draft, key) ? draft[key] : '';
                const issue = !translation
                    ? 'Missing translation'
                    : !reference
                      ? 'Missing reference'
                      : tokens(String(reference)) !== tokens(String(translation))
                        ? 'Check placeholders'
                        : '';
                return { key, reference, translation, issue };
            });
            report.replaceChildren(
                node('strong', rows.filter((r) => !r.issue).length + ' / ' + rows.length + ' entries match')
            );
            grid(
                report,
                rows.filter((r) => !filter.checked || r.issue),
                false
            );
        }
        target.append(compare);
        target.oninput = compareLanguages;
        target.onclick = () => queueMicrotask(compareLanguages);
        compare.ontoggle = compareLanguages;
        locale.onchange = () => {
            populate();
            compareLanguages();
        };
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
            primaryButton('Review translation', () => {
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
    installChecklist(box);
    const module = chooseModule(box);
    box.append(
        node(
            'p',
            'Packages include supported UTF-8 sources only. Review third-party PHP before installing. Upgrades keep extra files and preserve existing migrations.'
        )
    );
    bar(
        box,
        primaryButton('Export ZIP', () => exportZip(module.value)),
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
                generate(
                    { kind: installed ? 'upgrade' : 'install', module: manifest.module, archive },
                    () => {
                        sessionStorage.setItem('studio.installation.' + project.workspace, manifest.module);
                        return tool('Dashboard');
                    }
                )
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
        const term = find.value.toLowerCase();
        const matches = [];
        for (const option of options) {
            if (option[0].toLowerCase().includes(term)) matches.push(option);
            if (matches.length === 80) break;
        }
        $('results').replaceChildren(
            ...matches.map(([label, action]) =>
                button(label, () => {
                    $('palette').close();
                    return action();
                })
            )
        );
    };
    $('palette').onkeydown = (e) => {
        if (e.isComposing) return;
        if (e.key === 'Enter' && e.target === find) $('results').firstChild?.click();
        if (!['ArrowUp', 'ArrowDown'].includes(e.key)) return;
        e.preventDefault();
        const options = [find, ...$('results').children];
        const offset = e.key === 'ArrowDown' ? 1 : -1;
        options[(options.indexOf(document.activeElement) + offset + options.length) % options.length].focus();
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
    let selected = null;
    function highlight(active) {
        selected = active;
        for (const item of nodes.values()) item.classList.toggle('related', item === active);
        lines.forEach(([a, b], i) => {
            const connected = a === active || b === active;
            const path = svg.children[i];
            if (path) path.style.opacity = active && !connected ? '0.16' : '1';
            if (connected) {
                a.classList.add('related');
                b.classList.add('related');
            }
        });
    }
    for (const item of nodes.values()) {
        item.onfocus = item.onpointerenter = () => highlight(item);
        item.onblur = () => highlight(null);
        item.onpointerleave = () =>
            highlight(diagram.contains(document.activeElement) ? document.activeElement : null);
    }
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
        highlight(selected);
    }
    const watcher = new ResizeObserver(() => {
        if (diagram.isConnected) draw();
        else watcher.disconnect();
    });
    watcher.observe(diagram);
}

function tableDiagram(parent, db, module, open, creation = true) {
    const names = Object.keys(db.tables);
    const parents = names.filter((name) => db.tables[name].some((c) => c.name === 'id'));
    if (creation && parents.length) {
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
    const wire = bar(parent);
    const start = field(wire, 'Connect column', '', [
        '',
        ...names.flatMap((name) =>
            db.tables[name]
                .filter((c) => c.name !== 'id' && !db.relations.some((r) => r.from === name + '.' + c.name))
                .map((c) => name + '.' + c.name)
        ),
    ]);
    const end = field(wire, 'Connect to ID', '', ['', ...parents.map((name) => name + '.id')]);
    const onDelete = field(wire, 'Delete behavior', 'restrict', ['restrict', 'cascade', 'set null']);
    const help = node('p');
    parent.append(help);
    const submit = primaryButton('Review connection', () => {
        const [table, column] = start.value.split('.');
        return generate({
            kind: 'migration',
            module: module.value,
            table,
            column,
            alter: true,
            operation: 'foreign',
            target: end.value.split('.')[0],
            onDelete: onDelete.value,
        });
    });
    wire.append(submit);
    let proposed;
    function connect() {
        if (proposed) {
            lines.pop();
            proposed.path.remove();
            proposed = null;
        }
        for (const [name, row] of ports)
            row.classList.toggle('wired', name === start.value || name === end.value);
        submit.disabled = true;
        if (!start.value || !end.value) {
            help.textContent =
                'Drag an unlinked column to a table ID or choose both endpoints. Review creates a migration draft.';
            return;
        }
        proposed = {
            from: start.value,
            to: end.value,
            path: document.createElementNS(svg.namespaceURI, 'path'),
        };
        proposed.path.setAttribute('stroke-dasharray', '6 4');
        lines.push(proposed);
        svg.append(proposed.path);
        draw();
        const column = (key) => {
            const [table, field] = key.split('.');
            return db.tables[table].find((c) => c.name === field);
        };
        const a = column(start.value),
            b = column(end.value);
        const supported = ['mysql', 'pgsql'].includes(db.driver);
        const valid = onDelete.value !== 'set null' || a.nullable;
        submit.disabled = !supported || !valid;
        help.textContent =
            start.value +
            ' → ' +
            end.value +
            ' · ' +
            a.sql +
            ' / ' +
            b.sql +
            (!supported
                ? ' · Preview only. SQLite requires a table rebuild.'
                : !valid
                  ? ' · Set null requires a nullable column.'
                  : ' · Check type compatibility and existing records before migrating.');
    }
    wire.onchange = connect;
    const sources = new Set(Array.from(start.options, (o) => o.value));
    let dragging;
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
            if (sources.has(key)) {
                row.draggable = true;
                row.ondragstart = (e) => {
                    dragging = key;
                    e.dataTransfer.setData('text/plain', key);
                };
                row.ondragend = () => (dragging = null);
            }
            if (col.name === 'id') {
                row.ondragover = (e) => {
                    if (dragging) e.preventDefault();
                };
                row.ondrop = (e) => {
                    if (!dragging) return;
                    e.preventDefault();
                    start.value = dragging;
                    end.value = key;
                    dragging = null;
                    connect();
                };
            }
            ports.set(key, row);
            card.append(row);
        }
    }
    reset();
    connect();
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
        const remove = dangerButton('Remove requirement', () => edit(true));
        form.append(
            primaryButton('Review requirement', () => edit(false)),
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
            const stage = builderPanel(
                output,
                'Stage files',
                'Git',
                'Review working changes before staging. Unstaging keeps the working copy.'
            );
            const { paths } = await api('staging', { module });
            if (module !== owner.value) return;
            const preview = node('div');
            const inspect = async (path, stage) => {
                const payload = { module, path, stage };
                const result = await api('staging', payload);
                preview.replaceChildren(
                    node('h3', path),
                    node('pre', result.diff),
                    button(stage ? 'Stage reviewed file' : 'Unstage reviewed file', async () => {
                        await api('staging', { ...payload, apply: result.apply });
                        await load();
                    })
                );
            };
            for (const [path, flags] of Object.entries(paths)) {
                const row = bar(stage, node('strong', path));
                if (flags[1] !== ' ') row.append(button('Review stage', () => inspect(path, true)));
                if (![' ', '?'].includes(flags[0]))
                    row.append(button('Review unstage', () => inspect(path, false)));
                if (flags.includes('U'))
                    row.append(
                        button('Resolve in editor', () =>
                            openModule(module, path.slice(('modules/' + module + '/').length))
                        )
                    );
            }
            stage.append(preview);
            await gitSelection(output, module);
            output.append(
                node('p', 'Working tree and staged changes. New, untracked files appear in status.'),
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
            sessionStorage.setItem('studio.installation.' + project.workspace, group);
            $('review').close();
            await refresh();
            await tool('Dashboard');
            message('Installed ' + group + '. Check modules.paths before booting the group.');
        },
        'Install group'
    );
    $('reviewTitle').textContent = 'Install modules/' + group + ' · ' + Object.keys(files).length + ' files';
}

// Compact tool panels share native disclosure and keyboard behavior across editors.
function builderPanel(parent, title, icon, help) {
    const panel = node('details');
    panel.className = 'builderPanel';
    const summary = node('summary');
    summary.append(studioIcon(tools[icon]), node('span', title));
    panel.append(summary);
    if (help) panel.append(node('p', help));
    parent.append(panel);
    return panel;
}
function builderNotice(parent) {
    const output = node('p');
    output.className = 'builderNotice';
    output.setAttribute('role', 'status');
    parent.append(output);
    return output;
}

async function guidedBuild(index) {
    const steps = [
        [
            'Application builder',
            'Choose a parent and a related field in the second module. Select Test application, add a parent record and link it from the second module.',
        ],
        [
            'Visual builder',
            'Select Orders and try a quantity and unit price. Check the calculated total before reviewing files.',
        ],
        [
            'Templates',
            'Choose a destination and add a heading. Check the mobile layout before reviewing source.',
        ],
        ['Versions', 'Choose the destination and inspect its snapshots before making changes.'],
        [
            'Routes',
            'Inspect registered routes. Review protected actions, required capabilities and duplicate paths.',
        ],
        [
            'Test studio',
            'Open Generate from routes and forms. Pick a module, inspect test routes and draft a guest check. Review the expected status before running it.',
        ],
        [
            'Release preparation',
            'Open Target runtime compatibility and compare a runtime report. Then run the project checks.',
        ],
    ];
    const [name, hint] = steps[index];
    await tool(name);
    const guide = node('section');
    guide.className = 'startPanel';
    guide.append(node('strong', 'Guided build · ' + (index + 1) + ' / ' + steps.length), node('p', hint));
    const controls = bar(guide);
    if (index) controls.append(button('Previous step', () => guidedBuild(index - 1)));
    if (index < steps.length - 1) controls.append(button('Next step', () => guidedBuild(index + 1)));
    controls.append(button('End tour', () => guide.remove()));
    panel.prepend(guide);
    guide.tabIndex = -1;
    guide.focus();
    guide.scrollIntoView();
}
