'use strict';

// These are ordinary Studio blueprints. The visual editor uses the same generator and review as the source editor.
const screenTypes = {
    'Short text': ['string', 'text'],
    Email: ['string', 'email'],
    Website: ['string', 'url'],
    Paragraph: ['text', 'textarea'],
    'Whole number': ['integer', 'number'],
    Amount: ['decimal', 'number'],
    Date: ['date', 'date'],
    'Date and time': ['dateTime', 'datetime-local'],
    Choice: ['string', 'select'],
    Checkbox: ['boolean', 'checkbox'],
    Switch: ['boolean', 'toggle'],
    Image: ['string', 'image'],
    File: ['string', 'file'],
    'Repeat values': ['text', 'repeat'],
    'Nested rows': ['text', 'rows'],
    'Rich text': ['text', 'rich'],
    'Related record': ['bigInteger', 'relation'],
    'Calculated amount': ['decimal', 'calculated'],
};
const screenStarters = {
    Contacts: [
        ['Full name'],
        ['Email', 'Email'],
        ['Phone'],
        ['Status', 'Choice', 'Lead,Customer,Inactive'],
        ['Notes', 'Paragraph'],
    ],
    Orders: [
        ['Order number'],
        ['Unit price', 'Amount'],
        ['Quantity', 'Whole number'],
        ['Total', 'Calculated amount'],
        ['Status', 'Choice', 'Draft,Pending,Fulfilled'],
    ],
    Quotations: [
        ['Customer'],
        ['Region', 'Choice', 'North,South'],
        ['Office', 'Choice', 'North hub,South hub'],
        ['Items', 'Nested rows'],
        ['Unit price', 'Amount'],
        ['Quantity', 'Whole number'],
        ['Total', 'Calculated amount'],
    ],
    Invoices: [
        ['Invoice number'],
        ['Customer'],
        ['Due date', 'Date'],
        ['Amount due', 'Amount'],
        ['Status', 'Choice', 'Draft,Sent,Paid,Overdue'],
    ],
    Payments: [
        ['Payment reference'],
        ['Invoice number'],
        ['Received on', 'Date'],
        ['Amount received', 'Amount'],
        ['Method', 'Choice', 'Bank,Cash,Card'],
    ],
    Inventory: [
        ['Product name'],
        ['SKU'],
        ['Unit price', 'Amount'],
        ['Quantity', 'Whole number'],
        ['Available', 'Switch'],
    ],
    'Support tickets': [
        ['Subject'],
        ['Customer email', 'Email'],
        ['Priority', 'Choice', 'Low,Normal,High'],
        ['Status', 'Choice', 'Open,Pending,Resolved'],
        ['Description', 'Paragraph'],
    ],
    Appointments: [
        ['Customer'],
        ['Starts at', 'Date and time'],
        ['Confirmed', 'Switch'],
        ['Notes', 'Paragraph'],
    ],
    Blank: [],
};
function screenKey(text) {
    return text
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/([a-z])([A-Z])/g, '$1_$2')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '');
}
function screenField(label, kind = 'Short text', choices = '', required = false) {
    const [type, widget] = screenTypes[kind];
    return {
        label,
        name: screenKey(label),
        type,
        widget,
        choices,
        required,
        nullable: !required,
        size: type === 'decimal' ? 12 : 255,
        scale: type === 'decimal' ? 2 : 0,
        search: type === 'string' && widget === 'text',
        filter: widget === 'select',
        ...(widget === 'rows' ? { rowKeys: 'item, quantity' } : {}),
        list: !['textarea', 'rich', 'repeat', 'rows', 'file', 'image'].includes(widget),
        editable: widget !== 'calculated',
    };
}
async function visualBuilder(owner) {
    const definition = owner?.definition;
    if (definition) owner = undefined;
    const imported = owner?.existing ? owner : null;
    if (imported) owner = undefined;
    const setup = article(owner ? 'Edit ' + owner : 'What would you like to manage?');
    const [library, doc] = await Promise.all([
        api('viewLibrary'),
        owner ? api('read', { module: owner, file: 'builder.json' }) : null,
    ]);
    if (!setup.isConnected) return;
    const old = doc && builderSchema(JSON.parse(doc.content));
    if (old && (old.format !== 2 || !old.crud || old.apiOnly)) {
        setup.append(
            node('p', 'Visual editing needs a Studio 2 module with HTML forms.'),
            button('Open files', () => openModule(owner))
        );
        return;
    }
    const managed = new Set(old?.fields || imported?.fields);
    let fields = old?.fields || [],
        active = 0,
        drag = -1;
    const row = bar(setup);
    const target = field(row, 'Module to edit', owner || '', ['', ...library.screens]);
    target.options[0].textContent = 'Create new';
    target.onchange = run(() => tool('Visual builder', target.value || undefined));
    const starter = field(row, 'Start with', 'Contacts', Object.keys(screenStarters));
    starter.parentElement.hidden = !!old || !!imported;
    const title = field(row, 'Screen title', old?.screen?.title || project.ids[owner] || 'Contacts');
    const group = field(
        row,
        'Group folder',
        owner?.split('/').slice(0, -1).join('/') || (!owner && project.defaults?.group) || ''
    );
    group.placeholder = 'Optional · Sales';
    group.parentElement.hidden = !!old;
    const names = node('details');
    names.append(node('summary', 'Names and access'));
    setup.append(names);
    const ids = bar(names);
    const moduleName = field(ids, 'Module folder', owner?.split('/').pop() || '');
    const table = field(ids, 'Table name', old?.table || '');
    const slug = field(ids, 'Page address', old?.slug || old?.table.replaceAll('_', '-') || '');
    const role = field(ids, 'New role', old?.role || '');
    for (const el of [moduleName, table, slug, role]) el.disabled = !!old;
    const protect = field(
        names,
        'Keep deleted records for recovery',
        old ? old.soft : true,
        null,
        'checkbox'
    );
    protect.disabled = !!old;
    const info = node('p');
    setup.append(info);
    const path = () => owner || [group.value.trim(), moduleName.value.trim()].filter(Boolean).join('/');
    function suggest() {
        if (!old) {
            const key = screenKey(title.value);
            const base = screenKey([group.value, key].filter(Boolean).join('_'));
            const defaults = [
                key
                    .split('_')
                    .map((s) => s.charAt(0).toUpperCase() + s.slice(1))
                    .join(''),
                base,
                base.replaceAll('_', '-'),
                base + '.editor',
            ];
            [moduleName, table, slug, role].forEach((el, i) => {
                if (!el.dataset.manual) el.value = defaults[i];
                el.oninput = () => {
                    el.dataset.manual = '1';
                    describe();
                };
            });
        }
        describe();
    }
    function describe() {
        info.textContent =
            'modules/' +
            path() +
            '  ·  /' +
            slug.value +
            '  ·  ' +
            (role.value || 'Assign permissions separately');
    }
    const columns = node('div');
    columns.className = 'columns screenBuilder';
    panel.append(columns);
    const left = article('Form fields', columns),
        right = article('Live preview', columns);
    const add = bar(left);
    const label = field(add, 'New field', '');
    label.placeholder = 'e.g. Delivery date';
    const kind = field(add, 'Field type', 'Short text', Object.keys(screenTypes));
    const insert = () => {
        if (!label.value.trim()) throw new Error('Enter a label for the new field.');
        fields.push(screenField(label.value.trim(), kind.value));
        active = fields.length - 1;
        label.value = '';
        draw();
    };
    add.append(button('Add field', insert));
    label.onkeydown = (e) => {
        if (e.key === 'Enter') run(insert)();
    };
    const list = node('div'),
        properties = node('div');
    list.className = 'screenFields';
    left.append(list, properties);
    const display = bar(right);
    const engine = engineField(display, 'Form engine', old ? old.engine || 'php' : defaultEngine());
    const layout = field(
        display,
        'Form layout',
        old?.layout || (!old && project.defaults?.layout) || 'sections',
        ['sections', 'tabs', 'steps']
    );
    const size = field(
        display,
        'Rows per page',
        old?.screen?.pageSize || (!old && project.defaults?.size) || 25,
        [10, 25, 50, 100]
    );
    const ordering = bar(right);
    const sort = field(ordering, 'Order by', 'id', ['id']);
    const direction = field(ordering, 'Direction', old?.screen?.direction || 'asc', ['asc', 'desc']);
    direction.options[0].textContent = 'Ascending';
    direction.options[1].textContent = 'Descending';
    const views = library.views
        .map((v) => v.ref)
        .filter((ref) => ref !== '@' + project.ids[owner] + '/index');
    const pageLayout = field(right, 'Page layout', old?.screen?.pageLayout || '', [
        ...new Set([
            '',
            ...library.views.filter((v) => v.kind === 'Layout').map((v) => v.ref),
            old?.screen?.pageLayout || '',
        ]),
    ]);
    pageLayout.options[0].textContent = 'Standalone form';
    pageLayout.onchange = () => paint();
    const view = field(right, 'Template above the form', old?.screen?.view || '', [
        ...new Set(['', ...views, old?.screen?.view || '']),
    ]);
    view.options[0].textContent = 'No template';
    if (!views.includes('@' + project.ids[owner] + '/record_summary')) {
        view.add(new Option('Create a summary from list fields', ':summary'), 1);
    }
    right.append(
        node(
            'p',
            'Templates receive rows, record (first row), count and page. Preview uses example data only.'
        )
    );
    const pagesPanel = node('details');
    pagesPanel.append(node('summary', 'Record pages'));
    right.append(pagesPanel);
    const separate = field(
        pagesPanel,
        'Separate record pages',
        !!old?.screen?.pages && Object.keys(old.screen.pages).length > 0,
        null,
        'checkbox'
    );
    const pageSettings = node('div');
    pagesPanel.append(pageSettings);
    const dashboard = field(
        pageSettings,
        'Include dashboard',
        !!old?.screen?.pages?.dashboard,
        null,
        'checkbox'
    );
    const mode = field(pageSettings, 'Design page', 'list', [
        'list',
        'create',
        'edit',
        'detail',
        'dashboard',
    ]);
    const pageFields = {};
    for (const key of ['list', 'create', 'edit', 'detail', 'dashboard']) {
        const row = bar(pageSettings);
        const title = field(
            row,
            'Page heading',
            old?.screen?.pages?.[key]?.title || key[0].toUpperCase() + key.slice(1)
        );
        const view = field(row, 'Page template', old?.screen?.pages?.[key]?.view || '', ['', ...views]);
        view.options[0].textContent = 'No additional template';
        title.oninput = view.onchange = () => paint();
        const gate = field(row, 'Additional page role (HTML only)', old?.screen?.pages?.[key]?.role || '');
        gate.oninput = () => paint();
        pageFields[key] = { gate, row, title, view, order: old?.screen?.pages?.[key]?.order || [] };
    }
    const orderedFields = (p) =>
        p?.order?.length ? [...fields].sort((a, b) => rank(p, a) - rank(p, b)) : fields;
    const rank = (p, f) => (p.order.includes(f.name) ? p.order.indexOf(f.name) : p.order.length);
    const fieldOrder = node('div');
    pageSettings.append(fieldOrder);
    const pageChoices = () =>
        separate.checked
            ? Object.fromEntries(
                  Object.entries(pageFields)
                      .filter(([k]) => k !== 'dashboard' || dashboard.checked)
                      .map(([k, p]) => [
                          k,
                          {
                              title: p.title.value,
                              ...(p.gate.value ? { role: p.gate.value } : {}),
                              view: p.view.value,
                              ...(p.order.length ? { order: orderedFields(p).map((f) => f.name) } : {}),
                          },
                      ])
              )
            : {};
    const previewRole = field(pagesPanel, 'Preview with role', role.value);
    previewRole.oninput = () => paint();
    dashboard.onchange = separate.onchange = () => {
        if (!dashboard.checked && mode.value === 'dashboard') mode.value = 'list';
        paint();
    };
    mode.onchange = () => {
        if (mode.value === 'dashboard') dashboard.checked = true;
        paint();
    };
    const pageHint = node('p');
    pageSettings.append(pageHint);
    let localRows;
    const recordsNotice = node('p');
    const loadPreview = button('Load preview records', async () => {
        const name = table.value;
        if (!owner && !imported) throw new Error('Choose an existing module or import a table first.');
        const response = await api('database', { table: name, page: 0 });
        localRows = response.rows.map((row) =>
            Object.fromEntries(['id', ...fields.map((f) => f.name)].map((k) => [k, row[k]]))
        );
        recordsNotice.textContent =
            'Local preview · ' +
            localRows.length +
            ' records. Role simulation does not limit database access.';
        paint();
    });
    bar(
        pagesPanel,
        loadPreview,
        button('Use examples', () => {
            localRows = null;
            recordsNotice.textContent = '';
            paint();
        })
    );
    pagesPanel.append(recordsNotice);
    loadPreview.disabled = !owner && !imported;
    const preview = node('div');
    preview.className = 'screenPreview';
    const frame = node('div');
    const shell = frame.attachShadow({ mode: 'open' });
    shell.addEventListener('click', (e) => {
        if (e.target.closest('a')) e.preventDefault();
    });
    frame.append(preview);
    right.append(frame);
    const actions = bar(setup);
    const reviewButton = button(owner ? 'Review updates' : 'Review module', reviewScreen);
    reviewButton.className = 'primary';
    actions.append(reviewButton);
    if (owner) actions.append(button('Open files', () => openModule(owner)));
    function move(i, j) {
        if (j < 0 || j >= fields.length || i < 0 || i === j) return;
        fields.splice(j, 0, fields.splice(i, 1)[0]);
        active = j;
        draw();
    }
    const rules = old?.screen?.rules || [];
    const traceRules = field(
        setup,
        'Log matching workflow fields',
        !!old?.screen?.traceRules,
        null,
        'checkbox'
    );
    const logic = article('Workflows and actions');
    const sources = Object.entries(library.sources).filter(([path, s]) => path !== owner && s.labels.length);
    const apiPanel = node('details');
    apiPanel.append(node('summary', 'API and permissions'));
    setup.append(apiPanel);
    const opts = bar(apiPanel);
    const split = field(opts, 'Separate capabilities', old ? !!old.split : true, null, 'checkbox');
    const reader = field(opts, 'Reader role', old?.readerRole || '');
    const pivot = field(opts, 'Many-to-many join table', old?.pivot || '', [
        '',
        ...new Set([...sources.map(([, s]) => s.table), old?.pivot].filter(Boolean)),
    ]);
    pivot.options[0].textContent = 'No join table';
    const linkDisplay = field(opts, 'Join display field', '', []);
    function pivotOptions() {
        const target = sources.find(([, s]) => s.table === pivot.value)?.[1];
        linkDisplay.parentElement.hidden = !target;
        linkDisplay.disabled = !!owner;
        linkDisplay.replaceChildren(
            new Option('Migration only', ''),
            ...(target?.labels || []).map((key) => new Option(key, key))
        );
        if (old?.pivotLink) linkDisplay.value = old.pivotLink.display;
    }
    pivot.onchange = pivotOptions;
    pivotOptions();
    function pivotMetadata() {
        if (!linkDisplay.value) return null;
        const { columns, labels, ...link } = sources.find(([, s]) => s.table === pivot.value)[1];
        return { ...link, display: linkDisplay.value };
    }
    for (const input of [split, reader, pivot]) input.disabled = !!owner;
    const verbs = bar(apiPanel);
    const endpoints = {};
    const operations = { get: 'view', post: 'create', put: 'update', delete: 'delete' };
    for (const [method, op] of Object.entries(operations)) {
        const input = field(
            verbs,
            method.toUpperCase() + ' · ' + op,
            old?.methods?.includes(method) ?? true,
            null,
            'checkbox'
        );
        input.disabled = method === 'get';
        input.onchange = () => paint();
        endpoints[method] = input;
    }
    const selectedMethods = () => Object.keys(endpoints).filter((key) => endpoints[key].checked);
    const matrix = node('div');
    function permissionTable() {
        reader.disabled = !split.checked;
        matrix.replaceChildren();
        grid(
            matrix,
            selectedMethods().map((key) => ({
                Method: key.toUpperCase(),
                Path: '/' + slug.value + (['put', 'delete'].includes(key) ? '?id=1' : ''),
                Capability: table.value + '.' + (split.checked ? operations[key] : 'manage'),
                Roles:
                    [role.value, split.checked && key === 'get' && reader.value].filter(Boolean).join(', ') ||
                    'External',
            })),
            false
        );
    }
    apiPanel.append(
        matrix,
        node(
            'p',
            'HTML and JSON share routes. Request JSON with Accept application/json. GET is required. Changes to generated routes and reader access appear in the review. Choose a join display field for Attach and Detach actions.'
        )
    );
    apiPanel.append(
        button('Export OpenAPI', () => {
            const properties = {},
                required = [];
            for (const f of fields.filter((f) => f.editable !== false)) {
                properties[f.name] = {
                    type: 'string',
                    description: f.label || f.name,
                    ...(f.choices ? { enum: f.choices.split(',').map((v) => v.trim()) } : {}),
                };
                if (f.required || !f.nullable) required.push(f.name);
            }
            const spec = {
                openapi: '3.0.3',
                info: { title: title.value, version: old?.version || '0.1.0' },
                paths: {},
            };
            const methods = (spec.paths['/' + slug.value] = {});
            for (const key of selectedMethods()) {
                const operation = (methods[key] = {
                    summary: operations[key] + ' ' + title.value,
                    'x-capability': table.value + '.' + (split.checked ? operations[key] : 'manage'),
                    responses: {
                        200: { description: 'Success' },
                        403: { description: 'Permission denied' },
                        422: { description: 'Invalid input' },
                    },
                });
                if (key !== 'post')
                    operation.parameters = [
                        {
                            in: 'query',
                            name: 'id',
                            required: key !== 'get',
                            schema: { type: 'integer', minimum: 1 },
                        },
                    ];
                if (['post', 'put'].includes(key))
                    operation.requestBody = {
                        required: true,
                        content: {
                            'multipart/form-data': {
                                schema: {
                                    type: 'object',
                                    properties,
                                    ...(required.length ? { required } : {}),
                                },
                            },
                        },
                    };
            }
            download(
                table.value + '.openapi.json',
                new Blob([JSON.stringify(spec, null, 2)], { type: 'application/json' })
            );
        })
    );
    for (const el of [title, group, slug, table, role, reader, split, ...Object.values(endpoints)])
        el.addEventListener('input', () => queueMicrotask(permissionTable));
    const schemaPanel = node('details'),
        schemaRows = node('div');
    schemaPanel.append(node('summary', 'Schema and relationships'), schemaRows);
    setup.append(schemaPanel);
    schemaPanel.append(
        button('Open database diagram', () => {
            journal.save();
            return tool('Database');
        })
    );
    const reports = field(right, 'Native XLSX and PDF', !!old?.screen?.reports, null, 'checkbox');
    reports.onchange = () => {
        if (reports.checked) tableTools.checked = listMode.checked = true;
        paint();
    };
    const tableTools = field(
        right,
        'Spreadsheet and bulk tools',
        !!old?.screen?.tableTools,
        null,
        'checkbox'
    );
    const listMode = field(right, 'Show records table', old?.screen?.grid || false, null, 'checkbox');
    const examples = bar(right);
    const scenario = field(examples, 'Preview records', 'Example', ['Example', 'Empty', 'Loading', 'Error']);
    const device = field(examples, 'Screen width', 'Desktop', ['Desktop', 'Tablet', 'Mobile']);
    tableTools.onchange = () => {
        if (tableTools.checked) listMode.checked = true;
        paint();
    };
    listMode.onchange = scenario.onchange = device.onchange = () => paint();
    function exampleRows() {
        const rows = builderSamples(Object.fromEntries(fields.map((f) => [f.name, f.type])));
        rows.forEach((row, i) => {
            row.id = i + 1;
            for (const f of fields) {
                if (f.choices) {
                    const values = f.choices.split(',');
                    row[f.name] = values[i % values.length].trim();
                }
                if (f.relation) row[f.name] = i + 1;
                if (f.widget === 'url') row[f.name] = 'https://example.com';
                if (f.widget === 'email') row[f.name] = 'sample' + i + '@example.com';
            }
        });
        return rows;
    }
    const draftInputs = {
        starter,
        title,
        group,
        moduleName,
        table,
        slug,
        role,
        reader,
        pivot,
        engine,
        layout,
        size,
        sort,
        direction,
        view,
        pageLayout,
    };
    const existingNames = new Set((old?.fields || imported?.fields || []).map((f) => f.name));
    const journal = builderJournal(
        setup,
        library.workspace,
        owner ? 'module.' + owner : imported ? 'import.' + imported.existing : 'module',
        () => doc?.hash || 'new',
        () => ({
            fields,
            rules,
            traceRules: traceRules.checked,
            values: Object.fromEntries(Object.entries(draftInputs).map(([key, el]) => [key, el.value])),
            methods: selectedMethods(),
            split: split.checked,
            reports: reports.checked,
            tableTools: tableTools.checked || reports.checked,
            grid: listMode.checked || tableTools.checked || reports.checked,
            joinDisplay: linkDisplay.value,
            pages: pageChoices(),
            soft: protect.checked,
        }),
        (data) => {
            fields = data.fields;
            traceRules.checked = !!data.traceRules;
            managed.clear();
            for (const f of fields) if (existingNames.has(f.name)) managed.add(f);
            rules.splice(0, rules.length, ...data.rules);
            for (const [key, el] of Object.entries(draftInputs))
                if (data.values[key] !== undefined) el.value = data.values[key];
            for (const [key, input] of Object.entries(endpoints)) input.checked = data.methods.includes(key);
            split.checked = data.split;
            reports.checked = !!data.reports;
            tableTools.checked = !!data.tableTools;
            listMode.checked = data.grid;
            pivotOptions();
            linkDisplay.value = data.joinDisplay || '';
            protect.checked = data.soft;
            separate.checked = Object.keys(data.pages || {}).length > 0;
            dashboard.checked = !!data.pages?.dashboard;
            if (!dashboard.checked && mode.value === 'dashboard') mode.value = 'list';
            for (const p of Object.values(pageFields)) p.gate.value = '';
            for (const [key, page] of Object.entries(data.pages || {})) {
                pageFields[key].gate.value = page.role || '';
                pageFields[key].order = page.order || [];
                pageFields[key].title.value = page.title;
                pageFields[key].view.value = page.view;
            }
            active = 0;
            describe();
            draw();
            sort.value = data.values.sort;
        },
        () => ({ page: 'Visual builder', option: owner || imported || undefined })
    );
    for (const root of [setup, columns, logic])
        for (const event of ['click', 'change', 'input', 'drop'])
            root.addEventListener(event, journal.schedule);
    function settingsFor(f, locked) {
        if (f.widget === 'relation') {
            const line = bar(properties);
            const selected = sources.find(([, source]) => source.id === f.relation?.id)?.[0];
            const target = field(line, 'Related module', selected || '', [
                '',
                ...sources.map(([path]) => path),
            ]);
            target.options[0].textContent = 'Select a module';
            target.disabled = locked;
            const display = field(line, 'Display field', f.relation?.display || '', []);
            function update() {
                const source = library.sources[target.value];
                display.replaceChildren(...(source?.labels || []).map((key) => new Option(key, key)));
                if (source?.labels.includes(f.relation?.display)) display.value = f.relation.display;
            }
            function save() {
                const source = library.sources[target.value];
                if (!source) {
                    delete f.relation;
                    delete f.references;
                } else {
                    const { labels, columns, ...metadata } = source;
                    f.relation = { ...metadata, display: display.value };
                    if (!owner) f.references = source.table;
                }
                paint();
            }
            target.onchange = () => {
                update();
                save();
            };
            display.onchange = save;
            update();
            properties.append(
                node(
                    'p',
                    !sources.length
                        ? 'Create a second Studio form with a listed text or numeric field to link records.'
                        : owner && !f.references
                          ? 'This link is validated on save. Adding a database constraint to an existing table requires a separate migration.'
                          : 'Users need read access to the related module. Run its table migration first.'
                )
            );
        }
        if (f.widget === 'calculated') {
            const keys = fields
                .filter((x) => x !== f && ['decimal', 'integer'].includes(x.type) && !x.condition)
                .map((x) => x.name);
            f.formula ??= { left: keys[0] || '', op: '*', right: keys[1] || '1' };
            const formula = f.formula;
            const line = bar(properties);
            const a = field(line, 'First value', formula.left, keys);
            const op = field(line, 'Operation', formula.op, ['+', '-', '*', '/', '%']);
            ['Add', 'Subtract', 'Multiply', 'Divide', 'Percent of first'].forEach(
                (label, i) => (op.options[i].textContent = label)
            );
            const b = field(line, 'Second value', keys.includes(formula.right) ? formula.right : '', [
                '',
                ...keys,
            ]);
            b.options[0].textContent = 'Fixed number';
            const number = field(line, 'Fixed number', b.value ? '1' : formula.right, null, 'number');
            number.step = '0.01';
            number.parentElement.hidden = !!b.value;
            const sync = () => {
                number.parentElement.hidden = !!b.value;
                Object.assign(formula, { left: a.value, op: op.value, right: b.value || number.value });
                paint();
            };
            a.onchange = b.onchange = op.onchange = number.oninput = sync;
            const steps = node('div');
            properties.append(steps);
            function redrawSteps() {
                steps.replaceChildren();
                (formula.steps || []).forEach((step, i) => {
                    const row = bar(steps);
                    const op = field(row, 'Then apply', step.op, ['+', '-', '*', '/', '%']);
                    const right = field(row, 'Operand field', keys.includes(step.right) ? step.right : '', [
                        '',
                        ...keys,
                    ]);
                    right.options[0].textContent = 'Fixed number';
                    const value = field(
                        row,
                        'Operand number',
                        right.value ? '1' : step.right,
                        null,
                        'number'
                    );
                    value.step = '0.01';
                    value.parentElement.hidden = !!right.value;
                    op.onchange =
                        right.onchange =
                        value.oninput =
                            () => {
                                value.parentElement.hidden = !!right.value;
                                Object.assign(step, { op: op.value, right: right.value || value.value });
                                paint();
                            };
                    row.append(
                        button('Remove operation', () => {
                            formula.steps.splice(i, 1);
                            redrawSteps();
                            paint();
                            journal.schedule();
                        })
                    );
                });
                if ((formula.steps?.length || 0) < 12)
                    steps.append(
                        button('Add operation', () => {
                            (formula.steps ??= []).push({ op: '+', right: '0' });
                            redrawSteps();
                            paint();
                            journal.schedule();
                        })
                    );
            }
            redrawSteps();
            properties.append(
                node(
                    'p',
                    keys.length
                        ? 'Calculated on save. Blank inputs give a blank result. Percent of first multiplies the first value by the second and divides by 100.'
                        : 'Add a whole number or amount field first.'
                )
            );
        }
    }
    let refreshSimulation = () => {};
    logic.addEventListener('input', () => queueMicrotask(() => refreshSimulation()));
    logic.addEventListener('change', () => queueMicrotask(() => refreshSimulation()));
    function drawRules() {
        refreshSimulation();
        logic.replaceChildren(node('h2', 'Workflows and actions'));
        const targets = fields.filter(
            (f) =>
                ['select', 'radio', 'toggle', 'checkbox'].includes(f.widget) &&
                f.editable !== false &&
                !f.condition
        );
        const values = (f) =>
            ['toggle', 'checkbox'].includes(f?.widget)
                ? ['0', '1']
                : (f?.choices || '')
                      .split(',')
                      .map((s) => s.trim())
                      .filter(Boolean);
        const add = (event) => {
            const f = targets[0];
            if (!f || !values(f).length)
                throw new Error('Add a choice with options, checkbox or switch field first.');
            rules.push({
                event,
                label: event === 'button' ? 'Mark complete' : '',
                when: '',
                equals: '',
                target: f.name,
                value: values(f)[0],
            });
            drawRules();
        };
        logic.append(
            node(
                'p',
                'Rules run in order after calculations. Buttons change a saved record directly using its update permission. They do not submit unsaved form edits.'
            )
        );
        if (!targets.length)
            logic.append(node('p', 'Add a choice, checkbox or switch field to enable actions.'));
        rules.forEach((rule, i) => {
            const box = node('div');
            box.className = 'recordRule';
            logic.append(box);
            const line = bar(box);
            if (rule.event === 'button') {
                const label = field(line, 'Button label', rule.label);
                label.oninput = () => (rule.label = label.value);
                const restrict = field(line, 'Action role', rule.role || '');
                restrict.oninput = () => {
                    rule.role = restrict.value.trim();
                    refreshSimulation();
                };
            } else {
                const event = field(line, 'Run on', rule.event, ['create', 'update', 'save']);
                event.options[2].textContent = 'Every save';
                event.onchange = () => (rule.event = event.value);
            }
            const when = field(line, 'If field', rule.when, [
                '',
                ...fields.filter((f) => !f.relation).map((f) => f.name),
            ]);
            when.options[0].textContent = 'Always';
            when.onchange = () => {
                rule.when = when.value;
                delete rule.comparison;
                delete rule.checks;
                delete rule.combine;
                delete rule.otherwise;
                delete rule.alternative;
                delete rule.reject;
                rule.equals = values(fields.find((f) => f.name === when.value))[0] || '';
                drawRules();
            };
            if (rule.when) {
                const options = values(fields.find((f) => f.name === rule.when));
                if (rule.event !== 'button') {
                    const numeric = ['integer', 'bigInteger', 'decimal'].includes(
                        fields.find((f) => f.name === rule.when)?.type
                    );
                    const op = field(
                        line,
                        'Comparison',
                        rule.comparison || 'is',
                        numeric ? ['is', 'is not', 'above', 'below'] : ['is', 'is not']
                    );
                    op.onchange = () => {
                        rule.comparison = op.value;
                        refreshSimulation();
                    };
                }
                const match = field(line, 'Matches', rule.equals, options.length ? options : null);
                match.oninput = () => (rule.equals = match.value);
            }
            const target = field(
                line,
                'Set field',
                rule.target,
                rule.approval ? [rule.target] : targets.map((f) => f.name)
            );
            if (rule.approval) target.disabled = when.disabled = true;
            target.onchange = () => {
                rule.target = target.value;
                delete rule.otherwise;
                delete rule.alternative;
                delete rule.reject;
                rule.value = values(targets.find((f) => f.name === target.value))[0] || '';
                drawRules();
            };
            const value = field(
                line,
                'To value',
                rule.value,
                values(fields.find((f) => f.name === rule.target))
            );
            value.onchange = () => (rule.value = value.value);
            if (rule.when && rule.event !== 'button') {
                workflowConditions(box, rule, fields, values);
                const branch = node('details');
                branch.append(node('summary', 'OR · alternative conditions'));
                box.append(branch);
                const alternative = rule.alternative || {};
                workflowConditions(branch, alternative, fields, values, true);
                branch.addEventListener('input', () => {
                    if (alternative.checks?.length) rule.alternative = alternative;
                    else delete rule.alternative;
                });
                const reject = field(branch, 'Rejection message', rule.reject || '');
                reject.maxLength = 200;
                reject.oninput = () => {
                    rule.reject = reject.value;
                    if (rule.reject) alt.value = rule.otherwise = '';
                };
                const alt = field(line, 'Otherwise set', rule.otherwise || '', [
                    '',
                    ...values(targets.find((f) => f.name === rule.target)),
                ]);
                alt.options[0].textContent = 'Leave unchanged';
                alt.onchange = () => {
                    rule.otherwise = alt.value;
                    if (alt.value) reject.value = rule.reject = '';
                };
            }
            if (rule.event !== 'button') {
                branchDesigner(box, rule, fields, targets, values, () => journal.schedule());
                const effects = node('details');
                effects.append(node('summary', 'After a matching save'));
                const opts = bar(effects);
                for (const [key, label] of [
                    ['hook', 'Event name'],
                    ['webhook', 'Outgoing HTTPS webhook'],
                    ['recipient', 'Inbox recipient ID'],
                    ['email', 'Notify email'],
                    ['subject', 'Notification subject'],
                    ['delay', 'Queue delay in seconds'],
                ]) {
                    const input = field(
                        opts,
                        label,
                        rule[key] ?? (key === 'delay' ? 0 : ''),
                        null,
                        key === 'delay' ? 'number' : 'text'
                    );
                    input.oninput = () => {
                        rule[key] = input.value.trim();
                    };
                }
                const mirrors = field(opts, 'Additional webhooks (one per line)');
                const area = node('textarea');
                area.value = (rule.destinations || []).join('\n');
                mirrors.replaceWith(area);
                area.oninput = () => {
                    rule.destinations = area.value
                        .split('\n')
                        .map((v) => v.trim())
                        .filter(Boolean);
                };
                const wait = field(opts, 'Webhook delay (seconds)', rule.webhookDelay || 0, null, 'number');
                wait.min = 0;
                wait.max = 604800;
                wait.oninput = () => (rule.webhookDelay = Number(wait.value));
                effects.append(
                    node(
                        'p',
                        'Runs after saving the matching branch. Event names start with studio.' +
                            table.value +
                            '. Enable Notifications and migrate for inbox delivery. Configure the mail queue for email.'
                    )
                );
                box.append(effects);
            }
            const diagram = node('p');
            const describe = () =>
                (diagram.textContent = [
                    rule.event === 'button' ? rule.label : rule.event,
                    workflowDescription(rule),
                    rule.target + ' = ' + rule.value,
                    rule.otherwise ? 'Else ' + rule.otherwise : '',
                    rule.hook || '',
                    rule.webhook ? 'Queue webhook' : '',
                    rule.email ? 'Notify ' + rule.email : '',
                ]
                    .filter(Boolean)
                    .join(' → '));
            diagram.draggable = true;
            diagram.title = 'Drag to reorder';
            diagram.style.cursor = 'grab';
            diagram.ondragstart = (e) => e.dataTransfer.setData('application/studio-rule', String(i));
            box.ondragover = (e) => {
                if (e.dataTransfer.types.includes('application/studio-rule')) e.preventDefault();
            };
            box.ondrop = (e) => {
                const from = e.dataTransfer.getData('application/studio-rule');
                if (!/^\d+$/.test(from) || !rules[from]) return;
                e.preventDefault();
                rules.splice(i, 0, rules.splice(Number(from), 1)[0]);
                drawRules();
                journal.schedule();
            };
            box.prepend(diagram);
            describe();
            box.onchange = box.oninput = describe;
            ruleMap(box, rule, () => journal.schedule());
            if (rule.event !== 'button')
                box.append(
                    button('Chain from result', () => {
                        const next = targets.find((f) => f.name !== rule.target);
                        if (!next) throw Error('Add a second editable choice or toggle field.');
                        rules.splice(i + 1, 0, {
                            event: rule.event,
                            when: rule.target,
                            equals: rule.value,
                            target: next.name,
                            value: values(next)[0],
                            comparison: 'is',
                        });
                        drawRules();
                        journal.schedule();
                    })
                );
            const shift = (delta) => {
                if (!rules[i + delta]) return;
                rules.splice(i, 1);
                rules.splice(i + delta, 0, rule);
                drawRules();
                journal.schedule();
            };
            line.append(
                button('Earlier', () => shift(-1)),
                button('Later', () => shift(1)),
                button('Remove rule', () => {
                    rules.splice(i, 1);
                    drawRules();
                })
            );
        });
        bar(
            logic,
            button('Add workflow', () => add('create')),
            button('Add action button', () => add('button'))
        );
        if (!owner && !fields.some((f) => f.name === 'approval')) {
            const chain = bar(logic);
            const roles = field(chain, 'Approvers in order', 'manager,director');
            chain.append(
                button('Add approval chain', () => {
                    const approval = approvalChain(roles.value);
                    fields.push(approval.field);
                    rules.push(...approval.rules);
                    draw();
                })
            );
        }
        validationOverview(logic, fields, (index) => {
            active = index;
            draw();
            const summary = [...properties.querySelectorAll('summary')].find(
                (el) => el.textContent === 'Validation and visibility'
            );
            if (summary) {
                summary.parentElement.open = true;
                summary.focus();
                summary.scrollIntoView({ block: 'center' });
            }
        });
        stateTransitions(logic, targets, values, rules, drawRules);
        workflowCanvas(logic, fields, targets, values, rules, drawRules);
        ruleDebugger(logic, fields, rules, drawRules);
        flowDiagram(logic, rules, drawRules);
    }
    const stepsPanel = builderPanel(
        left,
        'Form steps and dependencies',
        'Visual builder',
        'Split before the selected field. Move complete steps together. Visibility and validation inputs must come from earlier fields.'
    );
    const stepsList = node('div');
    stepsPanel.append(stepsList);
    function formSteps() {
        if (!stepsPanel.open) return;
        stepsList.replaceChildren();
        const groups = [];
        for (const f of fields) {
            const name = f.section || 'General';
            if (groups.at(-1)?.name !== name) groups.push({ name, items: [] });
            groups.at(-1).items.push(f);
        }
        const dependencies = (f) =>
            [
                f.dependsOn,
                f.condition?.split('=')[0],
                f.requiredWhen?.split('=')[0],
                ...(f.checks || []).map((c) => c.when),
            ].filter(Boolean);
        function apply(next) {
            const ordered = next.flatMap((g) => g.items);
            for (const [i, f] of ordered.entries())
                for (const key of dependencies(f)) {
                    if (!ordered.slice(0, i).some((x) => x.name === key))
                        throw Error(f.name + ' needs ' + key + ' earlier in the form.');
                }
            const current = fields[active];
            for (const group of next) for (const f of group.items) f.section = group.name;
            active = ordered.indexOf(current);
            fields = ordered;
            layout.value = 'steps';
            draw();
            journal.schedule();
        }
        const line = bar(stepsList);
        const title = field(line, 'New step name');
        line.append(
            button('Split before selection', () => {
                const group = groups.find((g) => g.items.includes(fields[active]));
                const index = group?.items.indexOf(fields[active]);
                if (!index || !title.value.trim() || groups.some((g) => g.name === title.value.trim()))
                    throw Error('Select a later field and enter a unique step name.');
                apply(
                    groups.flatMap((g) =>
                        g !== group
                            ? [g]
                            : [
                                  { name: g.name, items: g.items.slice(0, index) },
                                  { name: title.value.trim(), items: g.items.slice(index) },
                              ]
                    )
                );
            })
        );
        groups.forEach((group, i) => {
            const card = article(group.name, stepsList);
            const row = bar(card);
            for (const f of group.items) {
                const deps = dependencies(f);
                row.append(
                    button(f.label + (deps.length ? ' ← ' + deps.join(', ') : ''), () => {
                        active = fields.indexOf(f);
                        draw();
                    })
                );
            }
            const actions = bar(card);
            for (const [label, offset] of [
                ['Step up', -1],
                ['Step down', 1],
            ]) {
                const move = button(label, () => {
                    const next = [...groups];
                    next.splice(i + offset, 0, ...next.splice(i, 1));
                    apply(next);
                });
                move.disabled = !groups[i + offset];
                actions.append(move);
            }
            if (i)
                actions.append(
                    button('Merge into previous', () =>
                        apply(
                            groups
                                .filter((g) => g !== group)
                                .map((g) =>
                                    g === groups[i - 1] ? { ...g, items: [...g.items, ...group.items] } : g
                                )
                        )
                    )
                );
        });
    }
    stepsPanel.ontoggle = formSteps;
    function draw() {
        formSteps();
        drawRules();
        list.replaceChildren();
        fields.forEach((f, i) => {
            const item = bar(list);
            const select = button(f.label || f.name, () => {
                active = i;
                draw();
            });
            select.classList.toggle('primary', i === active);
            select.title = f.name;
            select.draggable = true;
            select.ondragstart = () => (drag = i);
            select.ondragend = () => (drag = -1);
            item.ondragover = (e) => e.preventDefault();
            item.ondrop = (e) => {
                e.preventDefault();
                move(drag, i);
            };
            const up = button('↑', () => move(i, i - 1)),
                down = button('↓', () => move(i, i + 1));
            up.disabled = i === 0;
            down.disabled = i === fields.length - 1;
            up.setAttribute('aria-label', 'Move ' + f.name + ' up');
            down.setAttribute('aria-label', 'Move ' + f.name + ' down');
            item.append(select, up, down);
            if (!managed.has(f))
                item.append(
                    button('Remove', () => {
                        fields.splice(i, 1);
                        active = Math.max(0, Math.min(active, fields.length - 1));
                        draw();
                    })
                );
        });
        properties.replaceChildren();
        const f = fields[active];
        if (f) {
            const locked = managed.has(f);
            const line = bar(properties);
            const caption = field(line, 'Field label', f.label || f.name);
            if (!locked || f.type === 'boolean') {
                const control = field(
                    line,
                    'Control type',
                    Object.keys(screenTypes).find(
                        (k) => screenTypes[k][1] === (f.widget || 'toggle') && screenTypes[k][0] === f.type
                    ),
                    locked ? ['Checkbox', 'Switch'] : Object.keys(screenTypes)
                );
                control.onchange = () => {
                    if (f.type === 'boolean' && screenTypes[control.value][0] === 'boolean') {
                        f.widget = screenTypes[control.value][1];
                        draw();
                        return;
                    }
                    const next = screenField(
                        f.label,
                        control.value,
                        '',
                        !f.nullable && control.value !== 'Calculated amount'
                    );
                    Object.assign(next, {
                        name: f.name,
                        section: f.section,
                        condition: next.editable ? f.condition : '',
                        required: next.editable && f.required,
                    });
                    fields[active] = next;
                    draw();
                };
            }
            const key = field(line, 'Data key', f.name);
            key.disabled = locked;
            caption.oninput = () => {
                f.label = caption.value;
                list.children[active].firstChild.textContent = f.label || f.name;
                paint();
            };
            key.onchange = () => {
                f.name = key.value.trim();
                draw();
            };
            settingsFor(f, locked);
            function bind(input, prop) {
                if (prop === 'choices') input.onchange = draw;
                input.oninput = () => {
                    f[prop] = input.type === 'checkbox' ? input.checked : input.value;
                    paint();
                };
                return input;
            }
            if (['select', 'radio'].includes(f.widget))
                bind(field(properties, 'Choices, separated by commas', f.choices || ''), 'choices');
            if (f.widget === 'rows') bind(field(properties, 'Nested columns', f.rowKeys || ''), 'rowKeys');
            if (f.widget === 'select') {
                const parent = field(properties, 'Filter choices by', f.dependsOn || '', [
                    '',
                    ...fields
                        .filter((x) => x !== f && x.widget === 'select' && !x.dependsOn)
                        .map((x) => x.name),
                ]);
                parent.onchange = () => {
                    f.dependsOn = parent.value;
                    f.choiceParents = [];
                    draw();
                };
                const source = fields.find((x) => x.name === f.dependsOn);
                if (source) {
                    f.choiceParents ??= [];
                    const options = f.choices.split(',').map((c) => c.trim());
                    f.choiceParents.length = options.length;
                    options.forEach((key, i) => {
                        const value = field(properties, 'Show ' + key + ' for', f.choiceParents[i] || '', [
                            '',
                            ...source.choices.split(',').map((x) => x.trim()),
                        ]);
                        value.onchange = () => {
                            f.choiceParents[i] = value.value;
                            paint();
                        };
                    });
                }
            }
            const sizing = bar(properties);
            bind(field(sizing, 'Field width', f.width || 'Full', ['Full', 'Half', 'Third']), 'width');
            const index = bind(
                field(sizing, 'Database index', f.index || '', ['', 'index', 'unique']),
                'index'
            );
            index.options[0].textContent = 'None';
            if (f.relation || f.widget === 'relation') {
                index.options[1].textContent = 'Many to one';
                index.options[2].textContent = 'One to one';
            }
            index.disabled = locked || f.type === 'text';
            const section = bind(field(properties, 'Form section', f.section || 'General'), 'section');
            section.placeholder = 'General';
            const flags = bar(properties);
            const flag = (label, key, value) => bind(field(flags, label, value, null, 'checkbox'), key);
            const required = flag('Required', 'required', !f.nullable || !!f.required);
            required.disabled = (locked && !f.nullable) || f.editable === false;
            if (!locked && !owner)
                required.oninput = () => {
                    f.required = required.checked;
                    f.nullable = !required.checked || !!f.condition;
                    draw();
                };
            flag('Show in list', 'list', f.list !== false);
            if (['string', 'text'].includes(f.type)) flag('Search', 'search', !!f.search);
            flag('Filter', 'filter', !!f.filter);
            flag('Table badge', 'badge', !!f.badge);
            flag('Show in detail', 'detail', f.detail !== false);
            const extra = node('details');
            extra.append(node('summary', 'Validation and visibility'));
            properties.append(extra);
            if (['integer', 'bigInteger', 'decimal', 'string', 'text'].includes(f.type)) {
                const limits = bar(extra),
                    length = ['string', 'text'].includes(f.type) ? ' length' : '';
                for (const prop of ['minimum', 'maximum'])
                    bind(
                        field(
                            limits,
                            (prop === 'minimum' ? 'Minimum' : 'Maximum') + length,
                            f[prop] ?? '',
                            null,
                            'number'
                        ),
                        prop
                    );
            }
            if (f.editable !== false && ['text', 'textarea', 'email', 'url'].includes(f.widget))
                bind(
                    field(extra, 'Validation format', f.format || '', ['', 'email', 'url', 'alpha', 'slug']),
                    'format'
                );
            if (f.editable !== false)
                bind(field(extra, 'Validation message', f.errorText || ''), 'errorText');
            if (f.nullable && f.editable !== false) {
                if (!f.relation && !f.required)
                    bind(field(extra, 'Write role', f.writeRole || ''), 'writeRole');
                const [key, trigger] = (f.requiredWhen || '').split('=');
                const condition = bar(extra);
                const test = field(condition, 'Required when', key, [
                    '',
                    ...fields.filter((x) => x !== f).map((x) => x.name),
                ]);
                const expectedValue = field(condition, 'Required value', trigger || '');
                expectedValue.disabled = !test.value;
                test.onchange = expectedValue.oninput = () => {
                    expectedValue.disabled = !test.value;
                    f.requiredWhen = test.value ? test.value + '=' + expectedValue.value : '';
                    paint();
                };
                const validationGroup = node('details');
                validationGroup.append(node('summary', 'Additional required conditions'));
                extra.append(validationGroup);
                const sources = fields.filter((x) => x !== f && x.editable !== false && !x.relation);
                if (sources.length) {
                    workflowConditions(validationGroup, f, sources, () => []);
                    for (const event of ['input', 'change', 'click'])
                        validationGroup.addEventListener(event, () => queueMicrotask(paint));
                }
                const [dep, expected] = (f.condition || '').split('=');
                const rule = bar(extra);
                const other = field(rule, 'Show only when', dep, [
                    '',
                    ...fields.filter((x) => x !== f).map((x) => x.name),
                ]);
                other.options[0].textContent = 'Always visible';
                const match = field(rule, 'Equals', expected || '');
                const sync = () => {
                    match.disabled = !other.value;
                    f.condition = other.value ? other.value + '=' + match.value : '';
                    paint();
                };
                match.disabled = !dep;
                other.onchange = match.oninput = sync;
                if (layout.value === 'steps')
                    extra.append(
                        button('Apply visibility to step', () => {
                            const step = fields.filter(
                                (x) => (x.section || 'General') === (f.section || 'General')
                            );
                            if (
                                step.some(
                                    (x) =>
                                        x.name === other.value ||
                                        x.formula ||
                                        x.editable === false ||
                                        x.writeRole ||
                                        x.relation
                                )
                            )
                                throw Error(
                                    'Choose a separate step with editable fields and a condition from another step.'
                                );
                            if (
                                other.value &&
                                (!match.value ||
                                    fields.findIndex((x) => x.name === other.value) >=
                                        fields.indexOf(step[0]))
                            )
                                throw Error('Choose a field from an earlier step and enter a value.');
                            if (
                                !confirm(
                                    'Replace visibility rules for this step? Conditional fields become nullable.'
                                )
                            )
                                return;
                            for (const x of step) {
                                x.condition = f.condition;
                                if (other.value) x.nullable = true;
                            }
                            draw();
                            journal.schedule();
                        })
                    );
            }
        }
        const previous = sort.value;
        sort.replaceChildren(
            new Option('Record ID', 'id'),
            ...fields.map((x) => new Option(x.label || x.name, x.name))
        );
        sort.value = fields.some((x) => x.name === previous) ? previous : 'id';
        paint();
    }
    let ticket = 0,
        timer;
    function paint() {
        pageSettings.hidden = !separate.checked;
        for (const [key, page] of Object.entries(pageFields)) page.row.hidden = key !== mode.value;
        const currentPage = separate.checked ? mode.value : '';
        const page = pageFields[currentPage];
        const sorted = orderedFields(page);
        fieldOrder.replaceChildren();
        if (page && fields.length > 1) {
            const row = bar(fieldOrder);
            const chips = bar(fieldOrder);
            let dragged = -1;
            const reorder = (from, to) => {
                if (from < 0 || to < 0 || to >= sorted.length || from === to) return;
                const names = sorted.map((f) => f.name);
                names.splice(to, 0, ...names.splice(from, 1));
                page.order = names;
                paint();
                journal.schedule();
                fieldOrder.querySelectorAll('[draggable]')[to]?.focus();
            };
            sorted.forEach((f, i) => {
                const chip = node('button', f.label || f.name);
                chip.title = 'Drag to reorder or use the left and right arrows';
                chip.draggable = true;
                chip.ondragstart = (e) => {
                    dragged = i;
                    e.dataTransfer.setData('text/plain', f.name);
                };
                chip.ondragend = () => (dragged = -1);
                chip.ondragover = (e) => {
                    if (dragged >= 0) e.preventDefault();
                };
                chip.ondrop = (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    reorder(dragged, i);
                };
                chip.onkeydown = (e) => {
                    if (!['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
                    e.preventDefault();
                    reorder(i, i + (e.key === 'ArrowLeft' ? -1 : 1));
                };
                chip.onclick = () => reorder(i, 0);
                chips.append(chip);
            });
            const orderField = field(row, 'Move field to top', '', ['', ...sorted.map((f) => f.name)]);
            orderField.onchange = () => {
                if (!orderField.value) return;
                page.order = [
                    orderField.value,
                    ...sorted.map((f) => f.name).filter((n) => n !== orderField.value),
                ];
                paint();
                journal.schedule();
            };
            row.append(
                button('Reset order', () => {
                    page.order = [];
                    paint();
                    journal.schedule();
                })
            );
        }
        pageHint.textContent =
            '?screen=' + currentPage + (['edit', 'detail'].includes(currentPage) ? '&id=1' : '');
        permissionTable();
        schemaRows.replaceChildren();
        grid(
            schemaRows,
            fields.map((f) => ({
                Column: f.name,
                Type: f.type,
                Index: f.index || '—',
                Nullable: f.nullable ? 'Yes' : 'No',
                Relationship: f.relation
                    ? (f.index === 'unique' ? '1 → 1 ' : 'Many → 1 ') + f.relation.table + '.id'
                    : '—',
            })),
            false
        );
        frame.style.maxWidth =
            device.value === 'Mobile' ? '360px' : device.value === 'Tablet' ? '768px' : '100%';
        const stamp = ++ticket;
        clearTimeout(timer);
        shell.innerHTML = '<slot></slot>';
        preview.replaceChildren(node('h2', title.value));
        const summary = node('div');
        preview.append(summary);
        examples.querySelector('button')?.remove();
        const allRows = scenario.value === 'Example' ? localRows || exampleRows() : [];
        const rows =
            currentPage === 'create'
                ? []
                : currentPage && !['list', 'dashboard'].includes(currentPage)
                  ? allRows.slice(0, 1)
                  : allRows;
        if (pageLayout.value)
            api('previewLayout', { layout: pageLayout.value, sample: { rows, page: 1 } })
                .then(({ html }) => {
                    if (stamp === ticket) shell.innerHTML = html;
                })
                .catch((e) => {
                    if (stamp === ticket) preview.prepend(node('p', e.message));
                });
        if (scenario.value === 'Loading' || scenario.value === 'Error') {
            preview.append(
                node('p', scenario.value === 'Loading' ? 'Loading records…' : 'Unable to load records.')
            );
            return;
        }
        if (page) {
            const nav = bar(preview);
            for (const [key, item] of Object.entries(pageChoices())) {
                if (key === 'create' && !endpoints.post.checked) continue;
                if (key === 'edit' && !endpoints.put.checked && !endpoints.delete.checked) continue;
                if (item.role && item.role !== previewRole.value) continue;
                nav.append(
                    button('→ ' + key[0].toUpperCase() + key.slice(1), () => {
                        mode.value = key;
                        paint();
                    })
                );
            }
            if (page.gate.value && page.gate.value !== previewRole.value) {
                preview.append(node('p', 'This role cannot open this page.'));
                return;
            }
            preview.append(node('h3', page.title.value));
            if (page.view.value) {
                const host = node('div');
                preview.append(host);
                api('renderDesign', {
                    design: { partial: true, blocks: [{ type: 'Component', reference: page.view.value }] },
                    sample: { rows, record: rows[0] || {}, page: 1, count: rows.length },
                })
                    .then((data) => {
                        if (stamp === ticket) host.attachShadow({ mode: 'open' }).innerHTML = data.html;
                    })
                    .catch((error) => (host.textContent = error.message));
            }
            if (currentPage === 'dashboard') {
                const cards = node('div');
                cards.className = 'metricCards';
                preview.append(cards);
                const metric = (label, value) => {
                    const card = node('div');
                    card.append(node('strong', String(value)), node('span', label));
                    cards.append(card);
                };
                metric('Records on this page', rows.length);
                for (const f of sorted.filter((f) => f.list !== false))
                    metric(
                        (f.label || f.name) + ' (' + f.name + ') filled',
                        rows.filter((r) => r[f.name] != null && r[f.name] !== '').length
                    );
                return;
            }
            if (currentPage === 'detail') {
                for (const f of sorted.filter((f) => f.detail !== false))
                    preview.append(node('p', (f.label || f.name) + ' · ' + (rows[0]?.[f.name] ?? '—')));
                return;
            }
        }
        if (currentPage === 'list' || (!page && listMode.checked)) {
            if (!rows.length) preview.append(node('p', 'No records found.'));
            else
                grid(
                    preview,
                    rows.map((row) =>
                        Object.fromEntries([
                            ['ID', row.id],
                            ...sorted
                                .filter((f) => f.list !== false)
                                .map((f) => {
                                    let value = row[f.name];
                                    if (f.badge) {
                                        const pill = node('span', String(value));
                                        pill.className = 'recordBadge';
                                        value = pill;
                                    }
                                    return [f.label || f.name, value];
                                }),
                        ])
                    ),
                    false
                );
        }
        if (currentPage === 'list') return;
        let currentSection, section;
        const navigation = bar(preview),
            sections = [];
        let activeStep = 0;
        const controls = new Map();
        for (const f of sorted) {
            const label = f.label || f.name;
            const heading = f.section || 'General';
            if (heading !== currentSection) {
                currentSection = heading;
                section = node('fieldset');
                if (fields.some((x) => x.width && x.width !== 'Full')) section.className = 'record-fields';
                section.append(node('legend', heading));
                sections.push(section);
                preview.append(section);
                if (layout.value !== 'sections')
                    navigation.append(
                        button((layout.value === 'steps' ? sections.length + ' · ' : '') + heading, () => {
                            activeStep = sections.indexOf(sectionForButton);
                            sync();
                        })
                    );
            }
            const sectionForButton = section;
            const options = f.relation
                ? ['', 'Example ' + f.relation.display]
                : ['select', 'radio'].includes(f.widget)
                  ? ['', ...f.choices.split(',').map((v) => v.trim())]
                  : null;
            const type = f.formula
                ? 'text'
                : {
                      boolean: 'checkbox',
                      date: 'date',
                      dateTime: 'datetime-local',
                      decimal: 'number',
                      integer: 'number',
                      bigInteger: 'number',
                  }[f.type] ||
                  { image: 'file', file: 'file', email: 'email', url: 'url' }[f.widget] ||
                  'text';
            const caption = label + (!f.nullable || f.required ? ' *' : '');
            let input =
                type === 'checkbox'
                    ? booleanControl(section, caption, f)
                    : field(section, caption, type === 'file' ? '' : (f.default ?? ''), options, type);
            if (['textarea', 'rich'].includes(f.widget) || (!f.widget && f.type === 'text')) {
                const area = node('textarea');
                area.value = input.value;
                input.replaceWith(area);
                input = area;
            }
            input.parentElement.classList.add('record-' + (f.width || 'Full'));
            if (currentPage === 'edit' && rows[0] && input.type !== 'file') {
                if (input.type === 'checkbox') input.checked = !!Number(rows[0][f.name]);
                else if (input.tagName !== 'SELECT' || !f.relation) input.value = rows[0][f.name] ?? '';
            }
            input.disabled = f.editable === false || !!(f.writeRole && previewRole.value !== f.writeRole);
            if (f.widget === 'rows' && !input.disabled) {
                if (!rows.length || currentPage !== 'edit') input.value = '';
                try {
                    studioLines(
                        input,
                        f.rowKeys.split(',').map((v) => v.trim())
                    );
                } catch {
                    input.value = '';
                }
            }
            controls.set(f, input);
        }
        examples.append(
            button('Fill sample', () => {
                const row = exampleRows()[0];
                for (const [f, input] of controls) {
                    if (f.formula || input.type === 'file') continue;
                    if (input.type === 'checkbox') input.checked = true;
                    else if (input.tagName === 'SELECT') input.selectedIndex = 1;
                    else input.value = row[f.name];
                }
                sync();
            })
        );
        navigation.hidden = navigation.children.length < 2;
        const simulation = bar(preview);
        const outcome = node('div');
        outcome.setAttribute('aria-live', 'polite');
        preview.append(outcome);
        const getControl = (name) => controls.get(fields.find((f) => f.name === name));
        function matches(rule) {
            return workflowMatches(rule, (key) => {
                const el = getControl(key);
                return el?.type === 'checkbox' ? el.checked : el?.value;
            });
        }
        function tryRules(set) {
            const changes = [],
                steps = [];
            const record = new Map(
                fields.map((f) => {
                    const el = getControl(f.name);
                    return [f.name, el?.type === 'checkbox' ? String(Number(el.checked)) : el?.value];
                })
            );
            for (const rule of set) {
                const pass = workflowMatches(rule, (key) => record.get(key)),
                    next = pass ? rule.value : rule.otherwise;
                const before = record.get(rule.target);
                if (next) record.set(rule.target, next);
                steps.push({
                    step: rules.indexOf(rule) + 1,
                    test: workflowDescription(rule),
                    branch: pass ? 'Match' : 'Otherwise',
                    field: rule.target,
                    before,
                    after: next || 'Skipped',
                    effects: pass
                        ? [
                              rule.hook && 'Event',
                              rule.webhook && 'Webhook',
                              rule.email && 'Email',
                              rule.recipient && 'Inbox',
                          ]
                              .filter(Boolean)
                              .join(', ')
                        : '',
                });
                const failure = (!pass && rule.reject) || nestedSteps(rule, pass, record, steps);
                if (failure) {
                    outcome.textContent = 'Save rejected · ' + failure;
                    return;
                }
            }
            for (const step of steps) {
                const el = getControl(step.field);
                if (!el || step.after === 'Skipped') continue;
                if (el.type === 'checkbox') el.checked = step.after === '1';
                else el.value = step.after;
                changes.push(step.field + ' → ' + step.after);
            }
            outcome.textContent = changes.length
                ? 'Preview only · ' + changes.join(', ')
                : 'No rule matched.';
            grid(outcome, steps, false);
            sync();
        }
        refreshSimulation = () => {
            simulation.replaceChildren();
            for (const event of ['create', 'update']) {
                const set = rules.filter((rule) => rule.event === event || rule.event === 'save');
                if (set.length) simulation.append(button('Try ' + event, () => tryRules(set)));
            }
            for (const rule of rules.filter(
                (r) => r.event === 'button' && (!r.role || r.role === previewRole.value) && matches(r)
            ))
                simulation.append(button(rule.label || 'Action', () => tryRules([rule])));
            simulation.hidden = !simulation.children.length;
        };
        const sync = () => {
            const evaluating = new Set();
            function amount(key) {
                const f = fields.find((x) => x.name === key);
                if (!f) return key;
                if (!f.formula) return controls.get(f).value;
                if (evaluating.has(f)) throw new Error('Circular formula');
                evaluating.add(f);
                const result = evaluateFormula(f.formula, amount);
                evaluating.delete(f);
                return result;
            }
            for (const [f, input] of controls)
                if (f.formula) {
                    evaluating.clear();
                    try {
                        input.value = amount(f.name);
                    } catch (error) {
                        input.value = error.message;
                    }
                }
            for (const [f, input] of controls) {
                if (f.dependsOn && input.options) {
                    const parent = controls.get(fields.find((x) => x.name === f.dependsOn));
                    [...input.options].slice(1).forEach((option, i) => {
                        option.hidden = option.disabled =
                            !parent?.value || parent.value !== f.choiceParents?.[i];
                        if (option.disabled && option.selected) input.value = '';
                    });
                }
                const [check, expected] = (f.requiredWhen || '').split('=');
                const required =
                    !!f.required ||
                    !f.nullable ||
                    !!(check && matches({ when: check, equals: expected })) ||
                    !!(
                        f.checks?.length &&
                        (f.combine === 'any'
                            ? f.checks.some((c) => matches(c))
                            : f.checks.every((c) => matches(c)))
                    );
                input.required = required && input.type !== 'checkbox' && !input.disabled;
                input.setCustomValidity(input.required && !input.value ? f.errorText || 'Required' : '');
                const [dep, test] = (f.condition || '').split('=');
                const source = controls.get(fields.find((x) => x.name === dep));
                input.parentElement.hidden =
                    !!dep &&
                    (source?.type === 'checkbox' ? String(Number(source.checked)) : source?.value) !== test;
            }
            if (layout.value !== 'sections') {
                const enabled = sections.map((el) =>
                    [...el.querySelectorAll('label')].some((label) => !label.hidden)
                );
                if (!enabled[activeStep]) activeStep = enabled.indexOf(true);
                sections.forEach((section, i) => {
                    section.hidden = i !== activeStep;
                    navigation.children[i].hidden = !enabled[i];
                    navigation.children[i].disabled = i === activeStep;
                });
            }
            refreshSimulation();
        };
        for (const input of controls.values()) input.oninput = input.onchange = sync;
        sync();
        if (view.value)
            timer = setTimeout(async () => {
                try {
                    const data = await api('renderDesign', {
                        ...(view.value === ':summary'
                            ? { summaryColumns: fields.filter((f) => f.list !== false).map((f) => f.name) }
                            : {
                                  design: {
                                      partial: true,
                                      blocks: [{ type: 'Component', reference: view.value }],
                                  },
                              }),
                        sample: { rows, record: rows[0] || {}, count: rows.length, page: 1 },
                    });
                    if (ticket === stamp) summary.attachShadow({ mode: 'open' }).innerHTML = data.html;
                } catch (error) {
                    summary.textContent = error.message;
                }
            }, 150);
    }
    function start() {
        rules.length = 0;
        const preset = starter.value;
        title.value = preset === 'Blank' ? '' : preset;
        fields = screenStarters[preset].map(([label, kind, choices], i) =>
            screenField(label, kind, choices, i === 0)
        );
        if (preset === 'Quotations') {
            fields = starterFields(preset);
            layout.value = 'steps';
        }
        if (preset === 'Orders') {
            fields[1].required = fields[2].required = true;
            fields[1].minimum = '0';
            fields[2].minimum = '1';
            fields[3].formula = { left: 'unit_price', op: '*', right: 'quantity' };
            fields[4].default = 'Draft';
            rules.push(
                { event: 'create', when: 'status', equals: 'Draft', target: 'status', value: 'Pending' },
                {
                    event: 'button',
                    label: 'Fulfill order',
                    when: 'status',
                    equals: 'Pending',
                    target: 'status',
                    value: 'Fulfilled',
                }
            );
        }
        active = 0;
        suggest();
        draw();
    }
    async function reviewScreen() {
        validateGuide();
        const screen = {
            rules,
            traceRules: traceRules.checked,
            pages: pageChoices(),
            reports: reports.checked,
            tableTools: tableTools.checked || reports.checked,
            grid: listMode.checked || tableTools.checked || reports.checked,
            title: title.value.trim(),
            view: view.value,
            pageLayout: pageLayout.value,
            sort: sort.value,
            direction: direction.value,
            pageSize: Number(size.value),
        };
        const request = {
            module: path(),
            kind: owner ? 'regenerate' : 'module',
            fields,
            screen,
            layout: layout.value,
            engine: engine.value,
            blueprintHash: doc?.hash,
            readerRole: split.checked ? reader.value.trim() : '',
            methods: selectedMethods(),
        };
        if (!owner)
            Object.assign(request, {
                crud: true,
                parts: ['model', 'http', 'database', 'templates'],
                table: table.value.trim(),
                slug: slug.value.trim(),
                role: role.value.trim(),
                split: split.checked,
                pivot: pivot.value,
                pivotLink: pivotMetadata(),
                existing: !!imported,
                timestamps: imported ? imported.timestamps : true,
                soft: protect.checked,
                test: true,
                version: '0.1.0',
                description: title.value.trim(),
                requires: [
                    ...new Set(
                        [
                            ...fields.filter((f) => f.relation).map((f) => f.relation.id),
                            sources.find(([, s]) => s.table === pivot.value)?.[1].id,
                            ...[
                                pageLayout.value,
                                view.value,
                                ...Object.values(screen.pages).map((p) => p.view),
                            ]
                                .filter((ref) => ref.startsWith('@'))
                                .map((ref) => ref.slice(1).split('/')[0]),
                        ].filter(Boolean)
                    ),
                ].join('\n'),
            });
        await generate(request, (result) => screenReady(request, result, old));
        const summary = node('section');
        summary.append(
            node('h2', screen.title),
            node('p', path() + ' · /' + slug.value + ' · ' + fields.length + ' fields · ' + layout.value),
            node(
                'p',
                'Applying writes project files. Review database changes separately before running migrations.'
            )
        );
        if (old && engine.value !== (old.engine || 'php'))
            summary.append(
                node(
                    'p',
                    'Converting the form and navigation removes the previous files after backup. Existing custom field views keep their engine.'
                )
            );
        for (const file of $('diff').children) file.open = false;
        $('diff').prepend(summary);
    }
    title.oninput = () => {
        suggest();
        paint();
    };
    group.oninput = suggest;
    layout.onchange = () => draw();
    view.onchange = paint;
    starter.onchange = start;
    if (old) {
        suggest();
        draw();
        sort.value = old.screen?.sort || 'id';
    } else if (imported) {
        title.value = imported.existing.replaceAll('_', ' ');
        fields = imported.fields;
        table.dataset.manual = '1';
        table.value = imported.existing;
        table.disabled = true;
        protect.checked = imported.soft;
        protect.disabled = true;
        listMode.checked = separate.checked = true;
        for (const key of ['post', 'put', 'delete']) endpoints[key].checked = false;
        add.hidden = true;
        setup.append(
            node(
                'p',
                'Reusing ' +
                    table.value +
                    ' without a create-table migration. Check generated id and required columns before enabling writes.'
            )
        );
        suggest();
        draw();
    } else if (definition) {
        starter.value = 'Blank';
        title.value = definition.title;
        fields = registryFields(definition);
        active = 0;
        suggest();
        draw();
    } else start();
    journal.refresh();
    const validateGuide = moduleGuide({
        setup,
        columns,
        logic,
        title,
        label,
        starter,
        fields: () => fields,
        select: (i) => {
            active = i;
            draw();
        },
        review: reviewButton,
        actions,
        journal,
        canInsert: !imported,
        saveField: () => fields[active],
        addField: (data) => {
            const base = screenKey(data.label) || 'field';
            let name = base;
            for (let i = 2; fields.some((f) => f.name === name); i++) name = base + '_' + i;
            fields.push({ ...data, name, editable: true });
            active = fields.length - 1;
            draw();
            journal.schedule();
        },
    });
}
function screenReady(data, result, old) {
    current = data.module;
    show('panel', data.screen.title, 'Visual builder / Saved');
    panel.replaceChildren();
    const box = article('Module files saved');
    const settings = old || data;
    const slug = settings.slug || settings.table.replaceAll('_', '-');
    if (data.screen.view === ':summary')
        bar(
            box,
            button('Customize summary', () =>
                tool('Templates', { module: data.module, view: 'record_summary' })
            )
        );
    box.append(node('p', result.created.length + ' files · Backup ' + result.revision));
    if (current.includes('/'))
        box.append(node('p', 'Check that modules.paths includes this group before running migrations.'));
    box.append(
        node('h2', '1 · Check the database'),
        node(
            'p',
            'Preview pending SQL first. Running migrations applies all pending changes on the default connection.'
        )
    );
    bar(
        box,
        button('Preview pending SQL', () => tool('Commands', 'migrate --pretend')),
        button('Open migration command', () => tool('Commands', 'migrate'))
    );
    box.append(
        node('h2', '2 · Give users access'),
        node(
            'p',
            settings.role
                ? 'Assign the role ' + settings.role + ' through your application.'
                : 'Grant ' +
                      settings.table +
                      (settings.split
                          ? '.view for reading and the appropriate write permissions.'
                          : '.manage through your application.')
        )
    );
    box.append(
        node('h2', '3 · Try the screen'),
        node('p', 'Start the application and open /' + slug + ' as a user with access.')
    );
    bar(
        box,
        button('Edit visually', () => tool('Visual builder', data.module)),
        button('Open files', () => openModule(data.module)),
        button('Backups', () => tool('Backups'))
    );
}

// Each connection is an ordinary conditional action. The server validates it with other rules.
function stateTransitions(host, targets, values, rules, redraw) {
    const choices = targets.filter((f) => !f.writeRole && values(f).length >= 2);
    if (!choices.length) return;
    const panel = builderPanel(
        host,
        'State transitions',
        'Routes',
        'Pick two states or drag one onto another to create a record action. Each action still requires update access.'
    );
    const selector = field(
        panel,
        'Transition field',
        choices[0].name,
        choices.map((f) => f.name)
    );
    const cards = node('div');
    cards.className = 'builderTiles';
    panel.append(cards);
    const line = bar(panel);
    const from = field(line, 'Current state', '', []),
        to = field(line, 'Next state', '', []);
    const settings = bar(panel);
    const caption = field(settings, 'Action caption'),
        role = field(settings, 'Additional role');
    const status = builderNotice(panel);
    const states = () => values(choices.find((f) => f.name === selector.value));
    const matches = () =>
        rules.filter((r) => r.event === 'button' && r.when === selector.value && r.target === selector.value);
    const title = (v) =>
        ['toggle', 'checkbox'].includes(choices.find((f) => f.name === selector.value).widget)
            ? v === '1'
                ? 'On'
                : 'Off'
            : v;
    let picking = false;
    const show = () => {
        const actions = matches();
        caption.value = selector.value + ' · ' + title(from.value) + ' → ' + title(to.value);
        status.textContent =
            title(from.value) + ' → ' + title(to.value) + ' · ' + actions.length + ' existing transitions';
        cards.replaceChildren();
        for (const value of states()) {
            const tile = button(title(value), () => {
                if (picking && from.value !== value) {
                    to.value = value;
                    picking = false;
                } else {
                    from.value = value;
                    picking = true;
                    if (to.value === value) to.value = states().find((v) => v !== value);
                }
                show();
                cards.children[states().indexOf(value)]?.focus();
            });
            const next = actions.filter((r) => r.equals === value).map((r) => title(r.value));
            tile.append(node('small', next.length ? '→ ' + next.join(', ') : 'No outgoing action'));
            tile.setAttribute('aria-pressed', String(from.value === value));
            tile.draggable = true;
            tile.ondragstart = (e) => e.dataTransfer.setData('application/x-studio-state', value);
            tile.ondragover = (e) => e.preventDefault();
            tile.ondrop = (e) => {
                e.preventDefault();
                const origin = e.dataTransfer.getData('application/x-studio-state');
                if (!states().includes(origin) || origin === value) return;
                from.value = origin;
                to.value = value;
                picking = false;
                show();
            };
            cards.append(tile);
        }
    };
    selector.onchange = () => {
        picking = false;
        for (const el of [from, to]) el.replaceChildren(...states().map((v) => new Option(title(v), v)));
        to.selectedIndex = 1;
        show();
    };
    from.onchange = to.onchange = show;
    selector.onchange();
    panel.append(
        primaryButton('Add transition', () => {
            const label = caption.value.trim();
            if (from.value === to.value) throw Error('Choose two different states.');
            if (
                !label ||
                new TextEncoder().encode(label).length > 80 ||
                rules.some((r) => r.event === 'button' && r.label === label)
            )
                throw Error('Choose a distinct action caption up to 80 bytes.');
            if (
                matches().some(
                    (r) =>
                        r.equals === from.value &&
                        r.value === to.value &&
                        (r.role || '') === role.value.trim()
                )
            )
                throw Error('This transition already exists.');
            rules.push({
                event: 'button',
                label,
                role: role.value.trim(),
                when: selector.value,
                equals: from.value,
                target: selector.value,
                value: to.value,
            });
            redraw();
            const last = host.querySelectorAll('.recordRule');
            last[last.length - 1]?.querySelector('input')?.focus();
        })
    );
}
