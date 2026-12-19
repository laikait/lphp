'use strict';
const $ = (id) => document.getElementById(id);
const key = location.hash.slice(1) || sessionStorage.getItem('studio');
if (key) sessionStorage.setItem('studio', key);
history.replaceState(null, '', '/');
let current = '',
    file = '',
    original = '',
    hash = '',
    commit;
const labels = {
    http: 'HTTP handler',
    command: 'Command',
    contract: 'Contract',
    model: 'Model',
    database: 'Database',
    seeder: 'Seeder',
    templates: 'Templates',
    assets: 'CSS assets',
    lang: 'Language',
};
const examples = {
    http: 'ShowProduct',
    command: 'SyncCommand',
    contract: 'ProductContract',
    model: 'Product',
    template: 'details',
    asset: 'product',
    lang: 'en',
    seeder: 'products',
    migration: 'Migration',
    route: 'Route',
    permission: 'Permission',
    test: 'Test',
};
function node(tag, text = '') {
    const el = document.createElement(tag);
    el.textContent = text;
    return el;
}
function message(text = '', bad = false) {
    studioFeedback(text, bad);
    $('status').textContent = text;
    $('status').classList.toggle('bad', bad);
}
function run(fn) {
    return async (...args) => {
        try {
            await fn(...args);
        } catch (error) {
            if ($('review').open) $('error').textContent = error.message;
            else if ($('preferences').open) {
                const notice = $('settings').querySelector('.configError') || node('p');
                notice.className = 'configError';
                notice.setAttribute('role', 'alert');
                notice.textContent = error.message;
                $('settings').prepend(notice);
            } else message(error.message, true);
        }
    };
}
async function api(action, data = {}, signal) {
    const finish = studioRequest();
    try {
        const res = await fetch('/api', {
            method: 'POST',
            signal,
            headers: { 'Content-Type': 'application/json', 'X-Studio': key || '' },
            body: JSON.stringify({ action, ...data }),
        });
        const result = await res.json();
        if (!res.ok || (action === 'command' && result.error)) throw new Error(result.error);
        return result;
    } finally {
        finish();
    }
}
let project,
    index,
    regeneration = false;
let importedScreen = {};
const tabs = new Map();
window.studioLint = (content) => api('phpDiagnostics', { content });
let splitKey = '';
const companion = node('div');
companion.className = 'companion';
companion.hidden = true;
$('code').after(companion);
const companionTitle = node('button');
const side = node('div');
companion.append(companionTitle, side);
let sideEditor;
function sideChange() {
    const tab = tabs.get(splitKey);
    if (!tab) return;
    tab.state = sideEditor.state;
    try {
        const key = sourceKey(tab.module, tab.file);
        if (tab.original === sideEditor.value) sessionStorage.removeItem(key);
        else sessionStorage.setItem(key, JSON.stringify({ hash: tab.hash, text: sideEditor.value }));
    } catch {
        message('Cannot store a recovery copy.', true);
    }
    paintTabs();
}
function splitSource(key = '') {
    const tab = tabs.get(key);
    splitKey = tab ? key : '';
    companion.hidden = !tab;
    companion.parentElement.classList.toggle('sideBySide', !!tab);
    if (!tab) return;
    companionTitle.textContent = 'Switch to ' + key;
    companionTitle.onclick = run(() => openModule(tab.module, tab.file));
    sideEditor ??= createEditor(side, sideChange);
    sideEditor.open(tab.file, tab.original, tab.state);
}
function toggleSplit() {
    if (splitKey) return splitSource();
    const key = [...tabs.keys()].reverse().find((k) => k !== current + '/' + file);
    if (!key) throw Error('Open a second file to split the editor.');
    splitSource(key);
}

const code = createEditor($('code'), () => {
    $('save').disabled = code.value === original;
    keepDraft();
    paintTabs();
});
function dirty() {
    return !$('editor').hidden && code.value !== original;
}
function cacheTab() {
    if (!$('editor').hidden && current && file)
        tabs.set(current + '/' + file, {
            module: current,
            file,
            hash,
            original,
            state: code.state,
        });
}
window.onbeforeunload = (event) => {
    cacheTab();
    flushBuilderDraft();
    if (failedDrafts.size || [...tabs.values()].some((tab) => tab.state.doc.toString() !== tab.original)) {
        event.preventDefault();
        event.returnValue = true;
    }
};
function paintTabs() {
    cacheTab();
    if (splitKey && !tabs.has(splitKey)) splitSource();
    $('tabs').replaceChildren();
    for (const [key, tab] of tabs) {
        const box = node('div');
        const changed = tab.state.doc.toString() !== tab.original;
        box.classList.toggle('selected', key === current + '/' + file);
        const button = node('button', (changed ? '● ' : '') + tab.module + '/' + tab.file.split('/').pop());
        button.title = key;
        button.onclick = run(() => openModule(tab.module, tab.file));
        const close = node('button', '×');
        close.setAttribute('aria-label', 'Close ' + key);
        close.onclick = run(async () => {
            if (changed && !confirm('Discard unsaved edits to ' + key + '?')) return;
            sessionStorage.removeItem(sourceKey(tab.module, tab.file));
            tabs.delete(key);
            if (key === current + '/' + file) {
                $('editor').hidden = true;
                const next = [...tabs.values()].pop();
                if (next) await openModule(next.module, next.file);
                else await tool('Dashboard');
            } else paintTabs();
        });
        box.append(button, close);
        $('tabs').append(box);
    }
}
function show(id, title, crumb) {
    flushBuilderDraft();
    parkBuilder();
    $('pinBuilder').hidden = id !== 'panel';
    builderKeys = null;
    activeJournal = null;
    helpController?.abort();
    if (id !== 'panel') focusStudio(false);
    for (const section of ['editor', 'builder', 'panel']) $(section).hidden = section !== id;
    $('title').textContent = title;
    studioHeading(id, title, crumb);
    message();
    window.scrollTo(0, 0);
}
function button(text, handler) {
    const b = node('button', text);
    b.onclick = run(handler);
    return b;
}
function primaryButton(text, handler) {
    const control = button(text, handler);
    control.classList.add('primary');
    return control;
}
function dangerButton(text, handler) {
    const control = button(text, handler);
    control.classList.add('danger');
    return control;
}
function field(parent, label, value = '', options = null, type = 'text') {
    const box = node('label', label);
    const input = node(options ? 'select' : 'input');
    if (options) {
        input.setAttribute('aria-label', label);
        for (const option of options) input.add(new Option(option, option));
    } else input.type = type;
    if (type === 'checkbox') {
        input.checked = !!value;
        box.className = 'option';
        box.prepend(input);
    } else {
        input.value = value;
        box.append(input);
    }
    parent.append(box);
    return input;
}
let validationNumber = 0;
function inlineCheck(input, pattern, hint) {
    const notice = node('small');
    notice.id = 'inputHint' + ++validationNumber;
    notice.className = 'inputHint';
    notice.setAttribute('role', 'alert');
    input.setAttribute('aria-describedby', notice.id);
    const label = input.parentElement;
    (label.closest('.bar') || label).after(notice);
    function check(submit = true) {
        const valid = (!submit && !input.value) || pattern.test(input.value.trim());
        notice.textContent = valid ? '' : hint;
        input.setAttribute('aria-invalid', String(!valid));
        if (!valid && submit) input.focus();
        return valid;
    }
    input.addEventListener('input', () => check(false));
    return check;
}
function booleanControl(parent, label, item) {
    const checked = [true, 1, '1'].includes(item.default);
    const input = field(parent, label, checked, null, 'checkbox');
    if (item.widget !== 'checkbox') input.setAttribute('role', 'switch');
    return input;
}
function download(name, blob) {
    const a = node('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
function menu(id, values, selected, handler) {
    if (id === 'modules') return moduleTree(values, selected, handler);
    $(id).replaceChildren(
        ...values.map((value) => {
            const button = node('button', value);
            button.classList.toggle('selected', value === selected);
            button.onclick = run(() => handler(value));
            return button;
        })
    );
}
async function refresh() {
    const result = await api('list');
    project = result;
    if (!$('creation').dataset.recovery) {
        $('creation').dataset.recovery = 'yes';
        recoveryDraft(
            $('creation'),
            'module',
            () => ({ data: draft(), preset: $('preset').value }),
            ({ data, preset }) => {
                blueprint(data);
                $('preset').value = preset;
                $('qualified').checked = !!data.qualified;
                $('copy').value = data.from;
                $('standard').hidden = preset === 'Duplicate';
                $('copyLabel').hidden = preset !== 'Duplicate';
                sync();
            },
            $('builder')
        );
    }
    $('copy').replaceChildren(...result.modules.map((m) => new Option(m, m)));
    menu('modules', result.modules, current, (name) => openModule(name));
    if (!$('parts').children.length) {
        for (const part of result.parts) {
            const label = node('label', labels[part]);
            const check = node('input');
            check.type = 'checkbox';
            check.id = part;
            check.onchange = sync;
            label.prepend(check);
            $('parts').append(label);
        }
        await tool('Dashboard');
    }
}
async function openModule(name, first, line = 0, reload = false) {
    cacheTab();
    const { files } = await api('files', { module: name });
    const target = first || (files.includes('module.php') ? 'module.php' : files[0]);
    if (!target) throw new Error('No editable files.');
    const swap = splitKey === name + '/' + target ? current + '/' + file : '';
    if (swap) splitSource();
    const cached = !reload && tabs.get(name + '/' + target);
    const data = cached || (await api('read', { module: name, file: target }));
    current = name;
    file = target;
    hash = data.hash;
    show('editor', name, 'Modules / Editor');
    $('path').textContent = file;
    const draftKey = sourceKey(name, target);
    let recovered;
    if (!cached && !reload) {
        try {
            recovered = JSON.parse(sessionStorage.getItem(draftKey) || 'null');
            if (recovered && (typeof recovered.text !== 'string' || typeof recovered.hash !== 'string'))
                throw Error('Invalid draft');
        } catch {
            recovered = null;
            message('Unable to read the recovery copy. Opening the saved file.', true);
        }
    }
    refreshSnippets();
    code.open(file, data.content, cached?.state);
    original = cached ? cached.original : code.value;
    if (recovered && recovered.text !== original) {
        if (recovered.hash === hash) {
            if (confirm('Restore unsaved changes to ' + target + '?')) code.value = recovered.text;
        } else {
            // Never apply a draft from a different revision automatically.
            review(
                { [target]: recovered.text },
                { [target]: original },
                () => {
                    code.value = recovered.text;
                    $('review').close();
                    message('Draft loaded in the editor. Review edits before saving.');
                },
                'Load draft into editor'
            );
            $('reviewTitle').textContent = 'File changed on disk · compare browser draft';
        }
    } else if (reload || recovered) keepDraft();
    $('save').disabled = !dirty();
    $('renameModule').hidden = project.ids[name] === 'Shared' || project.reserved.includes(project.ids[name]);
    $('editVisual').hidden = $('regenerate').hidden = !files.includes('builder.json');
    $('validateTwig').hidden = !file.endsWith('.twig');
    $('format').disabled = !file.endsWith('.php') && !file.endsWith('.json');
    menu('files', files, file, (value) => openModule(current, value));
    menu('modules', project.modules, current, (value) => openModule(value));
    paintTabs();
    if (swap && swap !== name + '/' + file) splitSource(swap);
    if (line) code.go(line);
    if (file.startsWith('Database/Migrations/'))
        message('For applied migrations, create a separate migration using + Component.');
    localStorage.setItem('recent', JSON.stringify([name, ...recent().filter((m) => m !== name)].slice(0, 8)));
}
function recent() {
    return JSON.parse(localStorage.getItem('recent') || '[]').filter((m) => project.modules.includes(m));
}
$('reload').onclick = run(() => {
    if (!dirty() || confirm('Discard unsaved edits and reload?')) return openModule(current, file, 0, true);
});
$('format').onclick = run(async () => {
    const before = code.value,
        path = current + '/' + file;
    const text = file.endsWith('.json')
        ? JSON.stringify(JSON.parse(before), null, 4) + '\n'
        : (await api('format', { content: before })).content;
    if (path === current + '/' + file && code.value === before) code.value = text;
});
$('versions').onclick = run(async () => {
    const module = current,
        target = file;
    const { versions } = await api('history', { module, file: target });
    const panel = $('settings');
    panel.replaceChildren(
        node('h2', 'File history'),
        node(
            'p',
            versions.length
                ? 'Choose a backup to load into the editor. Review and save to restore it.'
                : 'No backups for this file.'
        )
    );
    for (const revision of versions)
        panel.append(
            button(revision, async () => {
                const result = await api('history', {
                    module,
                    file: target,
                    revision,
                });
                $('preferences').close();
                code.value = result.content;
            })
        );
    showSettings();
});
$('hover').onclick = run(async () => {
    const point = code.state.selection.main.head,
        line = code.state.doc.lineAt(point);
    const result = await api('hover', {
        module: current,
        file,
        content: code.value,
        line: line.number - 1,
        character: point - line.from,
    });
    $('settings').replaceChildren(
        node('h2', 'PHPActor'),
        node('pre', typeof result.info === 'string' ? result.info : JSON.stringify(result.info, null, 2))
    );
    showSettings();
});
function refreshSnippets() {
    const key = 'studio.snippets.' + project.workspace + '.' + file.split('.').pop();
    window.studioSnippets = JSON.parse(localStorage.getItem(key) || '[]');
    return key;
}
$('editActions').append(
    button('References', symbolLookup),
    button('Split editor', toggleSplit),
    button('Save layout', () => {
        cacheTab();
        localStorage.setItem(
            'studio.layout.' + project.workspace,
            JSON.stringify({
                files: [...tabs.values()].map(({ module, file }) => ({ module, file })),
                current,
                file,
                splitKey,
            })
        );
        message('Saved open paths and split layout.');
    }),
    button('Restore layout', restoreLayout),
    button('Resolve markers', () => resolveMarkers()),
    button('Snippets', () => {
        const key = refreshSnippets(),
            box = $('settings');
        box.replaceChildren(
            node('h2', 'Project snippets'),
            node(
                'p',
                'Stored in this browser for this project and file type. Use Ctrl + Space for PHP or Twig completions.'
            )
        );
        const name = field(box, 'Snippet name');
        const text = node('textarea');
        text.setAttribute('aria-label', 'Snippet source');
        text.rows = 7;
        text.style.width = '100%';
        const range = code.state.selection.main;
        text.value = code.state.sliceDoc(range.from, range.to);
        const list = node('div');
        box.append(text, list);
        function save(items) {
            localStorage.setItem(key, JSON.stringify(items));
            refreshSnippets();
            draw();
        }
        function draw() {
            list.replaceChildren();
            for (const item of window.studioSnippets)
                bar(
                    list,
                    button(item.label, () => {
                        name.value = item.label;
                        text.value = item.apply;
                    }),
                    button('Remove snippet', () => save(window.studioSnippets.filter((s) => s !== item)))
                );
        }
        draw();
        const upload = node('input');
        upload.type = 'file';
        upload.accept = '.json';
        upload.setAttribute('aria-label', 'Import snippets');
        upload.onchange = run(async () => {
            const file = upload.files[0];
            if (!file || file.size > 500000) throw Error('Choose a snippet bundle under 500 KB.');
            const data = JSON.parse(await file.text());
            if (
                !Array.isArray(data) ||
                data.length > 100 ||
                data.some(
                    (s) =>
                        !s ||
                        typeof s.label !== 'string' ||
                        !/^[a-zA-Z]\w{0,49}$/.test(s.label) ||
                        typeof s.apply !== 'string' ||
                        !s.apply.trim() ||
                        s.apply.length > 12000
                )
            )
                throw Error('Invalid snippet bundle.');
            const all = new Map(window.studioSnippets.map((s) => [s.label, s]));
            for (const { label, apply } of data)
                if (!all.has(label)) all.set(label, { label, apply, type: 'text' });
            save([...all.values()]);
        });
        bar(
            box,
            upload,
            button('Export snippets', () => downloadData('snippets.json', window.studioSnippets))
        );
        showSettings(
            button('Save snippet', () => {
                const label = name.value.trim();
                if (
                    !/^[a-zA-Z][a-zA-Z0-9_]{0,49}$/.test(label) ||
                    !text.value.trim() ||
                    text.value.length > 12000
                )
                    throw Error('Use a short identifier and 1–12000 characters of source.');
                save([
                    ...window.studioSnippets.filter((s) => s.label !== label),
                    { label, apply: text.value, type: 'text' },
                ]);
            }),
            button('Insert at cursor', () => {
                $('preferences').close();
                code.insert(text.value);
            })
        );
    })
);
async function restoreLayout() {
    const saved = JSON.parse(localStorage.getItem('studio.layout.' + project.workspace) || 'null');
    if (!saved) throw Error('Save a layout first.');
    await updateIndex();
    for (const item of [...saved.files, saved]) {
        const owner = item.module || item.current;
        if (index.catalog[owner]?.files.includes(item.file)) await openModule(owner, item.file);
    }
    if (saved.splitKey !== current + '/' + file) splitSource(saved.splitKey);
}
async function symbolLookup() {
    const symbol = code.word().replace(/^\$/, '');
    if (!file.endsWith('.php') || !symbol) return tool('Search', symbol);
    const module = current,
        path = file;
    const { matches } = await api('symbolReferences', { module, symbol });
    const box = $('settings');
    box.replaceChildren(
        node('h2', 'PHP references · ' + symbol),
        node(
            'p',
            'Matching identifiers on disk across modules. Comments and strings are excluded. Up to 500 matching lines.'
        )
    );
    const row = bar(box);
    const kind = field(row, 'Rename symbol type', 'method', ['method', 'property', 'class']);
    const replacement = field(row, 'Replacement identifier');
    const projectWide = field(
        box,
        'Update PHP references in all discovered modules',
        false,
        null,
        'checkbox'
    );
    kind.onchange = () => {
        projectWide.parentElement.hidden = kind.value !== 'class';
        if (kind.value !== 'class') projectWide.checked = false;
    };
    kind.onchange();
    box.append(
        node(
            'p',
            'Rename a class in its own file or a direct private instance member. Review aliases, string callbacks, dynamic usage and references outside modules separately.'
        )
    );
    row.append(
        button('Preview rename', async () => {
            $('preferences').close();
            const target =
                kind.value === 'class'
                    ? path.slice(0, -(symbol.length + 4)) + replacement.value + '.php'
                    : path;
            await generate(
                {
                    module: projectWide.checked ? '@modules' : module,
                    file: projectWide.checked ? module + '/' + path : path,
                    kind: 'renameSymbol',
                    symbol,
                    symbolKind: kind.value,
                    replacement: replacement.value,
                },
                () => openModule(module, target, 0, true)
            );
        })
    );
    grid(
        box,
        matches.map((m) => ({
            location: button(m.owner + '/' + m.file + ' #' + m.line, () => {
                $('preferences').close();
                return openModule(m.owner, m.file, m.line);
            }),
            source: m.source,
        }))
    );
    showSettings();
}
$('definition').onclick = run(async () => {
    const word = code.word();
    await updateIndex();
    const exact = index.symbols.filter((s) => s.name.toLowerCase() === word.toLowerCase());
    if (exact.length === 1) return openModule(exact[0].module, exact[0].file, exact[0].line);
    return palette('symbols', word);
});
document.addEventListener(
    'keydown',
    run(async (e) => {
        if ($('editor').hidden || document.querySelector('dialog[open]')) return;
        if (e.key === 'F12') {
            e.preventDefault();
            e.stopImmediatePropagation();
            if (side.contains(e.target)) {
                const other = tabs.get(splitKey);
                await openModule(other.module, other.file);
            }
            return e.shiftKey ? symbolLookup() : $('definition').click();
        }
        if ((e.ctrlKey || e.metaKey) && e.code === 'Backslash') {
            e.preventDefault();
            toggleSplit();
        }
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's' && side.contains(e.target)) {
            e.preventDefault();
            e.stopImmediatePropagation();
            const other = tabs.get(splitKey);
            await openModule(other.module, other.file);
            if (dirty()) $('save').click();
        }
    }),
    true
);
function showSettings(...actions) {
    $('done').classList.toggle('primary', !actions.some((action) => action.matches?.('.primary, .danger')));
    $('settingsActions').replaceChildren(...actions, $('done'));
    $('preferences').showModal();
}
$('done').onclick = () => $('preferences').close();
$('preferences').addEventListener('close', () => {
    if ($('preferences').open) return;
    for (const input of $('settings').querySelectorAll('input[type="password"]')) input.value = '';
    $('settingsActions').replaceChildren($('done'));
});
const defaultEngine = () => (localStorage.getItem('studio.engine') === 'php' ? 'php' : 'twig');
function engineField(parent, label, engine = defaultEngine()) {
    const input = field(parent, label, engine, ['twig', 'php']);
    input.options[0].textContent = 'Twig';
    input.options[1].textContent = 'PHP';
    return input;
}
$('studioSettings').onclick = () => {
    const box = $('settings');
    box.replaceChildren(
        node('h2', 'Studio settings'),
        node('p', 'Applies to new views and forms in this browser. Saved designs keep their current engine.')
    );
    const engine = engineField(box, 'Default template engine');
    const accent = field(box, 'Studio accent', localStorage.getItem('studio.accent') || 'Indigo', [
        'Indigo',
        'Ocean',
        'Forest',
        'Plum',
    ]);
    const density = field(box, 'Interface density', localStorage.getItem('studio.density') || 'Comfortable', [
        'Comfortable',
        'Compact',
    ]);
    showSettings(
        primaryButton('Save settings', () => {
            localStorage.setItem('studio.engine', engine.value);
            localStorage.setItem('studio.accent', accent.value);
            localStorage.setItem('studio.density', density.value);
            studioAppearance();
            $('preferences').close();
            message('Studio preferences saved.');
        })
    );
};
$('validateTwig').onclick = run(async () => {
    const path = file,
        content = code.value;
    await api('validateTwig', { file: path, content });
    if (file === path && code.value === content) message('Twig syntax is valid · ' + path);
});
function build(create) {
    wizardStage = '';
    $('modulePlan').open = false;
    importedScreen = {};
    $('templateEngine').value = defaultEngine();
    cacheTab();
    regeneration = false;
    if (create) current = '';
    show('builder', create ? 'Create a module' : current, create ? 'Modules / New' : 'Modules / Component');
    $('creation').hidden = !create;
    $('component').hidden = create;
    $('module').value =
        $('name').value =
        $('table').value =
        $('pivot').value =
        $('slug').value =
        $('composite').value =
            '';
    for (const id of ['crud', 'soft', 'unique', 'apiOnly', 'existing', 'generateTest', 'alter'])
        $(id).checked = false;
    $('qualified').checked = false;
    $('operation').value = 'add';
    for (const key of ['oldColumn', 'target', 'additional', 'confirmDrop']) $(key).value = '';
    $('version').value = '0.1.0';
    $('description').value = $('requires').value = '';
    $('formMode').value = 'sections';
    $('grantRole').value = '';
    $('split').checked = $('sample').checked = false;
    $('table').disabled = false;
    $('timestamps').checked = true;
    $('layout').replaceChildren();
    $('fields').replaceChildren();
    addField({ name: 'name' });
    $('preset').value = 'Standard';
    $('blue').value = '';
    $('standard').hidden = false;
    $('copyLabel').hidden = $('blueLabel').hidden = true;
    if (create) preset();
    else sync();
}
function preset() {
    importedScreen = {};
    const value = $('preset').value;
    if (value.startsWith('saved:')) return useModuleTemplate(value);
    $('table').value = '';
    $('module').value = '';
    $('sample').checked = $('existing').checked = false;
    $('fields').replaceChildren();
    addField({ name: 'name' });
    const crud = ['CRUD', 'Catalog template', 'Task template', 'REST API'].includes(value);
    $('crud').checked = crud;
    $('apiOnly').checked = value === 'REST API';
    $('copyLabel').hidden = value !== 'Duplicate';
    $('blueLabel').hidden = value !== 'Blueprint';
    $('standard').hidden = value === 'Duplicate';
    for (const input of $('parts').querySelectorAll('input'))
        input.checked =
            value === 'Standard'
                ? ['http', 'templates'].includes(input.id)
                : crud && ['http', 'model', 'database', 'templates'].includes(input.id);
    if (value.endsWith('template')) {
        const catalog = value === 'Catalog template';
        $('module').value = catalog ? 'Product' : 'Task';
        $('table').value = catalog ? 'products' : 'tasks';
        $('fields').replaceChildren();
        addField({ name: 'name', search: true });
        if (catalog) addField({ name: 'price', type: 'decimal', size: 12, scale: 2 });
        addField({
            name: 'status',
            widget: 'select',
            choices: catalog ? 'active,archived' : 'pending,done',
            filter: true,
        });
    }
    sync();
}
function blueprint(data, edit = false) {
    data = builderSchema(data);
    if (!data.fields?.length) throw new Error('Choose a CRUD blueprint with fields.');
    build(!edit);
    regeneration = edit;
    importedScreen = { methods: data.methods, readerRole: data.readerRole, screen: data.screen };
    $('templateEngine').value = data.engine || 'php';
    $('module').value = data.module || '';
    $('crud').checked = edit || data.crud !== false;
    for (const id of ['table', 'pivot', 'slug', 'composite']) $(id).value = data[id] || '';
    for (const id of ['timestamps', 'apiOnly', 'existing', 'soft', 'unique']) $(id).checked = !!data[id];
    $('generateTest').checked = !!data.test;
    $('version').value = data.version || '0.1.0';
    $('description').value = data.description || '';
    $('requires').value = data.requires || '';
    if (edit) $('blue').value = '';
    $('formMode').value = data.layout || 'sections';
    $('grantRole').value = data.role || '';
    $('split').checked = !!data.split;
    $('sample').checked = !!data.sample;
    for (const input of $('parts').querySelectorAll('input'))
        input.checked = (data.parts || []).includes(input.id);
    $('fields').replaceChildren();
    for (const item of data.fields) addField(item, edit);
    if (edit) {
        $('component').hidden = true;
        $('table').disabled = true;
        $('title').textContent = 'Edit ' + current;
        studioHeading('builder', 'Edit ' + current, 'Modules / Regenerate');
    }
    sync();
}
$('regenerate').onclick = run(async () =>
    blueprint(JSON.parse((await api('read', { module: current, file: 'builder.json' })).content), true)
);
$('preset').onchange = preset;
$('blue').onchange = run(async () => blueprint(JSON.parse(await $('blue').files[0].text())));
let registration = {},
    editingRoute = '';
function sync() {
    const create = !current,
        crud = create && $('crud').checked;
    const kind = $('kind').value;
    groupHint();
    $('simulateMigration').hidden = regeneration || !(crud || (!create && kind === 'migration'));
    $('schema').hidden = !(crud || regeneration || (!create && kind === 'migration'));
    $('savePreset').hidden = (!create && !regeneration) || $('preset').value === 'Duplicate';
    $('moduleGuideBar').hidden = !create;
    $('crudOptions').hidden = $('access').hidden = !crud;
    $('change').hidden = create || regeneration;
    const alter = !$('change').hidden && $('alter').checked;
    const op = alter ? $('operation').value : 'add';
    $('alterOptions').hidden = !alter;
    $('oldColumn').parentElement.hidden = op === 'add';
    $('target').parentElement.hidden = op !== 'rename';
    $('additional').parentElement.hidden = ['add', 'drop', 'rename'].includes(op);
    $('confirmDrop').parentElement.hidden = op !== 'drop';
    $('fields').closest('.scroll').hidden = $('addField').hidden = op !== 'add';
    $('dates').hidden = $('extras').hidden = $('alter').checked || regeneration;
    $('pivotLabel').hidden = !crud;
    $('viewForm').hidden = $('saveBlue').hidden = !(crud || regeneration);
    $('item').hidden = ['migration', 'permission', 'test'].includes(kind);
    $('name').placeholder = kind === 'route' ? 'products.show' : examples[kind];
    $('hint').textContent = ['http', 'command'].includes(kind)
        ? 'Register in module.php after creation, or choose Route to create a handler with registration.'
        : '';
    if (crud && $('sample').checked) $('seeder').checked = true;
    $('seeder').disabled = crud && $('sample').checked;
    for (const part of ['database', 'http', 'templates']) {
        $(part).disabled = crud || (part === 'database' && $('seeder').checked);
        if ($(part).disabled) $(part).checked = !(part === 'templates' && $('apiOnly').checked);
    }
    $('engineRow').hidden =
        regeneration ||
        (create ? !$('templates').checked || $('preset').value === 'Duplicate' : kind !== 'template');
    $('schemaHint').textContent =
        op === 'drop'
            ? 'Back up your database first. This migration permanently deletes column data and has no rollback.'
            : op !== 'add'
              ? 'Review the generated migration and rollback before applying. Update dependent code separately.'
              : regeneration
                ? 'Drag to reorder fields. New columns need a default or Null. Existing schema changes need a separate migration.'
                : $('alter').checked
                  ? 'Rollback drops the new columns and their data.'
                  : 'Includes id. For a relationship use bigInteger and enter a table name in References. A unique reference is one-to-one.';
    for (const row of $('fields').children) row.update();
    const box = $('registration');
    box.replaceChildren();
    registration = {};
    editingRoute = '';
    if (!create && !regeneration && kind === 'route') {
        registration.method = field(box, 'Method', 'GET', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);
        registration.prefix = field(box, 'Group prefix (optional)');
        registration.path = field(box, 'Path', '/products/{id}');
        registration.handler = field(box, 'HTTP handler', 'ShowProduct');
        registration.rate = field(box, 'Rate limit', '60/1m');
        registration.auth = field(box, 'Require login', true, null, 'checkbox');
        registration.openapi = field(box, 'Publish in OpenAPI', true, null, 'checkbox');
        registration.permission = field(box, 'Existing permission');
        routePipeline(box, registration);
    } else if (!create && !regeneration && kind === 'permission') {
        registration.permission = field(box, 'Capability', 'products.manage');
        registration.description = field(box, 'Description');
        registration.role = field(box, 'New role (optional)');
        registration.declare = field(box, 'Declare capability', true, null, 'checkbox');
    }
    paintWizard();
}
let dragging;
function addField(data = {}, locked = false) {
    const row = node('tr');
    row.draggable = true;
    row.ondragstart = () => (dragging = row);
    row.ondragover = (e) => e.preventDefault();
    row.ondrop = (e) => {
        e.preventDefault();
        if (dragging && dragging !== row)
            row.parentNode.insertBefore(dragging, dragging.rowIndex < row.rowIndex ? row.nextSibling : row);
    };
    row.ondragend = () => (dragging = null);
    function cell(title, value, options, type = 'text') {
        const input = node(options ? 'select' : 'input');
        if (options) for (const option of options) input.add(new Option(option || 'None', option));
        else input.type = type;
        if (type === 'checkbox') input.checked = !!value;
        else input.value = value;
        input.setAttribute('aria-label', title);
        row.insertCell().append(input);
        return input;
    }
    const column = cell('Column', data.name || '');
    const type = cell('Type', data.type || 'string', [
        'string',
        'text',
        'integer',
        'bigInteger',
        'boolean',
        'decimal',
        'date',
        'dateTime',
    ]);
    const size = cell('Size', data.size ?? 255, null, 'number'),
        scale = cell('Scale', data.scale ?? 2, null, 'number');
    const nullable = cell(
        'Nullable',
        data.nullable ?? (regeneration || $('alter').checked),
        null,
        'checkbox'
    );
    const index = cell('Index', data.index || '', ['', 'index', 'unique']);
    const ref = cell('Referenced table', data.references || '');
    const def = cell('Default', data.default ?? '');
    const settings = { ...data };
    const editField = button('Edit', () => {
        const box = $('settings');
        box.replaceChildren(node('h2', 'Form and listing · ' + column.value));
        const values = {};
        values.label = field(box, 'Label', settings.label || '');
        values.widget = field(box, 'Control', settings.widget || '', [
            '',
            'text',
            'number',
            'email',
            'url',
            'date',
            'datetime-local',
            'textarea',
            'select',
            'radio',
            'toggle',
            'checkbox',
            'rich',
            'repeat',
            'file',
            'image',
            'custom',
        ]);
        values.choices = field(box, 'Choices separated by commas', settings.choices || '');
        values.section = field(box, 'Section', settings.section || 'General');
        values.condition = field(
            box,
            'Show when a field matches (e.g. status=active)',
            settings.condition || ''
        );
        box.append(node('h3', 'Validation'));
        values.required = field(
            box,
            'Require a value even when nullable',
            settings.required ?? false,
            null,
            'checkbox'
        );
        if (['string', 'text', 'integer', 'bigInteger', 'decimal'].includes(type.value)) {
            const text = ['string', 'text'].includes(type.value);
            if (text)
                values.format = field(box, 'Format', settings.format || '', [
                    '',
                    'email',
                    'url',
                    'alpha',
                    'slug',
                ]);
            for (const key of ['minimum', 'maximum'])
                values[key] = field(
                    box,
                    (key === 'minimum' ? 'Minimum' : 'Maximum') + (text ? ' length' : ' value'),
                    settings[key] ?? '',
                    null,
                    'number'
                );
        }
        for (const k of ['list', 'editable', 'search', 'filter'])
            values[k] = field(box, k, settings[k] ?? ['list', 'editable'].includes(k), null, 'checkbox');
        $('preferences').onclose = () => {
            for (const [key, input] of Object.entries(values))
                settings[key] = input.type === 'checkbox' ? input.checked : input.value;
            $('preferences').onclose = null;
        };
        showSettings();
    });
    editField.disabled = !!current && !regeneration;
    row.insertCell().append(editField);
    const remove = button('×', () => row.remove());
    remove.disabled = locked;
    remove.setAttribute('aria-label', 'Remove column');
    row.insertCell().append(remove);
    row.update = () => {
        for (const input of [column, type, nullable, index]) input.disabled = locked;
        size.disabled = locked || !['string', 'decimal'].includes(type.value);
        scale.disabled = locked || type.value !== 'decimal';
        ref.disabled = locked || type.value !== 'bigInteger' || $('alter').checked || regeneration;
        def.disabled = locked || type.value === 'text';
    };
    type.onchange = () => {
        for (const key of ['format', 'minimum', 'maximum']) delete settings[key];
        size.value = type.value === 'decimal' ? 10 : 255;
        row.update();
    };
    row.values = () =>
        locked
            ? { ...settings }
            : {
                  ...settings,
                  name: column.value.trim(),
                  type: type.value,
                  size: size.value,
                  scale: scale.value,
                  nullable: nullable.checked,
                  index: index.value,
                  references: ref.disabled ? '' : ref.value.trim(),
                  default: def.disabled ? '' : def.value,
              };
    row.update();
    $('fields').append(row);
}
function draft() {
    const values = {};
    for (const [key, el] of Object.entries(registration))
        values[key] = el.type === 'checkbox' ? el.checked : el.value.trim();
    return {
        ...(!regeneration && !current && $('crud').checked ? importedScreen : {}),
        module: current || $('module').value.trim(),
        qualified: !current && !$('group').hidden && $('qualified').checked,
        kind: regeneration
            ? 'regenerate'
            : current
              ? $('kind').value
              : $('preset').value === 'Duplicate'
                ? 'duplicate'
                : 'module',
        original: editingRoute,
        version: $('version').value.trim(),
        description: $('description').value.trim(),
        requires: $('requires').value.trim(),
        name: $('name').value.trim(),
        parts: [...$('parts').querySelectorAll(':checked')].map((el) => el.id),
        from: $('copy').value,
        crud: !current && $('crud').checked,
        table: $('table').value.trim(),
        alter: $('alter').checked,
        operation: $('operation').value,
        column: $('oldColumn').value.trim(),
        target: $('target').value.trim(),
        additional: $('additional').value.trim(),
        confirmDrop: $('confirmDrop').value,
        timestamps: $('timestamps').checked,
        fields: [...$('fields').children].map((row) => row.values()),
        engine: $('templateEngine').value,
        apiOnly: $('apiOnly').checked,
        existing: $('existing').checked,
        soft: $('soft').checked,
        slug: $('slug').value.trim(),
        layout: $('formMode').value,
        split: $('split').checked,
        role: $('grantRole').value.trim(),
        sample: $('sample').checked,
        composite: $('composite').value,
        unique: $('unique').checked,
        pivot: $('pivot').value.trim(),
        test: $('generateTest').checked,
        ...values,
    };
}
$('viewForm').onclick = () => {
    const layout = $('layout');
    layout.replaceChildren(node('h2', 'Form preview'));
    for (const item of draft().fields) {
        const label = item.label || item.name;
        if (item.editable === false) layout.append(node('p', label + ' · read-only'));
        else if (item.type === 'boolean' || ['toggle', 'checkbox'].includes(item.widget))
            booleanControl(layout, label, item);
        else if (['textarea', 'rich'].includes(item.widget) || item.type === 'text')
            layout.append(node('label', label), node('textarea'));
        else field(layout, label, item.default || '', item.choices?.split(','), item.widget || 'text');
    }
};
$('saveBlue').onclick = () =>
    download('builder.json', new Blob([JSON.stringify(builderSchema(draft()), null, 2)]));
let merges = [];
$('review').onclose = () => {
    for (const m of merges) m.destroy();
    merges = [];
};
function review(files, before, apply, label = 'Apply changes') {
    const counts = { create: 0, update: 0, delete: 0 };
    for (const [path, content] of Object.entries(files))
        counts[content === null ? 'delete' : before[path] == null ? 'create' : 'update']++;
    $('reviewTitle').textContent = 'Review changes · ' + Object.keys(files).length;
    $('reviewSummary')?.remove();
    const summary = node('div');
    summary.id = 'reviewSummary';
    for (const [action, total] of Object.entries(counts))
        if (total) summary.append(node('span', total + ' ' + action));
    $('diff').before(summary);
    $('apply').textContent = label;
    $('error').textContent = '';
    $('diff').replaceChildren();
    for (const [path, content] of Object.entries(files)) {
        const details = node('details'),
            old = before[path];
        details.open = !$('diff').children.length;
        details.append(
            node('summary', (content === null ? 'Delete · ' : old == null ? 'Create · ' : 'Update · ') + path)
        );
        $('diff').append(details);
        if (path === 'module.qualified' && content === '')
            details.append(node('p', 'This marker makes the full group path part of the runtime ID.'));
        else if (old == null || content === null) details.append(node('pre', content ?? old));
        else {
            const container = node('div');
            details.append(container);
            details.ontoggle = () => {
                if (details.open && !container.children.length)
                    merges.push(compareCode(container, path, old, content));
            };
        }
    }
    commit = apply;
    $('review').showModal();
}
async function generate(data, afterApply) {
    cacheTab();
    const { files, before, stamp, apply, uuid } = await api('generate', data);
    for (const path in files) {
        const tab = tabs.get(data.module === '@modules' ? path : data.module + '/' + path);
        if (tab && tab.original !== tab.state.doc.toString())
            throw new Error('Save or close your edited tab first · ' + path);
    }
    review(
        files,
        before,
        async () => {
            const result = await api('generate', {
                ...data,
                stamp,
                apply,
                uuid,
            });
            if (data.merge && $('preferences').classList.contains('mergeTemplate')) $('preferences').close();
            $('review').close();
            $('editor').hidden = true;
            for (const path in files)
                tabs.delete(data.module === '@modules' ? path : data.module + '/' + path);
            await refresh();
            if (afterApply) return afterApply(result);
            if (data.module === '@templates') {
                await tool('Templates', { view: data.name });
                message('Applied project templates change ' + result.revision + '. Restore from Backups.');
                return;
            }
            if (!project.modules.includes(data.module)) {
                await tool('Dashboard');
                return;
            }
            await openModule(
                data.module,
                data.kind === 'design'
                    ? 'Templates/' + data.name + '.' + (data.engine || 'php')
                    : files['module.php']
                      ? 'module.php'
                      : Object.keys(files).find((p) => files[p] !== null)
            );
            let note = 'Applied ' + result.created.length + ' file(s). Change ' + result.revision + '.';
            if (data.module.includes('/'))
                note += ' ID ' + project.ids[data.module] + '. Check modules.paths in config/modules.php.';
            if (['http', 'command'].includes(data.kind)) note += ' Register it in module.php.';
            if (data.crud)
                note +=
                    ' Grant ' +
                    data.table +
                    (data.split ? '.view, .create, .update and .delete' : '.manage') +
                    ' for /' +
                    (data.slug || data.table.replaceAll('_', '-')) +
                    '.';
            if (result.created.some((p) => p.startsWith('Database/Migrations/')))
                note += ' Check pending migrations before running them.';
            message(note);
            if (!['module', 'install', 'duplicate', 'undo'].includes(data.kind)) {
                localStorage.setItem(
                    'lastChange',
                    JSON.stringify({
                        module: data.module,
                        revision: result.revision,
                    })
                );
                $('status').append(
                    ' ',
                    button('Review undo', () =>
                        generate({
                            kind: 'undo',
                            module: data.module,
                            revision: result.revision,
                        })
                    )
                );
            }
        },
        ['upgrade', 'install'].includes(data.kind) ? 'Trust and install PHP source' : 'Apply changes'
    );
}
$('simulateMigration').onclick = run(async () => {
    const input = draft(),
        box = $('settings');
    if (input.kind === 'module') input.alter = false;
    box.replaceChildren(
        node('h2', 'Migration SQL'),
        node(
            'p',
            'Dialect preview only. No connection, schema checks or SQL execution. Confirm quoting and server support with Pending SQL before migrating.'
        )
    );
    const dialect = field(box, 'Database dialect', 'sqlite', ['sqlite', 'mysql', 'pgsql', 'sqlsrv']);
    const output = node('div');
    box.append(output);
    let revision = 0;
    const render = async () => {
        const id = ++revision;
        output.replaceChildren(node('p', 'Compiling…'));
        try {
            const data = await api('simulateMigration', { ...input, driver: dialect.value });
            if (id !== revision) return;
            output.replaceChildren();
            for (const key of ['up', 'down'])
                output.append(
                    node('h3', key === 'up' ? 'Apply' : 'Rollback'),
                    node('pre', data[key].join(';\n') || 'No rollback. Data loss is permanent.')
                );
        } catch (e) {
            if (id === revision) output.replaceChildren(node('p', e.message));
        }
    };
    dialect.onchange = render;
    showSettings();
    await render();
});
$('preview').onclick = run(() => {
    if (!current && !validateModule(true)) return;
    return generate(draft());
});
$('save').onclick = run(async () => {
    if (!(await resolveSource())) return;
    const content = code.value;
    review(
        { [file]: content },
        { [file]: original },
        async () => {
            const result = await api('save', {
                module: current,
                file,
                content,
                hash,
            });
            hash = result.hash;
            original = content;
            keepDraft();
            $('save').disabled = true;
            paintTabs();
            $('review').close();
            message('Saved. Backup in ' + result.backup);
        },
        'Save with backup'
    );
});
$('apply').onclick = run(async () => {
    $('apply').disabled = true;
    $('cancel').disabled = true;
    try {
        await commit();
    } finally {
        $('apply').disabled = false;
        $('cancel').disabled = false;
    }
});
$('review').oncancel = (e) => {
    if ($('apply').disabled) e.preventDefault();
};
$('cancel').onclick = () => $('review').close();
$('properties').onclick = run(async () => {
    const module = current;
    const { properties, digest } = await api('properties', { module });
    const box = $('settings');
    box.replaceChildren(
        node('h2', 'Module details · ' + module),
        node('p', 'Runtime ID · ' + project.ids[module]),
        ...(project.identities[module]
            ? [
                  node('p', 'UUID · ' + project.identities[module].uuid),
                  node('p', 'Previous IDs · ' + (project.identities[module].aliases.join(', ') || 'None')),
              ]
            : []),
        node(
            'p',
            'Only literal declarations in module.php are editable here. Edit computed values in the source editor.'
        )
    );
    const actions = [];
    const target = module.replaceAll('/', '_');
    if (
        module.includes('/') &&
        project.ids[module] !== target &&
        Object.values(project.ids).filter((id) => id === project.ids[module]).length > 1 &&
        !index.catalog[module]?.files.includes('builder.json')
    ) {
        box.append(
            node(
                'p',
                'Duplicate module ID. Only qualify the new handwritten module. Existing dependencies, templates, configuration and migration history will not be rewritten.'
            )
        );
        actions.push(
            button('Review ID change to ' + target, async () => {
                $('preferences').close();
                await generate({ module, kind: 'qualify', target });
            })
        );
    }
    const inputs = Object.entries(properties).map(([key, value]) => [key, field(box, key, value)]);
    if (inputs.length)
        actions.push(
            primaryButton('Review changes', async () => {
                const values = Object.fromEntries(inputs.map(([key, input]) => [key, input.value]));
                $('preferences').close();
                await generate({ module, kind: 'properties', values, digest });
            })
        );
    showSettings(...actions);
});
$('new').onclick = () => build(true);
$('add').onclick = () => build(false);
$('back').onclick = run(() => openModule(current, file));
$('addField').onclick = () => addField();
for (const kind of Object.keys(examples))
    $('kind').add(new Option(labels[kind] || kind[0].toUpperCase() + kind.slice(1), kind));
function groupHint() {
    const path = $('module').value.trim();
    $('group').hidden = !path.includes('/');
    if ($('group').hidden) return;
    const parts = path.split('/');
    const leaf = parts.pop();
    const used = [...Object.values(project.ids), ...project.reserved].map((id) => id.toLowerCase());
    const duplicate = used.includes(leaf.toLowerCase());
    const check = $('qualified');
    if (duplicate) check.checked = true;
    check.disabled = duplicate;
    const id = check.checked ? path.replaceAll('/', '_') : leaf;
    $('groupHint').textContent = used.includes(id.toLowerCase())
        ? 'ID ' + id + ' is already in use. Choose a different path.'
        : 'Module ID ' +
          id +
          '. ' +
          (duplicate ? 'This name is already taken, so the group is required. ' : '') +
          'Include modules/' +
          parts.join('/') +
          ' or modules/** in modules.paths in config/modules.php.';
}
$('module').oninput = $('qualified').onchange = groupHint;
$('sample').onchange =
    $('kind').onchange =
    $('crud').onchange =
    $('apiOnly').onchange =
    $('operation').onchange =
    $('alter').onchange =
        sync;

$('startVisual').onclick = run(() => tool('Visual builder'));
$('editVisual').onclick = run(() => tool('Visual builder', current));
$('designView').onclick = run(() =>
    tool('Templates', {
        module: current,
        view: file.replace(/^Templates\//, '').replace(/\.(php|twig|studio\.json)$/, ''),
    })
);
$('savePreset').onclick = run(() => moduleTemplate());
$('renameModule').onclick = run(() => renameDialog(current, current));
function renameDialog(module, path, previousId) {
    cacheTab();
    if ([...tabs.values()].some((tab) => tab.state.doc.toString() !== tab.original))
        throw new Error('Save or close edited tabs before moving modules.');
    const old = project.ids[module],
        identity = project.identities[module],
        box = $('settings');
    box.replaceChildren(
        node('h2', 'Rename / Move · ' + module),
        node('p', identity ? 'UUID ' + identity.uuid : 'A UUID will be assigned on the first rename.')
    );
    const destination = field(box, 'Module path under modules/', path);
    const validDestination = inlineCheck(
        destination,
        /^[A-Z][A-Za-z0-9_]*(\/[A-Z][A-Za-z0-9_]*)*$/,
        'Start each folder with a capital letter, for example Billing/Invoice.'
    );
    const newId = field(box, 'Runtime ID', previousId || old);
    box.append(
        node(
            'p',
            'Changing the folder moves the PHP namespace. Changing the ID preserves its old value as an alias. Routes, table names and display labels stay unchanged.'
        ),
        node(
            'p',
            'Use a development checkout with no other writers. Preview boots the application and reads the default migration table.'
        )
    );
    const preview = primaryButton('Preview rename', async () => {
        if (!validDestination()) return;
        const request = {
            module,
            destination: destination.value.trim(),
            newId: newId.value.trim(),
        };
        $('preferences').close();
        const plan = await api('rename', request);
        let confirmId;
        review(
            plan.files,
            plan.before,
            async () => {
                if (confirmId.value !== request.newId) throw new Error('Type the new runtime ID to confirm.');
                const result = await api('rename', {
                    ...request,
                    uuid: plan.uuid,
                    apply: plan.apply,
                    confirm: confirmId.value,
                });
                $('review').close();
                $('editor').hidden = true;
                tabs.clear();
                current = '';
                sessionStorage.removeItem('lastChange');
                await refresh();
                await updateIndex();
                await openModule(request.destination, 'module.php', 0, true);
                message('Verified ' + result.id + ' · Backup in ' + result.backup);
            },
            'Apply rename'
        );
        const summary = node('section');
        summary.append(
            node('h3', plan.source + ' → ' + plan.target),
            node('p', old + ' → ' + request.newId + ' · UUID ' + plan.uuid),
            node(
                'p',
                'Backup includes changed sources and affected migration rows. Studio invalidates configuration, module and template caches, then checks application boot and module activation.'
            )
        );
        const rows = plan.state.rows;
        summary.append(
            node(
                'p',
                rows.length +
                    ' migration record(s) to update on ' +
                    (plan.state.connection || 'no configured database') +
                    '. No migrations will run.'
            )
        );
        if (rows.length)
            summary.append(
                node('pre', rows.map((row) => row.before.migration + ' → ' + row.after).join('\n'))
            );
        if (plan.warnings.length) {
            const details = node('details');
            details.append(
                node('summary', 'Review remaining text matches · ' + plan.warnings.length),
                node('pre', plan.warnings.join('\n'))
            );
            summary.append(details);
        }
        summary.append(
            node(
                'p',
                'Check dynamic references and any code outside the scanned folders manually. File paths below refer to their original location.'
            )
        );
        confirmId = field(summary, 'Type ' + request.newId + ' to confirm');
        $('diff').prepend(summary);
        $('review').scrollTop = 0;
    });
    showSettings(preview);
}

let wizardStage = '';
function validateModule(required = false) {
    const path = $('module').value.trim();
    const id =
        path.includes('/') && $('qualified').checked ? path.replaceAll('/', '_') : path.split('/').pop();
    const invalid = path.split('/').some((part) => !/^[A-Z][A-Za-z0-9_]*$/.test(part));
    const used = [...Object.values(project.ids), ...project.reserved].some(
        (name) => name.toLowerCase() === id.toLowerCase()
    );
    const error =
        !path && !required
            ? ''
            : invalid
              ? 'Start each folder name with a capital letter, for example Billing/Invoice.'
              : used
                ? 'The module ID ' + id + ' is already in use.'
                : '';
    $('moduleError').textContent = error;
    $('module').setAttribute('aria-invalid', String(!!error));
    $('module').setAttribute('aria-describedby', 'moduleError');
    if (required && error) {
        if (wizardStage && wizardStage !== 'identity') {
            paintWizard('identity');
            return validateModule(true);
        }
        $('module').focus();
    }
    return !error;
}
function modulePlan() {
    if (current || !$('modulePlan').open) return;
    const plan = $('planBody');
    const data = draft();
    plan.replaceChildren(node('h3', data.module ? 'modules/' + data.module : 'Choose a module name'));
    if (data.kind === 'duplicate') {
        plan.append(node('p', 'Copy from ' + (data.from || 'an existing module')));
        return;
    }
    const chips = node('div');
    chips.className = 'planChips';
    for (const part of ['module.php', ...data.parts.map((key) => labels[key] || key)])
        chips.append(node('span', part));
    if ($('generateTest').checked) chips.append(node('span', 'Boot test'));
    if (data.parts.includes('templates')) chips.append(node('span', data.engine));
    plan.append(chips);
    function link(from, role, to) {
        const edge = node('div');
        edge.className = 'planEdge';
        edge.append(node('strong', from), node('small', role + ' →'), node('strong', to));
        plan.append(edge);
    }
    for (const dep of data.requires
        .split('\n')
        .map((s) => s.trim())
        .filter(Boolean))
        link(data.module || 'Module', 'requires', dep);
    if (!data.crud) return;
    const table = data.table || 'Generated table';
    plan.append(node('h3', table + ' · ' + data.fields.length + ' custom fields'));
    for (const field of data.fields)
        if (field.references)
            link(
                table + '.' + field.name,
                field.index === 'unique' ? 'one to one' : 'many to one',
                field.references + '.id'
            );
    if (data.pivot) link(table, 'many to many', data.pivot);
    plan.append(
        node('p', data.existing ? 'Uses the existing table.' : 'Review the migration before running it.')
    );
}
function wizardSteps() {
    const steps = ['identity'];
    if (!$('standard').hidden) steps.push('components');
    if (!$('schema').hidden) steps.push('fields');
    return [...steps, 'review'];
}
function paintWizard(next = wizardStage) {
    const steps = wizardSteps();
    wizardStage = current ? '' : next && !steps.includes(next) ? 'identity' : next;
    const active = !!wizardStage;
    const last = wizardStage === 'review';
    $('builder').dataset.stage = wizardStage;
    $('wizardToggle').textContent = active ? 'Show all sections' : 'Guided setup';
    $('wizardToggle').setAttribute('aria-pressed', String(active));
    $('wizardBack').hidden = !active || wizardStage === 'identity';
    $('wizardNext').hidden = !active || last;
    $('savePreset').hidden =
        (active && !last) || (!!current && !regeneration) || $('preset').value === 'Duplicate';
    $('preview').hidden = active && !last;
    $('modulePlan').hidden = !!current || (active && !last);
    if (last) $('modulePlan').open = true;
    $('steps').replaceChildren();
    $('steps').hidden = !active;
    const names = { identity: 'Module', components: 'Components', fields: 'Fields', review: 'Review' };
    if (active)
        steps.forEach((name, i) => {
            const action = button(i + 1 + ' · ' + names[name], () => {
                if (name === 'identity' || validateModule(true)) paintWizard(name);
            });
            action.setAttribute('aria-current', name === wizardStage ? 'step' : 'false');
            $('steps').append(action);
        });
    const intro = $('wizardIntro');
    intro.hidden = !active;
    intro.textContent = active
        ? {
              identity: 'Choose a starting point and a module path.',
              components: 'Choose the files and features to generate. Enable CRUD to define fields.',
              fields: 'Define columns and use a bigInteger reference to link a related table.',
              review: 'Check dependencies and relationships, then preview the exact file changes.',
          }[wizardStage]
        : '';
    if (!current) {
        validateModule();
        modulePlan();
    }
}
$('wizardToggle').onclick = () => paintWizard(wizardStage ? '' : 'identity');
$('wizardBack').onclick = () => paintWizard(wizardSteps()[wizardSteps().indexOf(wizardStage) - 1]);
$('wizardNext').onclick = () => {
    if (!validateModule(true)) return;
    const steps = wizardSteps();
    paintWizard(steps[steps.indexOf(wizardStage) + 1]);
    $('wizardToggle').scrollIntoView({ block: 'nearest' });
};
$('modulePlan').ontoggle = modulePlan;
$('builder').addEventListener('input', () => {
    if (!current) validateModule();
    modulePlan();
});
new MutationObserver(modulePlan).observe($('fields'), { childList: true });

function routePipeline(parent, route) {
    const details = node('details');
    details.append(node('summary', 'Request lifecycle'));
    parent.append(details);
    const row = bar(details),
        identity = field(row, 'Simulate as', 'Guest', ['Guest', 'Member', 'Member with capability']),
        limited = field(row, 'Over rate limit', false, null, 'checkbox');
    const flow = node('ol'),
        csrf = field(row, 'Valid CSRF token', true, null, 'checkbox');
    let catalog;
    const list = node('datalist');
    list.id = 'routeCapabilities';
    route.permission.setAttribute('list', list.id);
    row.append(
        button('Load roles and routes', async () => {
            catalog = await api('routeAccess');
            list.replaceChildren(...Object.keys(catalog.access).map((name) => new Option(name, name)));
            identity.replaceChildren(
                ...[
                    'Guest',
                    'Member',
                    'Member with capability',
                    ...catalog.roles.map((name) => 'Role · ' + name),
                ].map((name) => new Option(name, name))
            );
            refresh();
        }),
        list
    );
    details.append(
        flow,
        node(
            'small',
            'Simulates native route metadata. Check record policies and application hooks with the API client.'
        )
    );
    function refresh() {
        const path =
            '/' + [route.prefix.value, route.path.value].join('/').split('/').filter(Boolean).join('/');
        const shape = (p) => p.replace(/\{\w+\}/g, '{}');
        flow.replaceChildren();
        const step = (text) => flow.append(node('li', text));
        step(route.method.value + ' ' + path);
        const conflict = catalog?.routes.find(
            (r) =>
                (!editingRoute || editingRoute !== r.name) &&
                r.method === route.method.value &&
                shape(r.path) === shape(path)
        );
        if (conflict) return step('Conflict · ' + conflict.path + ' · ' + conflict.module);
        if (route.rate.value) {
            step('Rate limit ' + route.rate.value);
            if (limited.checked) return step('429 · Rate limit reached');
        }
        if (route.method.value !== 'GET') {
            step('CSRF protection when enabled');
            if (!csrf.checked) return step('403 · Invalid CSRF token');
        }
        const required = route.permission.value.trim();
        if (route.auth.checked || required) {
            step('Require sign-in');
            if (identity.value === 'Guest') return step('401 · Sign in');
        }
        if (required) {
            const roles = catalog?.access[required];
            if (catalog && !roles) return step('Declare capability ' + required + ' first');
            step('Check ' + required + (roles ? ' · ' + (roles.join(', ') || 'No declared roles') : ''));
            if (identity.value !== 'Member with capability' && !roles?.includes(identity.value.slice(7)))
                return step('403 · Capability required');
        }
        step('Dispatch ' + route.handler.value);
    }
    for (const input of [...Object.values(route), identity, limited, csrf])
        input.addEventListener('input', refresh);
    details.ontoggle = refresh;
    for (const [label, auth, rate] of [
        ['Public read', false, '30/1m'],
        ['Signed-in read', true, '60/1m'],
        ['Signed-in write', true, '10/1m'],
    ]) {
        row.append(
            button(label, () => {
                route.method.value = label.endsWith('write') ? 'POST' : 'GET';
                route.auth.checked = auth;
                route.rate.value = rate;
                if (!auth) route.permission.value = '';
                refresh();
            })
        );
    }
    refresh();
}
