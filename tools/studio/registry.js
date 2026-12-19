'use strict';

function builderSchema(data) {
    const version = data.schemaVersion ?? 1;
    if (![1, 2].includes(version)) throw Error('Update Studio to edit this builder file.');
    if (version === 1) for (const f of data.fields || []) if (f.widget === 'switch') f.widget = 'toggle';
    data.schemaVersion = 2;
    return data;
}
function registryFields(entry) {
    const used = new Set(['id', 'created_at', 'updated_at', 'deleted_at']);
    return entry.items.map((item) => {
        if (!Object.hasOwn(screenTypes, item.type)) throw Error('Unknown Studio control ' + item.type);
        const result = screenField(item.label, item.type, item.choices || '', !!item.required);
        const base = /^[a-z]/.test(result.name) ? result.name.slice(0, 54) : 'field';
        result.name = base;
        for (let i = 2; used.has(result.name); i++) result.name = base + '_' + i;
        used.add(result.name);
        return result;
    });
}
function registryBlocks(items, depth = 0) {
    if (!Array.isArray(items) || depth > 5) throw Error('Check nested extension layers.');
    return items.map((item) => {
        if (!Object.hasOwn(defaultBlocks, item.type)) throw Error('Unknown Studio layer ' + item.type);
        const block = { ...designBlock(item.type), ...structuredClone(item) };
        if (block.type === 'Container') block.children = registryBlocks(block.children, depth + 1);
        return block;
    });
}
async function startDefinition(entry) {
    if (entry.type === 'panel') {
        const box = $('settings');
        box.replaceChildren(node('h2', entry.title));
        const key = 'studio.panel.' + project.workspace + '.' + entry.title;
        const done = new Set(JSON.parse(localStorage.getItem(key) || '[]'));
        const checks = [];
        for (const item of entry.items) {
            if (item.type === 'check') {
                const check = field(box, item.label, done.has(item.label), null, 'checkbox');
                checks.push(check);
                check.onchange = () => {
                    if (check.checked) done.add(item.label);
                    else done.delete(item.label);
                    localStorage.setItem(key, JSON.stringify([...done]));
                };
            } else if (item.type === 'tool') {
                if (!Object.hasOwn(tools, item.target)) throw Error('Unknown Studio tool ' + item.target);
                box.append(
                    button(item.label, () => {
                        $('preferences').close();
                        return tool(item.target);
                    })
                );
            } else box.append(node('p', item.label));
        }
        return showSettings(
            button('Reset checklist', () => {
                for (const check of checks) check.checked = false;
                done.clear();
                localStorage.removeItem(key);
            })
        );
    }
    if (entry.type === 'application') return tool('Application builder', entry);
    if (entry.type === 'module') {
        registryFields(entry);
        return tool('Visual builder', { definition: entry });
    }
    const blocks =
        entry.type === 'theme' ? [designBlock('Title'), designBlock('Text')] : registryBlocks(entry.items);
    await api('designSource', { engine: 'php', design: { blocks, theme: entry.theme } });
    return tool('Templates', { definition: entry });
}
async function extensionPanel() {
    const registry = await api('registry');
    const box = article('Project extensions');
    box.append(
        node(
            'p',
            'Add JSON extensions under tools/studio-extensions/. Open a starter in a builder and review the generated files before applying.'
        )
    );
    for (const error of registry.errors) box.append(node('p', error));
    grid(
        box,
        registry.entries.map(({ id, definition: d }) => ({
            id,
            title: d.title,
            type: d.type,
            action: button(d.type === 'panel' ? 'Open panel' : 'Open starter', () => startDefinition(d)),
        }))
    );
    const examples = bar(box);
    for (const entry of [
        {
            version: 2,
            type: 'panel',
            title: 'Release review',
            items: [
                { type: 'note', label: 'Check the migration plan before packaging.' },
                { type: 'tool', label: 'Review migrations', target: 'Commands' },
                { type: 'check', label: 'Verified pending SQL' },
                { type: 'tool', label: 'Check readiness', target: 'Release preparation' },
            ],
        },
        {
            version: 2,
            type: 'application',
            title: 'Sales',
            items: [
                { type: 'Contacts', label: 'Customers' },
                { type: 'Orders', label: 'Orders', requires: 'Customers' },
            ],
        },
        {
            version: 2,
            type: 'module',
            title: 'Customers',
            items: [
                { type: 'Short text', label: 'Name', required: true },
                { type: 'Email', label: 'Email' },
            ],
        },
        {
            version: 2,
            type: 'component',
            title: 'Intro',
            items: [
                { type: 'Heading', text: 'Welcome {{name}}' },
                { type: 'Text', text: 'Your dashboard' },
            ],
        },
        {
            version: 2,
            type: 'theme',
            title: 'Midnight',
            theme: { mode: 'Dark', font: 'Serif', background: '#182231', ink: '#ffffff', accent: '#addbff' },
        },
    ])
        examples.append(
            button('Download ' + entry.type + ' example', () =>
                download(entry.type + '.json', new Blob([JSON.stringify(entry, null, 2)]))
            )
        );
    box.append(node('details'));
    const types = box.lastChild;
    types.append(
        node('summary', 'Available controls and layers'),
        node('p', Object.keys(screenTypes).join(' · ')),
        node('p', Object.keys(defaultBlocks).join(' · '))
    );
    const assistant = article('Optional AI assistant');
    const task = field(assistant, 'Assistant task', 'module', [
        'module',
        'application',
        'template',
        'relationships',
        'explain',
        'tests',
        'documentation',
    ]);
    const prompt = node('textarea');
    prompt.rows = 5;
    prompt.style.width = '100%';
    prompt.setAttribute('aria-label', 'Prompt');
    prompt.placeholder = 'Create a customer directory with name, email and registration date.';
    const result = node('div');
    const ask = button('Generate suggestion', async () => {
        result.replaceChildren(node('p', 'Waiting for provider…'));
        try {
            const entry = await api('assist', { task: task.value, prompt: prompt.value });
            result.replaceChildren(
                node('h3', entry.title),
                node('pre', entry.text || JSON.stringify(entry, null, 2))
            );
            if (entry.type !== 'answer')
                result.append(
                    button('Open suggestion in builder', () => startDefinition(entry)),
                    button('Refine suggestion', () => {
                        prompt.value += '\nRevise the following suggestion.\n' + JSON.stringify(entry);
                        prompt.focus();
                    }),
                    button('Export suggested blueprint', () => downloadData('suggestion.json', entry))
                );
            else
                result.append(
                    button('Download answer', () => download('suggestion.txt', new Blob([entry.text])))
                );
        } catch (e) {
            result.replaceChildren(node('p', e.message));
        }
    });
    const scaffold = bar(assistant);
    const entity = field(scaffold, 'Entity name'),
        columns = field(scaffold, 'Fields and types');
    scaffold.append(
        button('Prepare module prompt', () => {
            task.value = 'module';
            prompt.value =
                'Create a module for ' +
                entity.value +
                ' with these fields and types. ' +
                columns.value +
                '. Use only the supported fields in the Studio schema.';
            prompt.focus();
        })
    );
    const contextRow = bar(assistant);
    const contextModule = chooseModule(contextRow);
    contextRow.append(
        button('Append schema summary', async () => {
            const model = JSON.parse(
                (await api('read', { module: contextModule.value, file: 'builder.json' })).content
            );
            prompt.value +=
                '\nCurrent table ' +
                model.table +
                '\n' +
                model.fields
                    .map((f) => f.name + ' · ' + f.type + (f.references ? ' → ' + f.references : ''))
                    .join('\n');
            prompt.focus();
        })
    );
    ask.disabled = !registry.assistant;
    assistant.append(
        node(
            'p',
            registry.assistant
                ? 'The configured provider receives the task and text you enter. Omit private data.'
                : 'Disabled. Configure STUDIO_ASSISTANT before starting Studio to use a trusted executable.'
        ),
        prompt,
        ask,
        result
    );
}
function extensionPalette(parent, entries, insert) {
    const options = entries.filter((x) => ['theme', 'component'].includes(x.definition.type));
    if (!options.length) return;
    const row = bar(parent);
    const pick = field(
        row,
        'Project extension',
        options[0].id,
        options.map((x) => x.id)
    );
    row.append(button('Use extension', () => insert(options.find((x) => x.id === pick.value).definition)));
}
