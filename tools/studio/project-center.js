'use strict';

async function projectCenter() {
    const root = article('Application projects');
    await updateIndex();
    if (!root.isConnected) return;
    const groups = [
        ...new Set(
            project.modules.flatMap((m) =>
                m
                    .split('/')
                    .slice(1)
                    .map((_, i) =>
                        m
                            .split('/')
                            .slice(0, i + 1)
                            .join('/')
                    )
            )
        ),
    ];
    const row = bar(root),
        group = field(row, 'Application folder', '', ['', ...groups]);
    group.options[0].textContent = 'All modules';
    actionGroup(
        row,
        primaryButton('Create group', () => tool('Application builder')),
        button('Install application', () => tool('Packages')),
        button('Deployment checks', () => tool('Release preparation'))
    );
    const list = node('div');
    root.append(list);
    const draw = () => {
        list.replaceChildren();
        grid(
            list,
            project.modules
                .filter((m) => !group.value || m.startsWith(group.value + '/'))
                .map((module) => {
                    const { files, problems } = index.catalog[module];
                    return {
                        module,
                        id: project.ids[module],
                        issues: problems.join(', ') || '—',
                        source: button('Files', () => openModule(module)),
                        builder: files.includes('Http/Portal.php')
                            ? button('Page', () => tool('Application pages', module))
                            : files.includes('builder.json')
                              ? button('Records', () => tool('Visual builder', module))
                              : button('Inspect', () => tool('Inspector')),
                        backups: button('Versions', () => tool('Versions', module)),
                    };
                })
        );
        if (group.value)
            list.append(
                button('Package this application', async () => {
                    const path = group.value;
                    const { archive } = await api('exportGroup', { group: path });
                    download(
                        path.replaceAll('/', '-') + '.zip',
                        new Blob([Uint8Array.from(atob(archive), (c) => c.charCodeAt(0))], {
                            type: 'application/zip',
                        })
                    );
                })
            );
    };
    group.onchange = draw;
    draw();
    const infer = article('Start from existing PHP'),
        pick = bar(infer),
        module = chooseModule(pick),
        file = field(pick, 'PHP model', '', []),
        out = node('div');
    const fill = () => {
        file.replaceChildren(
            ...(index.catalog[module.value]?.files || [])
                .filter((f) => f.endsWith('.php'))
                .map((f) => new Option(f, f))
        );
        out.replaceChildren();
    };
    module.onchange = fill;
    fill();
    pick.append(
        button('Infer record fields', async () => {
            const entry = await api('inferModel', { module: module.value, file: file.value });
            out.replaceChildren(
                node(
                    'p',
                    'Review the inferred public fields. Opening a new draft keeps your original module intact.'
                )
            );
            grid(out, entry.items, false);
            out.append(button('Open as new module', () => startDefinition(entry)));
        })
    );
    infer.append(out);
    const tutorial = article('Offline walkthroughs');
    for (const [title, steps] of Object.entries({
        'Build an order screen': [
            ['Visual builder', 'Select Orders and change fields. Review the generated files.'],
            ['Commands', 'Review pending migrations before applying them.'],
            ['Database', 'Select the new table and compare its columns.'],
        ],
        'Publish reports': [
            ['Query builder', 'Choose a table and pin a query.'],
            ['Application pages', 'Choose the role and row filters. Simulate the results before publishing.'],
            ['Test studio', 'Build a test against the published route.'],
        ],
        'Install a package': [
            ['Packages', 'Select a trusted ZIP and review the manifest and every source diff.'],
            ['Dependencies', 'Resolve missing modules before booting.'],
            ['Commands', 'Review migrate --pretend, then select migrate if ready.'],
            ['Release preparation', 'Check the installed module.'],
        ],
    })) {
        const stepper = node('details');
        stepper.append(node('summary', title));
        tutorial.append(stepper);
        steps.forEach(([target, help], i) =>
            bar(
                stepper,
                node('strong', String(i + 1)),
                node('span', help),
                button('Open ' + target, () => tool(target))
            )
        );
    }
}

async function sourceVersions(initial) {
    const box = article('Source snapshots'),
        row = bar(box);
    const groups = [
        ...new Set(
            project.modules.flatMap((m) =>
                m
                    .split('/')
                    .slice(1)
                    .map((_, i) =>
                        m
                            .split('/')
                            .slice(0, i + 1)
                            .join('/')
                    )
            )
        ),
    ];
    const choices = [...project.modules, ...groups, '@templates'],
        owner = field(row, 'Source directory', initial || choices[0], choices),
        name = field(row, 'Snapshot name');
    const extra = field(box, 'Remove newer source files during restore', false, null, 'checkbox');
    box.append(
        node(
            'p',
            'Each snapshot covers one module, application group or shared template directory up to 500 KB. Migrations and identity files stay in place. Review the diff before restoring.'
        )
    );
    const history = node('div');
    const renames = node('details');
    renames.append(node('summary', 'Project class renames'));
    const ledger = node('div');
    renames.append(ledger);
    renames.ontoggle = run(async () => {
        if (!renames.open) return;
        const { items } = await api('backups', { module: '@modules' });
        ledger.replaceChildren();
        if (!items.length) ledger.append(node('p', 'No project class renames yet.'));
        else
            grid(
                ledger,
                items.map((item) => ({
                    revision: item.revision,
                    paths: item.files.join(' · '),
                    action:
                        item.reason ||
                        button('Review reversal', () =>
                            generate({ module: '@modules', kind: 'undo', revision: item.revision }, () =>
                                tool('Versions')
                            )
                        ),
                })),
                false
            );
    });
    box.append(history, renames);
    async function load(label) {
        const module = owner.value;
        const { items } = await api('snapshot', { module, label });
        if (module !== owner.value) return;
        history.replaceChildren();
        if (!groups.includes(module)) {
            const automatic = node('details');
            automatic.append(node('summary', 'Automatic revisions and file comparisons'));
            history.append(automatic);
            automatic.ontoggle = run(async () => {
                if (!automatic.open || automatic.children.length > 1) return;
                const { items } = await api('backups', { module });
                if (!items.length) {
                    automatic.append(node('p', 'No automatic revisions yet.'));
                    return;
                }
                timeline(automatic, module, items);
                grid(
                    automatic,
                    items.map((item) => ({
                        revision: item.revision,
                        files: item.files.join(' · '),
                        restore:
                            item.reason ||
                            button('Compare backup', () =>
                                generate({ module, kind: 'undo', revision: item.revision }, () =>
                                    tool('Versions', module)
                                )
                            ),
                    })),
                    false
                );
            });
        }
        grid(
            history,
            items.map((item) => ({
                name: item.label,
                created: item.id.slice(0, 15),
                discussion: reviewNotes('snapshot.' + module + '.' + item.id),
                files: button('Choose files', async () => {
                    const { files } = await api('snapshot', { module, inspect: item.id });
                    const panel = $('settings');
                    panel.replaceChildren(
                        node('h2', item.label),
                        node(
                            'p',
                            'Saved visual templates include their blueprint and compiled source together. Other files stay in place.'
                        )
                    );
                    const inputs = files.map((f) => field(panel, f, false, null, 'checkbox'));
                    showSettings(
                        primaryButton('Compare selected files', async () => {
                            const selectedFiles = files.filter((_, i) => inputs[i].checked);
                            if (!selectedFiles.length) throw Error('Choose at least one file.');
                            $('preferences').close();
                            await generate(
                                { module, kind: 'restoreSnapshot', id: item.id, selectedFiles },
                                () => tool('Versions', module)
                            );
                        })
                    );
                }),
                review: button('Compare and restore', () =>
                    generate(
                        { module, kind: 'restoreSnapshot', id: item.id, removeExtra: extra.checked },
                        () => tool('Versions', module)
                    )
                ),
            })),
            false
        );
    }
    owner.onchange = run(() => load());
    row.append(button('Capture version', () => load(name.value)));
    await load();
}

async function relationshipsStudio() {
    const box = article('Relationship designer'),
        module = chooseModule(box);
    const db = await api('database');
    const { tables, relations } = db;
    const names = Object.keys(tables).filter((t) => tables[t].some((c) => c.name === 'id'));
    if (!names.length) {
        box.append(node('p', 'Run the first migration to discover parent tables.'));
        return;
    }
    const row = bar(box),
        parent = field(row, 'Parent table', names[0], names),
        child = field(row, 'Related table', names[1] || names[0], names);
    const types = ['Many to many', 'Self reference', 'Nested child', 'Polymorphic links'];
    const kind = field(row, 'Relation type', types[0], types),
        table = field(box, 'New table name'),
        info = node('p'),
        diagram = node('div');
    box.append(info, diagram);
    function update() {
        const self = kind.value === types[1],
            nested = kind.value === types[2],
            poly = kind.value === types[3];
        child.parentElement.hidden = self || nested;
        table.value =
            parent.value + (self ? '_hierarchy' : nested ? '_children' : poly ? '_links' : '_' + child.value);
        info.textContent = poly
            ? 'Stores a source ID plus a target type and ID. Validate target types and existence in application code.'
            : self
              ? 'Create a parent and child edge table referencing the same records.'
              : nested
                ? 'Create child records with a parent reference and a name. Repeat to add nested levels.'
                : 'Create an indexed pivot table with two foreign keys.';
        drawConnections();
    }
    function drawConnections() {
        const self = kind.value === types[1],
            nested = kind.value === types[2],
            poly = kind.value === types[3];
        tracePath();
        if (chooser.open) showTables();
        diagram.replaceChildren();
        const edges = relations.map((r) => ({ from: r.from, to: r.to }));
        edges.push({ from: table.value + '.parent_id', to: parent.value + '.id' });
        if (!nested)
            edges.push({
                from: table.value + '.target_id',
                to: poly ? 'target_type.id' : (self ? parent.value : child.value) + '.id',
            });
        relationshipMap(diagram, edges, (label) => {
            const name = label.split('.')[0];
            if (names.includes(name)) {
                focus.value = name;
                inspect();
            }
        });
    }
    table.oninput = drawConnections;
    kind.onchange = parent.onchange = child.onchange = update;
    const columns = node('div');
    box.append(columns);
    const focus = field(box, 'Inspect table columns', names[0], names);
    const inspect = () => {
        const target = focus.value;
        columns.replaceChildren();
        grid(
            columns,
            tables[target].map((col) => ({
                ...col,
                links: relations
                    .filter((r) => r.from === target + '.' + col.name || r.to === target + '.' + col.name)
                    .map((r) => r.from + ' → ' + r.to)
                    .join(', '),
            }))
        );
        bar(
            columns,
            ...[
                [parent, 'Use as parent'],
                [child, 'Use as related table'],
            ].map(([input, label]) =>
                button(label, () => {
                    input.value = target;
                    update();
                })
            )
        );
    };
    const trace = builderPanel(
        box,
        'Trace relationship path',
        'Relationships',
        'Inspect the shortest chain of existing foreign keys. Drag an unused column to an ID to review a new constraint.'
    );
    const pathView = node('div');
    trace.append(pathView);
    function tracePath() {
        if (!trace.open) return;
        const seen = new Map([[parent.value, null]]);
        const queue = [parent.value];
        for (const name of queue) {
            if (name === child.value) break;
            for (const r of relations) {
                const a = r.from.split('.')[0],
                    b = r.to.split('.')[0];
                const next = name === a ? b : name === b ? a : null;
                if (next && tables[next] && !seen.has(next)) {
                    seen.set(next, name);
                    queue.push(next);
                }
            }
        }
        const path = [child.value];
        while (seen.get(path[0])) path.unshift(seen.get(path[0]));
        if (!seen.has(child.value)) path.unshift(parent.value);
        pathView.replaceChildren(
            node(
                'p',
                seen.has(child.value) ? path.join(' ↔ ') : 'No existing path between the selected tables.'
            )
        );
        tableDiagram(
            pathView,
            {
                ...db,
                tables: Object.fromEntries(path.map((t) => [t, tables[t]])),
                relations: relations.filter((r) =>
                    [r.from, r.to].every((k) => path.includes(k.split('.')[0]))
                ),
            },
            module,
            (name) => {
                focus.value = name;
                inspect();
            },
            false
        );
    }
    trace.ontoggle = tracePath;
    const chooser = builderPanel(
        box,
        'Connect tables',
        'Relationships',
        'Pick a parent, then a related table. Drag a parent onto another table to set both ends. Review the migration before saving.'
    );
    const filters = bar(chooser);
    const search = field(filters, 'Filter tables');
    const side = field(filters, 'Assign table to', 'Parent', ['Parent', 'Related']);
    const cards = node('div');
    cards.className = 'builderTiles';
    chooser.append(cards);
    const selection = builderNotice(chooser);
    const choosePair = (first, second) => {
        parent.value = first;
        child.value = second;
        kind.value = first === second ? types[1] : types[0];
        focus.value = first;
        inspect();
        update();
        side.value = 'Parent';
    };
    function showTables() {
        cards.replaceChildren();
        const matches = names.filter((n) => n.toLowerCase().includes(search.value.trim().toLowerCase()));
        selection.textContent =
            parent.value +
            ' → ' +
            (kind.value === types[1] ? parent.value : kind.value === types[2] ? table.value : child.value) +
            ' · ' +
            matches.length +
            ' matching tables';
        for (const name of matches.slice(0, 60)) {
            const tile = button(name, () => {
                if (side.value === 'Parent') {
                    parent.value = name;
                    side.value = 'Related';
                    focus.value = name;
                    inspect();
                    update();
                } else choosePair(parent.value, name);
                cards.children[matches.indexOf(name)]?.focus();
            });
            tile.append(
                node(
                    'small',
                    tables[name].length +
                        ' columns · ' +
                        relations.filter((r) => [r.from, r.to].some((key) => key.startsWith(name + '.')))
                            .length +
                        ' links'
                )
            );
            tile.setAttribute(
                'aria-pressed',
                String(name === parent.value || (!child.parentElement.hidden && name === child.value))
            );
            tile.draggable = true;
            tile.ondragstart = (e) => e.dataTransfer.setData('application/x-studio-table', name);
            tile.ondragover = (e) => e.preventDefault();
            tile.ondrop = (e) => {
                e.preventDefault();
                const origin = e.dataTransfer.getData('application/x-studio-table');
                if (names.includes(origin)) choosePair(origin, name);
            };
            cards.append(tile);
        }
        if (matches.length > 60)
            cards.append(node('small', 'Showing the first 60. Narrow the table filter to see more.'));
    }
    search.oninput = showTables;
    chooser.ontoggle = showTables;
    focus.onchange = inspect;
    inspect();
    update();
    box.append(
        primaryButton('Review relationship migration', () => {
            const self = kind.value === types[1],
                nested = kind.value === types[2],
                poly = kind.value === types[3];
            if (Object.hasOwn(tables, table.value)) throw Error('Choose a new table name.');
            if (!self && !poly && !nested && parent.value === child.value)
                throw Error('Select Self reference to link the same table.');
            const fields = [
                { name: 'parent_id', type: 'bigInteger', references: parent.value, index: 'index' },
            ];
            if (nested) fields.push({ name: 'name', type: 'string', size: 160 });
            else {
                if (poly) fields.push({ name: 'target_type', type: 'string', size: 80 });
                fields.push({
                    name: 'target_id',
                    type: 'bigInteger',
                    references: poly ? '' : self ? parent.value : child.value,
                    index: 'index',
                });
            }
            return generate({
                module: module.value,
                kind: 'migration',
                table: table.value,
                fields,
                unique: true,
                composite: nested ? '' : fields.map((f) => f.name).join(','),
            });
        })
    );
}

function parsePageHTML(source) {
    if (source.length > 100000) throw Error('Use up to 100 KB of HTML.');
    const template = document.createElement('template');
    template.innerHTML = source;
    for (const bad of template.content.querySelectorAll(
        'script,style,iframe,object,embed,svg,noscript,template'
    ))
        bad.remove();
    let count = 0;
    function visit(el, depth) {
        if (depth > 5 || ++count > 80) throw Error('Import at most 80 elements and five levels.');
        const tag = el.tagName;
        if (
            ['DIV', 'MAIN', 'SECTION', 'ARTICLE', 'NAV', 'HEADER', 'FOOTER', 'UL', 'OL'].includes(tag) &&
            el.children.length
        ) {
            return {
                ...designBlock('Container'),
                flow: 'Stack',
                children: [...el.childNodes].flatMap((n) =>
                    n.nodeType === 1
                        ? [visit(n, depth + 1)]
                        : n.textContent.trim()
                          ? [{ type: 'Text', text: n.textContent.trim() }]
                          : []
                ),
            };
        }
        const url = el.getAttribute(tag === 'IMG' ? 'src' : 'href');
        const type =
            {
                H1: 'Title',
                H2: 'Heading',
                H3: 'Heading',
                HR: 'Divider',
                BLOCKQUOTE: 'Quote',
                A: 'Link',
                IMG: 'Image',
            }[tag] || 'Text';
        const block = { type, text: el.getAttribute('alt') || el.textContent.trim() };
        if (['Image', 'Link'].includes(type)) {
            if (/^\/(?!\/)[a-zA-Z0-9./_?&=#%-]*$/.test(url || '')) block.url = url;
            else block.type = 'Text';
        }
        return block;
    }
    const blocks = [...template.content.children].map((el) => visit(el, 0));
    if (!blocks.length) throw Error('Paste HTML elements with readable content.');
    return blocks;
}

async function designCenter() {
    const box = article('Reusable component'),
        row = bar(box),
        name = field(row, 'Component name', 'Notice'),
        prop = field(row, 'Text property', 'title'),
        slot = field(row, 'Slot name', 'content'),
        variant = field(row, 'Variant', 'Card', ['Card', 'Tint', 'Plain']),
        event = field(row, 'Event name', 'notice.open');
    box.append(
        node(
            'p',
            'Build a layout with a named slot. Insert it with Component and map its properties and slot templates. Event names are exposed as data-studio-event on a button.'
        )
    );
    box.append(
        button('Open component in Templates', () => {
            if (![prop.value, slot.value].every((v) => /^[a-zA-Z][a-zA-Z0-9_]*$/.test(v)))
                throw Error('Use simple property and slot names.');
            return tool('Templates', {
                definition: {
                    type: 'layout',
                    title: name.value,
                    items: [
                        { type: 'Heading', text: '{{' + prop.value + '}}', style: variant.value },
                        { type: 'Block', name: slot.value, text: 'Slot content' },
                        ...(event.value ? [{ type: 'Event', text: 'Open', event: event.value }] : []),
                    ],
                },
            });
        })
    );
    const html = article('Import HTML'),
        source = node('textarea');
    source.setAttribute('aria-label', 'HTML source');
    source.rows = 6;
    html.append(
        node(
            'p',
            'Convert headings, text, sections, local links and images. Styles and scripts are discarded.'
        ),
        source,
        button('Convert to editable layers', () =>
            tool('Templates', {
                definition: { type: 'template', title: 'Imported', items: parsePageHTML(source.value) },
            })
        )
    );
    const campaign = article('Email campaigns and notifications'),
        views = (await api('viewLibrary')).views;
    const controls = bar(campaign),
        module = chooseModule(controls),
        className = field(controls, 'Campaign class', 'MonthlyUpdate'),
        view = field(controls, 'Message template', '', ['', ...views.map((v) => v.ref)]),
        subject = field(controls, 'Subject');
    campaign.append(
        node(
            'p',
            'Generate a queue helper for up to 100 opted-in recipients. The application supplies addresses, delay and view data. Studio sends no mail.'
        ),
        button('Review campaign helper', () => {
            if (!view.value) throw Error('Choose a message template.');
            return generate({
                kind: 'campaign',
                module: module.value,
                name: className.value,
                reference: view.value,
                subject: subject.value,
            });
        })
    );
}

const pinnedBuilders = [];
let activePin;
function parkBuilder() {
    if (!activePin) return;
    const tab = activePin;
    activePin = null;
    tab.content = document.createDocumentFragment();
    tab.content.append(...panel.childNodes);
    Object.assign(tab, {
        builderKeys,
        activeJournal,
        flushBuilderDraft,
        helpController,
        scroll: window.scrollY,
    });
    helpController = null;
    flushBuilderDraft = () => {};
    updatePins();
}
function updatePins() {
    const nav = $('pinnedTools');
    nav.hidden = !pinnedBuilders.length;
    nav.replaceChildren();
    for (const tab of pinnedBuilders) {
        const activate = button(tab.title, () => {
            if (activePin === tab) return;
            cacheTab();
            show('panel', tab.title, 'Studio / Pinned builder');
            panel.replaceChildren(tab.content);
            activePin = tab;
            builderKeys = tab.builderKeys;
            activeJournal = tab.activeJournal;
            flushBuilderDraft = tab.flushBuilderDraft;
            helpController = tab.helpController;
            builderKeys?.resume?.();
            for (const el of $('tools').querySelectorAll('[data-tool]'))
                el.classList.toggle('selected', el.dataset.tool === (tab.tool || tab.title));
            updatePins();
            window.scrollTo(0, tab.scroll);
        });
        activate.setAttribute('aria-pressed', String(activePin === tab));
        activate.draggable = true;
        activate.ondragstart = (e) =>
            e.dataTransfer.setData('application/x-pin', String(pinnedBuilders.indexOf(tab)));
        activate.ondragover = (e) => e.preventDefault();
        activate.ondrop = (e) => {
            e.preventDefault();
            const index = e.dataTransfer.getData('application/x-pin');
            if (index !== '' && pinnedBuilders[index]) {
                pinnedBuilders.splice(
                    pinnedBuilders.indexOf(tab),
                    0,
                    pinnedBuilders.splice(Number(index), 1)[0]
                );
                updatePins();
            }
        };
        const close = button('×', () => {
            if (activePin === tab) activePin = null;
            else if (!confirm('Close this pinned draft? Unsaved edits may be lost.')) return;
            else tab.helpController?.abort();
            pinnedBuilders.splice(pinnedBuilders.indexOf(tab), 1);
            updatePins();
        });
        close.setAttribute('aria-label', 'Unpin ' + tab.title);
        nav.append(activate, close);
    }
}
function pinBuilder() {
    if (activePin || $('panel').hidden) return;
    if (pinnedBuilders.length >= 8) throw Error('Close a pinned tab first.');
    activePin = { title: $('title').textContent };
    pinnedBuilders.push(activePin);
    updatePins();
}

function workspaceNavigation() {
    const toolsNav = $('tools');
    const items = [...toolsNav.children];
    const groups = {
        Build: [
            'Dashboard',
            'Projects',
            'Application builder',
            'Application pages',
            'Visual builder',
            'Templates',
            'Design library',
            'Documents',
            'Media',
        ],
        Data: [
            'Database',
            'Relationships',
            'Query builder',
            'Live dashboard',
            'Scheduled workflows',
            'Integrations',
            'API client',
        ],
        Develop: [
            'Workspace',
            'Search',
            'Versions',
            'Backups',
            'Git',
            'Dependencies',
            'Packages',
            'Extensions',
            'Documentation',
            'Translations',
        ],
        Verify: [
            'Test studio',
            'Tests',
            'Release preparation',
            'Inspector',
            'Routes',
            'Permissions',
            'Workflow runs',
            'Operations',
            'Logs',
            'Commands',
            'Cache',
        ],
        Settings: ['Studio workspace', 'Project settings', 'Config manager', 'Environment manager'],
    };
    for (const [name, labels] of Object.entries(groups)) {
        const members = items.filter((el) => labels.includes(el.dataset.tool));
        const groupKey = 'studio.fold.' + name;
        const expanded = localStorage.getItem(groupKey) !== '1';
        for (const item of members) {
            item.dataset.group = name;
            item.classList.toggle('folded', !expanded);
        }
        const toggle = button(name, () => {
            localStorage.setItem(groupKey, toggle.getAttribute('aria-expanded') === 'true' ? '1' : '0');
            const open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', String(open));
            for (const item of members) item.classList.toggle('folded', !open);
        });
        toggle.className = 'toolHeading';
        toggle.setAttribute('aria-expanded', String(expanded));
        toolsNav.append(toggle, ...members);
    }
    for (const item of items) {
        item.oncontextmenu = (e) => {
            e.preventDefault();
            const name = item.dataset.tool;
            const box = $('settings');
            box.replaceChildren(node('h2', name));
            showSettings(
                button('Open and pin', async () => {
                    $('preferences').close();
                    await tool(name);
                    pinBuilder();
                }),
                button('Assign shortcut', () => {
                    $('preferences').close();
                    return tool('Studio workspace', name);
                })
            );
        };
    }
    const pin = button('Pin tab', pinBuilder);
    pin.id = 'pinBuilder';
    pin.prepend(studioIcon('M9 4h6l-1 6 4 4H6l4-4zM12 14v7'));
    $('crumb').after(pin);
    const resize = field(
        document.querySelector('aside'),
        'Sidebar width',
        localStorage.getItem('studio.side') || 226,
        null,
        'range'
    );
    resize.min = 190;
    resize.max = 380;
    resize.value = localStorage.getItem('studio.side') || 238;
    resize.oninput = () => {
        document.body.style.setProperty('--side', resize.value + 'px');
        localStorage.setItem('studio.side', resize.value);
    };
    resize.oninput();
    document.addEventListener('keydown', (e) => {
        if (!e.altKey || !e.shiftKey || e.ctrlKey || e.metaKey || document.querySelector('dialog[open]'))
            return;
        const target = JSON.parse(localStorage.getItem('studio.shortcuts') || '{}')[e.code];
        if (target && Object.hasOwn(tools, target)) {
            e.preventDefault();
            run(() => tool(target))();
        }
    });
}
function workspaceOptions(defaultTool) {
    const box = article('Tool shortcuts'),
        row = bar(box);
    const pick = field(row, 'Tool shortcut target', defaultTool || 'Templates', Object.keys(tools)),
        key = field(row, 'Alt + Shift +', 'A', [...'ABCDEFGHIJKLMNOPQRSTUVWXYZ']);
    const output = node('div'),
        shortcuts = JSON.parse(localStorage.getItem('studio.shortcuts') || '{}');
    const render = () => {
        localStorage.setItem('studio.shortcuts', JSON.stringify(shortcuts));
        output.replaceChildren();
        grid(
            output,
            Object.entries(shortcuts).map(([code, target]) => ({
                key: 'Alt + Shift + ' + code.slice(3),
                target,
                remove: dangerButton('Remove', () => {
                    delete shortcuts[code];
                    render();
                }),
            })),
            false
        );
    };
    row.append(
        button('Assign shortcut', () => {
            shortcuts['Key' + key.value] = pick.value;
            render();
        })
    );
    box.append(output);
    render();
    const history = article('Builder history');
    history.append(
        node(
            'p',
            'Select an edit to undo or redo through that point. Source changes on disk use Versions and Backups.'
        )
    );
    for (const [name, stack, forward] of [
        ['Undo', pastDesigns, false],
        ['Redo', futureDesigns, true],
    ]) {
        const items = [...stack].reverse();
        items.forEach((entry, i) =>
            history.append(
                button(name + ' ' + (i + 1) + ' · ' + entry.page, async () => {
                    for (let n = 0; n <= i; n++) await travelDesigns(forward);
                })
            )
        );
    }
    if (!pastDesigns.length && !futureDesigns.length)
        history.append(node('p', 'No builder edits in this session.'));
}

function designShortcuts(rail, pick, get, remember, draw) {
    const search = field(rail, 'Find a block');
    pick.parentElement.before(search.parentElement);
    search.oninput = () => {
        let first;
        for (const option of pick.options) {
            option.hidden = !option.value.toLowerCase().includes(search.value.toLowerCase());
            if (!option.hidden) first ??= option;
        }
        if (first) pick.value = first.value;
    };
    const themeTools = node('details');
    themeTools.append(node('summary', 'Saved themes'));
    const scope = 'application.themes',
        name = field(themeTools, 'Theme name', 'Default'),
        pickTheme = field(themeTools, 'Saved theme', '', []);
    const load = async () => {
        const { items } = await api('sharedDrafts', { scope });
        pickTheme.replaceChildren(...items.map((i) => new Option(i.label, i.id)));
    };
    run(load)();
    bar(
        themeTools,
        button('Save theme', async () => {
            const data = Object.fromEntries(
                [
                    'theme',
                    'accent',
                    'background',
                    'ink',
                    'space',
                    'density',
                    'width',
                    'mobile',
                    'tablet',
                    'breakpoints',
                    'tokens',
                ].map((k) => [k, get()[k]])
            );
            await api('sharedDrafts', { scope, label: name.value, data });
            await load();
        }),
        button('Apply theme', async () => {
            if (!pickTheme.value) throw Error('Save a theme first.');
            const { data } = await api('sharedDrafts', { scope, id: pickTheme.value });
            remember();
            Object.assign(get(), data);
            draw();
        })
    );
    return { search, themeTools };
}

// Capture only builder definitions. Never save sample query results, uploads or API responses.
function recoveryDraft(root, scope, read, restore, eventRoot = root) {
    const key = 'studio.recovery.' + project.workspace + '.' + scope;
    const controls = bar(root);
    const historyKey = key + '.history';
    const page = $('title').textContent;
    const across = scope !== 'module';
    let last = JSON.stringify(read());
    const versions = field(controls, 'Draft revisions', '', []);
    const history = () => {
        try {
            const data = JSON.parse(sessionStorage.getItem(historyKey) || '[]');
            if (Array.isArray(data)) return data.filter((e) => typeof e?.serial === 'string');
        } catch {}
        return [];
    };
    function refresh() {
        versions.replaceChildren(
            ...history().map(
                (e, i) => new Option('#' + (i + 1) + ' · ' + new Date(e.time).toLocaleTimeString(), i)
            )
        );
    }
    refresh();
    async function replay(serial) {
        await restore(JSON.parse(serial));
        sessionStorage.setItem(key, serial);
        last = serial;
    }
    if (across) {
        activeJournal = { key: () => key, replay };
        controls.append(
            button('Undo across builders', () => travelDesigns(false)),
            button('Redo across builders', () => travelDesigns(true))
        );
    }
    const restoreButton = button('Recover draft', async () => {
        let saved;
        try {
            saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        } catch {
            throw Error('This draft could not be read. Forget it or continue editing.');
        }
        if (saved && confirm('Restore this tab’s last autosaved draft?')) await replay(JSON.stringify(saved));
    });
    controls.append(
        restoreButton,
        button('Restore revision', async () => {
            const entry = history()[versions.selectedIndex];
            if (!entry) throw Error('No draft revision selected.');
            if (confirm('Replace this draft with the selected revision?')) await replay(entry.serial);
        }),
        button('Forget draft', () => {
            sessionStorage.removeItem(key);
            sessionStorage.removeItem(historyKey);
            for (const stack of [pastDesigns, futureDesigns])
                for (let i = stack.length - 1; i >= 0; i--) if (stack[i].key === key) stack.splice(i, 1);
            refresh();
            failedDrafts.delete(key);
            controls.hidden = true;
        })
    );
    controls.hidden = !sessionStorage.getItem(key);
    function save() {
        if (!root.isConnected || root.hidden || eventRoot.hidden) return;
        try {
            const serial = JSON.stringify(read());
            if (serial === last || replaying) return;
            const entries = history();
            const now = Date.now();
            if (now - entries[0]?.time < 1500) entries.shift();
            entries.unshift({ time: now, serial });
            if (!entries[1]) entries.push({ time: now, serial: last });
            sessionStorage.setItem(key, serial);
            sessionStorage.setItem(historyKey, JSON.stringify(entries.slice(0, 10)));
            if (across) {
                pastDesigns.push({
                    key,
                    page,
                    option: scope.startsWith('pages.') ? scope.slice(6) : undefined,
                    before: last,
                    after: serial,
                });
                if (pastDesigns.length > 40) pastDesigns.shift();
                futureDesigns.length = 0;
            }
            last = serial;
            refresh();
            failedDrafts.delete(key);
            controls.hidden = false;
        } catch {
            failedDrafts.add(key);
            message('The browser could not save this draft.', true);
        }
    }
    eventRoot.addEventListener('input', () => queueMicrotask(save));
    eventRoot.addEventListener('change', () => queueMicrotask(save));
    eventRoot.addEventListener('drop', () => queueMicrotask(save));
    eventRoot.addEventListener('click', (e) => {
        if (
            e.target.closest('button') &&
            !controls.contains(e.target) &&
            /^(Add |Remove|Earlier|Later|Use LPHP|.* starter$)/.test(e.target.textContent)
        )
            queueMicrotask(save);
    });
}

function workflowCanvas(host, fields, targets, values, rules, draw) {
    if (!targets.length) return;
    const canvas = node('details');
    canvas.className = 'ruleCanvas';
    canvas.append(node('summary', 'Connect workflow nodes'));
    host.append(canvas);
    const tray = bar(canvas);
    const stages = ['Trigger', 'Condition', 'Match', 'Otherwise'];
    const sockets = bar(canvas),
        destinations = [];
    const result = node('div');
    const trigger = field(result, 'Trigger event', 'create', ['create', 'update', 'save']);
    const comparable = fields.filter((f) => !f.relation);
    const test = field(
        result,
        'Compare field',
        comparable[0].name,
        comparable.map((f) => f.name)
    );
    const comparison = field(result, 'Test operator', 'is', ['is', 'is not', 'above', 'below']);
    const value = field(result, 'Expected input');
    test.onchange = () => {
        const current = comparable.find((f) => f.name === test.value);
        const numeric = ['integer', 'bigInteger', 'decimal'].includes(current.type);
        const operators = numeric ? ['is', 'is not', 'above', 'below'] : ['is', 'is not'];
        comparison.replaceChildren(...operators.map((op) => new Option(op, op)));
        value.type = numeric ? 'number' : 'text';
        value.step = current.type === 'decimal' ? 'any' : '1';
    };
    test.onchange();
    const target = field(
        result,
        'Change field',
        targets[0].name,
        targets.map((f) => f.name)
    );
    const yes = field(result, 'When true', '', []),
        no = field(result, 'When false', '', []);
    target.onchange = () => {
        const options = values(targets.find((f) => f.name === target.value));
        yes.replaceChildren(...options.map((s) => new Option(s, s)));
        no.replaceChildren(new Option('Leave unchanged', ''), ...options.map((s) => new Option(s, s)));
    };
    target.onchange();
    const extra = node('div'),
        draft = {};
    workflowConditions(extra, draft, fields, values);
    const groups = [[trigger], [test, comparison, value], [target, yes], [no]];
    for (const [i, label] of stages.entries()) {
        const socket = node('fieldset');
        socket.append(node('legend', label));
        sockets.append(socket);
        const connect = () => {
            for (const input of groups[i]) socket.append(input.parentElement);
            if (i === 1) socket.append(extra);
            socket.classList.add('connected');
            groups[i][0].focus();
        };
        const b = button('＋ ' + label, connect);
        b.draggable = true;
        b.ondragstart = (e) => e.dataTransfer.setData('application/x-rule', label);
        socket.ondragover = (e) => e.preventDefault();
        socket.ondrop = (e) => {
            e.preventDefault();
            if (e.dataTransfer.getData('application/x-rule') === label) connect();
        };
        tray.append(b);
        destinations.push(socket);
    }
    canvas.append(
        button('Append connected rule', () => {
            if (
                !destinations.slice(0, 3).every((s) => s.classList.contains('connected')) ||
                !value.value ||
                draft.checks?.some((check) => !check.equals) ||
                !yes.value
            )
                throw Error('Connect trigger, condition and match. Supply an expected input and a result.');
            rules.push({
                ...draft,
                event: trigger.value,
                when: test.value,
                comparison: comparison.value,
                equals: value.value,
                target: target.value,
                value: yes.value,
                otherwise: no.value,
            });
            draw();
        })
    );
}

function validationOverview(host, fields, edit) {
    const box = node('details');
    box.append(node('summary', 'Validation rules by field'));
    host.append(box);
    box.ontoggle = () => {
        if (!box.open) return;
        box.replaceChildren(box.firstChild);
        grid(
            box,
            fields.map((f, index) => ({
                field: f.label || f.name,
                required: f.requiredWhen || (f.required ? 'Always' : 'Optional'),
                visible: f.condition || 'Always',
                limits: [
                    f.minimum !== '' && f.minimum != null ? 'Min ' + f.minimum : '',
                    f.maximum !== '' && f.maximum != null ? 'Max ' + f.maximum : '',
                    f.format,
                ]
                    .filter(Boolean)
                    .join(' · '),
                message: f.errorText || 'Default',
                action: button('Edit rules', () => edit(index)),
            })),
            false
        );
    };
}

function installChecklist(box) {
    const key = 'studio.installation.' + project.workspace;
    const module = sessionStorage.getItem(key);
    if (!module) return;
    const step = article('Finish installation · ' + module, box);
    step.append(
        node('p', 'The package is on disk. Check discovery and dependencies before running its migrations.')
    );
    const results = node('div');
    const next = button('Preview pending migrations', async () => {
        const { exit, output } = await api('command', { command: 'migrate --pretend' });
        results.replaceChildren(node('pre', output));
        if (exit === 0)
            bar(
                results,
                button('Open migration command', () => tool('Commands', 'migrate')),
                button('Open tests', () => tool('Tests')),
                button('Finish checklist', () => {
                    sessionStorage.removeItem(key);
                    step.remove();
                })
            );
    });
    next.hidden = true;
    bar(
        step,
        button('Verify installed modules', async () => {
            next.hidden = true;
            await updateIndex();
            const runtime = await api('inspect');
            const members = project.modules.filter((m) => m === module || m.startsWith(module + '/'));
            const entries = members.map((m) => ({
                module: m,
                loaded: runtime.moduleIds.includes(project.ids[m]),
                issues: index.catalog[m].problems.join(', '),
            }));
            results.replaceChildren();
            grid(results, entries, false);
            if (entries.length && entries.every((m) => m.loaded && !m.issues)) next.hidden = false;
            else results.append(node('p', 'Check config/modules.php and resolve any reported issues.'));
        }),
        button('Check dependencies', () => tool('Dependencies')),
        next,
        button('Dismiss checklist', () => {
            sessionStorage.removeItem(key);
            step.remove();
        })
    );
    step.append(results);
}

// This runner operates on test records only. No application actions are dispatched.
function ruleDebugger(host, fields, rules, redraw) {
    const box = node('details');
    box.append(node('summary', 'Workflow debugger and regression cases'));
    host.append(box);
    const editable = () => rules.filter((r) => ['create', 'update', 'save'].includes(r.event));
    const row = bar(box);
    const event = field(row, 'Simulate event', 'create', ['create', 'update']);
    const stop = field(row, 'Pause before rule', 'None', ['None', ...rules.map((_, i) => String(i + 1))]);
    const cases = node('textarea');
    cases.setAttribute('aria-label', 'Workflow test cases');
    cases.rows = 7;
    cases.style.width = '100%';
    const example = editable()[0];
    cases.value = JSON.stringify(
        [
            {
                input: example?.when ? { [example.when]: example.equals } : {},
                expected: example ? { [example.target]: example.value } : {},
            },
        ],
        null,
        2
    );
    const output = node('div');
    box.append(
        node(
            'p',
            'Enter up to 100 cases with input and expected field values. This simulates ordered field assignments on normalized data. Validation, permissions, buttons and notifications are excluded.'
        ),
        cases,
        output
    );
    const runs = (host.testRuns ??= []);
    const log = node('details'),
        list = node('div');
    log.append(
        node('summary', 'Simulation history'),
        node(
            'p',
            'Replay test input against current rules without saving any records or sending notifications. History lasts until you leave the builder.'
        ),
        list
    );
    box.append(log);
    function renderRuns() {
        list.replaceChildren();
        for (const snapshot of runs) {
            const item = node('details');
            item.append(
                node('summary', snapshot.title),
                button('Replay simulation', () => {
                    event.value = snapshot.event;
                    cases.value = snapshot.input;
                    stop.value = 'None';
                    clear();
                    advance('Run cases');
                }),
                button('Download trace', () => downloadData('workflow-trace.json', snapshot))
            );
            item.ontoggle = () => {
                if (item.open && !item.querySelector('table')) grid(item, snapshot.trace, false);
            };
            list.append(item);
        }
    }
    renderRuns();
    let runner, trace, results, coverage;
    const normalize = (value) => (typeof value === 'boolean' ? String(Number(value)) : String(value));
    function assignment(record, rule) {
        const match = workflowMatches(rule, (key) => record.get(key));
        const next = match ? rule.value : rule.otherwise;
        return { match, next };
    }
    // Capture the current field assignments as suggested expectations, never run side effects.
    function suggestCases() {
        const active = editable().filter((r) => ['save', event.value].includes(r.event));
        if (!active.length) throw Error('Choose an event with at least one assignment.');
        const inputs = new Map();
        for (const r of active) {
            const seed = {};
            const target = fields.find((f) => f.name === r.target);
            const choices = (f) =>
                ['toggle', 'checkbox'].includes(f?.widget)
                    ? ['0', '1']
                    : (f?.choices || '')
                          .split(',')
                          .map((v) => v.trim())
                          .filter(Boolean);
            seed[r.target] = choices(target).find((v) => v !== r.value) ?? r.value;
            if (!r.when) {
                inputs.set(JSON.stringify(seed), seed);
                continue;
            }
            const probes = [r, ...(r.checks || [])].map((condition) => {
                const field = fields.find((f) => f.name === condition.when);
                const equal = String(condition.equals ?? '');
                const values = choices(field);
                const numeric = ['integer', 'decimal', 'bigInteger'].includes(field?.type);
                const candidates = [equal];
                if (numeric && Number.isFinite(Number(equal)))
                    candidates.push(String(Number(equal) - 1), String(Number(equal) + 1));
                else if (values.length) candidates.push(...values.filter((v) => v !== equal).slice(0, 1));
                else candidates.push(equal + '-other');
                return { condition, candidates };
            });
            // Hold the other checks true for AND and false for OR while probing each boundary.
            for (const { condition, candidates } of probes) {
                seed[condition.when] =
                    candidates.find((v) => workflowMatches(condition, () => v) === (r.combine !== 'any')) ??
                    candidates[0];
            }
            for (const { condition, candidates } of probes)
                for (const value of candidates) {
                    const input = { ...seed, [condition.when]: value };
                    inputs.set(JSON.stringify(input), input);
                }
        }
        const suggestions = [...inputs.values()].slice(0, 100).map((input) => {
            const record = new Map(Object.entries(input));
            const targets = new Set();
            for (const rule of active) {
                const { match, next } = assignment(record, rule);
                targets.add(rule.target);
                if (next) record.set(rule.target, next);
                const nested = [];
                const reject = (!match && rule.reject) || nestedSteps(rule, match, record, nested);
                if (reject) return { input, reject };
                for (const step of nested) targets.add(step.field);
            }
            const expected = Object.fromEntries(
                [...targets].filter((key) => record.has(key)).map((key) => [key, record.get(key)])
            );
            return { input, expected };
        });
        clear();
        const draft = node('textarea');
        draft.setAttribute('aria-label', 'Suggested workflow cases');
        draft.rows = 9;
        draft.style.width = '100%';
        draft.readOnly = true;
        draft.value = JSON.stringify(suggestions, null, 2);
        output.append(
            node(
                'p',
                'Review these examples for ' +
                    event.value +
                    '. Expected values reflect current assignments. Check field limits and adjust expectations after copying.'
            ),
            draft,
            button('Use suggested cases', () => {
                cases.value = draft.value;
                clear();
                cases.focus();
            })
        );
    }
    function* execute() {
        const data = JSON.parse(cases.value);
        if (!Array.isArray(data) || !data.length || data.length > 100)
            throw Error('Supply 1–100 test cases.');
        const names = new Set(fields.map((f) => f.name));
        const isRecord = (x) =>
            x &&
            typeof x === 'object' &&
            !Array.isArray(x) &&
            Object.entries(x).every(
                ([k, v]) => names.has(k) && ['number', 'string', 'boolean'].includes(typeof v)
            );
        for (const [i, test] of data.entries()) {
            const expectFailure = typeof test?.reject === 'string' && test.reject.length > 0;
            if (
                !isRecord(test?.input) ||
                (expectFailure
                    ? test.expected !== undefined
                    : !isRecord(test.expected) || !Object.keys(test.expected).length)
            )
                throw Error(
                    'Case ' + (i + 1) + ' needs known fields and either expected values or a reject message.'
                );
            const record = new Map(Object.entries(test.input));
            let rejected;
            for (const [j, rule] of rules.entries()) {
                if (!['save', event.value].includes(rule.event)) continue;
                yield { index: j + 1, record: Object.fromEntries(record), sample: i + 1 };
                const { match, next } = assignment(record, rule);
                coverage.add(j + ':' + match);
                trace.push({
                    sample: i + 1,
                    rule: j + 1,
                    branch: match ? 'Match' : 'Otherwise',
                    field: rule.target,
                    before: record.get(rule.target),
                    after: next || 'Skipped',
                });
                if (!match && rule.reject) {
                    rejected = rule.reject;
                    break;
                }
                if (next) record.set(rule.target, next);
                const nested = [];
                rejected = nestedSteps(rule, match, record, nested);
                for (const entry of nested)
                    trace.push({
                        sample: i + 1,
                        rule: j + 1 + ' ' + entry.step,
                        branch: entry.branch,
                        field: entry.field,
                        before: entry.before,
                        after: entry.after,
                    });
                if (rejected) break;
            }
            const errors = Object.entries(test.expected || {})
                .filter(([key, v]) => !record.has(key) || normalize(record.get(key)) !== normalize(v))
                .map(([key]) => key);
            if ((rejected || '') !== (test.reject || ''))
                errors.push(rejected ? 'Rejected · ' + rejected : 'Expected rejection · ' + test.reject);
            results.push({
                sample: i + 1,
                result: errors.length ? 'Failed' : 'Passed',
                mismatch: errors.join(', '),
                actual: Object.fromEntries(record),
            });
        }
    }
    let cursor;
    const clear = () => {
        runner = null;
        output.replaceChildren();
    };
    host.detachRuleDebugger?.();
    host.detachRuleDebugger = () => host.removeEventListener('input', clear);
    host.addEventListener('input', clear);
    function advance(mode) {
        if (!runner || mode === 'Run cases') {
            clear();
            trace = [];
            results = [];
            coverage = new Set();
            runner = execute();
            cursor = runner.next();
        } else cursor = runner.next();
        if (mode !== 'Single step')
            while (!cursor.done && String(cursor.value.index) !== stop.value) cursor = runner.next();
        output.replaceChildren();
        if (cursor.done) {
            runner = null;
            runs.unshift({
                title:
                    new Date().toLocaleTimeString() +
                    ' · ' +
                    event.value +
                    ' · ' +
                    results.filter((r) => r.result === 'Passed').length +
                    '/' +
                    results.length +
                    ' passed',
                event: event.value,
                input: cases.value,
                trace,
            });
            runs.length = Math.min(10, runs.length);
            renderRuns();
            const total = editable()
                .filter((r) => [event.value, 'save'].includes(r.event))
                .reduce((n, r) => n + (r.when ? 2 : 1), 0);
            output.append(
                node(
                    'strong',
                    results.filter((r) => r.result === 'Passed').length +
                        ' / ' +
                        results.length +
                        ' cases passed · ' +
                        coverage.size +
                        ' / ' +
                        total +
                        ' branches reached'
                )
            );
        } else
            output.append(
                node(
                    'pre',
                    'Case ' +
                        cursor.value.sample +
                        ' · paused before rule ' +
                        cursor.value.index +
                        '\n' +
                        JSON.stringify(cursor.value.record, null, 2)
                )
            );
        if (results.length) grid(output, results, false);
        if (trace.length) grid(output, trace, false);
    }
    const controls = bar(
        box,
        ...['Run cases', 'Single step', 'Continue'].map((label) =>
            button(label, () => {
                try {
                    advance(label);
                } catch (err) {
                    clear();
                    throw err;
                }
            })
        )
    );
    output.before(controls);
    controls.append(
        button('Suggest branch cases', suggestCases),
        button('Download cases', () => downloadData('workflow-cases.json', JSON.parse(cases.value)))
    );
    const scope = 'rules.' + fields.map((f) => f.name).join('.');
    const set = field(box, 'Rule set name');
    const stored = field(box, 'Reusable assignments', '', []);
    async function refresh(data = {}) {
        const { items } = await api('sharedDrafts', { scope, ...data });
        stored.replaceChildren(...items.map((x) => new Option(x.label, x.id)));
    }
    bar(
        box,
        primaryButton('Save assignments', () => {
            if (!editable().length) throw Error('Add a create, save or update rule first.');
            const assignments = editable().map(
                ({
                    event,
                    when,
                    equals,
                    comparison,
                    checks,
                    combine,
                    alternative,
                    branches,
                    reject,
                    target,
                    value,
                    otherwise,
                }) => ({
                    event,
                    when,
                    equals,
                    comparison,
                    checks,
                    combine,
                    target,
                    value,
                    otherwise,
                    alternative,
                    branches,
                    reject,
                })
            );
            return refresh({ label: set.value, data: { assignments } });
        }),
        button('List assignments', () => refresh()),
        button('Append assignments', async () => {
            if (!stored.value) throw Error('List saved assignments first.');
            const { data } = await api('sharedDrafts', { scope, id: stored.value });
            rules.push(...data.assignments);
            redraw();
        })
    );
}

function workflowMatches(rule, read) {
    const check = (condition) => {
        if (!condition.when) return true;
        const raw = read(condition.when) ?? '';
        const value = typeof raw === 'boolean' ? String(Number(raw)) : String(raw);
        if (condition.comparison === 'above') return value !== '' && Number(value) > Number(condition.equals);
        if (condition.comparison === 'below') return value !== '' && Number(value) < Number(condition.equals);
        return condition.comparison === 'is not' ? value !== condition.equals : value === condition.equals;
    };
    const group = [rule, ...(rule.checks || [])];
    const alt = rule.alternative?.checks || [];
    return (
        (rule.combine === 'any' ? group.some(check) : group.every(check)) ||
        (alt.length > 0 && (rule.alternative.combine === 'any' ? alt.some(check) : alt.every(check)))
    );
}
function workflowDescription(rule) {
    if (!rule.when) return 'Always';
    const alt = rule.alternative?.checks || [];
    if (alt.length)
        return (
            '(' +
            workflowDescription({ ...rule, alternative: null }) +
            ') OR (' +
            workflowDescription({ ...alt[0], checks: alt.slice(1), combine: rule.alternative.combine }) +
            ')'
        );
    return [rule, ...(rule.checks || [])]
        .map((c) => [c.when, c.comparison || 'is', c.equals].join(' '))
        .join(rule.combine === 'any' ? ' OR ' : ' AND ');
}
function workflowConditions(box, rule, fields, values, alternative = false) {
    const choices = fields.filter((f) => !f.relation);
    const group = node('div');
    group.className = 'conditionGroup';
    box.append(group);
    function refresh() {
        group.replaceChildren();
        const checks = rule.checks || [];
        if (checks.length) {
            const combine = field(group, 'Match conditions', rule.combine || 'all', ['all', 'any']);
            combine.onchange = () => (rule.combine = combine.value);
        }
        checks.forEach((check, i) => {
            const row = bar(group);
            const source = field(
                row,
                'Additional field',
                check.when,
                choices.map((f) => f.name)
            );
            const selected = choices.find((f) => f.name === check.when);
            const numeric = ['integer', 'bigInteger', 'decimal'].includes(selected?.type);
            const op = field(
                row,
                'Operator',
                check.comparison || 'is',
                numeric ? ['is', 'is not', 'above', 'below'] : ['is', 'is not']
            );
            const options = values(selected);
            const value = field(row, 'Expected value', check.equals, options.length ? options : null);
            source.onchange = () => {
                const next = choices.find((f) => f.name === source.value);
                Object.assign(check, { when: next.name, comparison: 'is', equals: values(next)[0] || '' });
                refresh();
            };
            op.onchange = () => (check.comparison = op.value);
            value.oninput = () => (check.equals = value.value);
            row.append(
                button('Remove condition', () => {
                    checks.splice(i, 1);
                    if (!checks.length) {
                        delete rule.checks;
                        delete rule.combine;
                    }
                    refresh();
                    box.dispatchEvent(new Event('input', { bubbles: true }));
                })
            );
        });
        if (checks.length < 7)
            group.append(
                button(alternative ? 'Add alternative' : 'Add condition', () => {
                    const next = choices.find((f) => f.name !== rule.when) || choices[0];
                    (rule.checks ??= []).push({
                        when: next.name,
                        comparison: 'is',
                        equals: values(next)[0] || '',
                    });
                    refresh();
                    box.dispatchEvent(new Event('input', { bubbles: true }));
                })
            );
    }
    refresh();
}

// Node positions belong to the blueprint. Execution order stays explicit in the rules.
function ruleMap(box, rule, save) {
    const panel = node('details'),
        scroll = node('div'),
        board = node('div');
    scroll.className = 'ruleMap';
    scroll.append(board);
    panel.append(
        node('summary', 'Arrange workflow'),
        node('p', 'Drag or use arrow keys to move nodes. Activate a node to edit its settings.'),
        scroll
    );
    box.append(panel);
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const nodes = new Map();
    const move = (key, x, y) => {
        const item = nodes.get(key);
        item.x = Math.min(1030, Math.max(0, Number(x) || 0));
        item.y = Math.min(420, Math.max(0, Number(y) || 0));
        item.el.style.left = item.x + 'px';
        item.el.style.top = item.y + 'px';
        svg.replaceChildren();
        for (const to of nodes.values()) {
            const from = nodes.get(to.parent);
            if (!from) continue;
            const path = document.createElementNS(svg.namespaceURI, 'path');
            const a = from.x + 75,
                b = to.x + 75,
                c = from.y + 30,
                d = to.y + 30;
            path.setAttribute(
                'd',
                'M ' +
                    a +
                    ' ' +
                    c +
                    ' C ' +
                    (a + b) / 2 +
                    ' ' +
                    c +
                    ' ' +
                    (a + b) / 2 +
                    ' ' +
                    d +
                    ' ' +
                    b +
                    ' ' +
                    d
            );
            svg.append(path);
        }
    };
    function add(key, label, parent, x, y, control) {
        const el = node('button', key + ' · ' + label);
        el.title = el.textContent;
        board.append(el);
        nodes.set(key, { el, parent });
        const store = () => {
            const item = nodes.get(key);
            (rule.positions ??= {})[key] = [item.x, item.y];
            save();
        };
        move(key, rule.positions?.[key]?.[0] ?? x, rule.positions?.[key]?.[1] ?? y);
        let drag,
            moved = false;
        el.onpointerdown = (e) => {
            if (e.button !== 0) return;
            el.setPointerCapture(e.pointerId);
            const item = nodes.get(key);
            moved = false;
            drag = { x: e.clientX - item.x, y: e.clientY - item.y };
        };
        el.onpointermove = (e) => {
            if (!drag) return;
            moved = true;
            move(key, e.clientX - drag.x, e.clientY - drag.y);
        };
        el.onlostpointercapture = () => {
            if (drag && moved) store();
            drag = null;
        };
        el.onkeydown = (e) => {
            const delta = { ArrowUp: [0, -10], ArrowDown: [0, 10], ArrowLeft: [-10, 0], ArrowRight: [10, 0] }[
                e.key
            ];
            if (!delta) return;
            e.preventDefault();
            const item = nodes.get(key);
            move(key, item.x + delta[0], item.y + delta[1]);
            store();
        };
        el.onclick = (e) => {
            if (e.detail && moved) return;
            const input = [...box.querySelectorAll('label')]
                .find((l) => l.firstChild.textContent === control)
                ?.querySelector('input,select,textarea');
            if (input?.closest('details')) input.closest('details').open = true;
            input?.focus();
        };
    }
    function draw() {
        if (!panel.open) return;
        nodes.clear();
        board.replaceChildren(svg);
        add(
            'Trigger',
            rule.label || rule.event,
            null,
            10,
            110,
            rule.event === 'button' ? 'Button label' : 'Run on'
        );
        add('Condition', workflowDescription(rule), 'Trigger', 202, 110, 'If field');
        add('Match', rule.target + ' = ' + rule.value, 'Condition', 395, 45, 'Set field');
        if (rule.when && rule.event !== 'button')
            add('Otherwise', rule.otherwise || 'Unchanged', 'Condition', 395, 190, 'Otherwise set');
        let y = 10;
        for (const [key, title, control] of [
            ['hook', 'Event', 'Event name'],
            ['webhook', 'Webhook', 'Outgoing HTTPS webhook'],
            ['recipient', 'Inbox', 'Inbox recipient ID'],
            ['email', 'Email', 'Notify email'],
        ]) {
            if (!rule[key]) continue;
            add(
                title,
                key === 'webhook' ? 1 + (rule.destinations?.length || 0) + ' deliveries' : rule[key],
                'Match',
                605,
                y,
                control
            );
            if (key === 'webhook' && rule.webhookDelay)
                add('Wait', rule.webhookDelay + ' seconds', title, 805, y, 'Webhook delay (seconds)');
            if (Number(rule.delay) > 0 && key === 'email')
                add('Delay', rule.delay + ' seconds', title, 805, y, 'Queue delay in seconds');
            y += 94;
        }
    }
    panel.ontoggle = draw;
    box.addEventListener('change', draw);
    panel.append(
        button('Reset positions', () => {
            delete rule.positions;
            draw();
            save();
        })
    );
}

function nestedSteps(rule, match, record, trace = []) {
    const group = rule.branches;
    if (!group) return '';
    function visit(steps, depth, pass) {
        if (depth > 4 && steps?.length) throw Error('Limit nested steps to four levels.');
        for (const step of steps || []) {
            const ok = workflowMatches(step, (key) => record.get(key)),
                before = record.get(step.target);
            if (ok) record.set(step.target, step.value);
            trace.push({
                step: '↳ ' + depth + ' · ' + pass,
                test: workflowDescription(step),
                branch: ok ? 'Match' : 'Otherwise',
                field: step.target,
                before,
                after: record.get(step.target),
            });
            if (!ok && step.reject) return step.reject;
            const error = visit(ok ? step.yes : step.no, depth + 1, pass);
            if (error) return error;
        }
    }
    for (let pass = 1; pass <= Math.min(10, group.passes); pass++) {
        const before = new Map(record);
        const error = visit(match ? group.yes : group.no, 1, pass);
        if (error) return error;
        if ([...record].every(([k, v]) => before.get(k) === v)) break;
    }
    return '';
}
function branchDesigner(host, rule, fields, targets, values, save) {
    const panel = node('details'),
        body = node('div');
    panel.append(node('summary', 'Nested steps and loops'), body);
    host.append(panel);
    const sources = fields.filter((f) => !f.relation);
    const writable = targets.filter((f) => !f.writeRole && values(f).length);
    const root = rule.branches || { passes: 1 };
    function changed() {
        if (root.yes?.length || root.no?.length) rule.branches = root;
        else delete rule.branches;
        save();
    }
    function draw() {
        body.replaceChildren();
        const passes = field(
            body,
            'Maximum passes',
            String(root.passes),
            Array.from({ length: 10 }, (_, i) => String(i + 1))
        );
        passes.onchange = () => {
            root.passes = Number(passes.value);
            changed();
        };
        body.append(
            node(
                'small',
                'Runs the chosen branch until values stop changing or the pass limit is reached. Notifications run once after save.'
            )
        );
        function render(parent, group, depth) {
            for (const key of ['yes', 'no']) {
                const list = group[key] || [];
                const box = node('div');
                box.className = 'branchSteps';
                parent.append(box);
                box.append(node('strong', key === 'yes' ? 'On match' : 'Otherwise'));
                for (const step of list) {
                    const card = node('div'),
                        row = bar(card);
                    box.append(card);
                    const source = field(
                        row,
                        'Nested field',
                        step.when,
                        sources.map((f) => f.name)
                    );
                    const compare = field(row, 'Nested comparison', step.comparison, ['is', 'is not']);
                    const options = values(sources.find((f) => f.name === step.when));
                    const expected = field(row, 'Nested value', step.equals, options.length ? options : null);
                    const target = field(
                        row,
                        'Nested target',
                        step.target,
                        writable.map((f) => f.name)
                    );
                    const set = field(
                        row,
                        'Write value',
                        step.value,
                        values(writable.find((f) => f.name === step.target))
                    );
                    const reject = field(row, 'Stop on mismatch with message', step.reject || '');
                    reject.maxLength = 200;
                    row.oninput = () => {
                        Object.assign(step, {
                            comparison: compare.value,
                            equals: expected.value,
                            value: set.value,
                            reject: reject.value,
                        });
                        changed();
                    };
                    source.onchange = () => {
                        step.when = source.value;
                        step.equals = values(sources.find((f) => f.name === step.when))[0] || '';
                        changed();
                        draw();
                    };
                    target.onchange = () => {
                        step.target = target.value;
                        step.value = values(writable.find((f) => f.name === step.target))[0];
                        changed();
                        draw();
                    };
                    row.append(
                        button('Remove step', () => {
                            list.splice(list.indexOf(step), 1);
                            changed();
                            draw();
                        })
                    );
                    if (depth < 4) render(card, step, depth + 1);
                }
                box.append(
                    button(key === 'yes' ? 'Add on match' : 'Add on failure', () => {
                        if (!sources.length || !writable.length)
                            throw Error('Add an editable choice or toggle first.');
                        const f = writable[0];
                        (group[key] ??= []).push({
                            when: f.name,
                            comparison: 'is',
                            equals: values(f)[0],
                            target: f.name,
                            value: values(f)[0],
                        });
                        changed();
                        draw();
                    })
                );
            }
        }
        render(body, root, 1);
    }
    panel.ontoggle = () => {
        if (panel.open) draw();
    };
}
