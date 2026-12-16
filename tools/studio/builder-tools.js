'use strict';

// Keep local drafts separate from file backups. Only recover against the same saved revision.
let flushBuilderDraft = () => {};
// Session history stores design data only. Disk changes still use review and Backups.
const pastDesigns = [],
    futureDesigns = [];
let activeJournal = null,
    replaying = false;
async function travelDesigns(forward) {
    if (replaying) return;
    flushBuilderDraft();
    const from = forward ? futureDesigns : pastDesigns,
        to = forward ? pastDesigns : futureDesigns;
    if (!from.length) {
        message('No more builder edits in this session.');
        return;
    }
    const entry = from.at(-1);
    replaying = true;
    try {
        if (activeJournal?.key() !== entry.key) await tool(entry.page, entry.option);
        if (activeJournal?.key() !== entry.key) {
            from.pop();
            throw Error('This design has a newer saved revision. Use Backups to review earlier files.');
        }
        activeJournal.replay(forward ? entry.after : entry.before);
        to.push(from.pop());
        message((forward ? 'Redid' : 'Undid') + ' an edit in ' + entry.page + '. Review to save.');
    } finally {
        replaying = false;
    }
}
window.addEventListener('pagehide', () => flushBuilderDraft());
function builderJournal(parent, workspace, type, identity, read, restore, destination) {
    const box = node('details');
    box.append(node('summary', 'Drafts and presets'));
    const line = bar(box);
    const versions = field(line, 'Local history', '', []);
    const status = node('p');
    const key = () => 'studio.' + workspace + '.' + type + '.draft.' + identity();
    const presets = 'studio.' + workspace + '.' + type + '.presets';
    const entries = (k) => {
        try {
            const items = JSON.parse(localStorage.getItem(k) || '[]');
            return Array.isArray(items) ? items : [];
        } catch {
            return [];
        }
    };
    let previous, current, timer, last, lastEdit;
    const undo = [],
        redo = [];
    function track() {
        if (type === 'template' || !parent.isConnected || current !== key()) return;
        const serial = JSON.stringify(read());
        if (last === serial) return;
        if (last !== undefined) undo.push(last);
        if (undo.length > 50) undo.shift();
        last = serial;
        redo.length = 0;
    }
    function travel(from, to) {
        clearTimeout(lastEdit);
        track();
        if (!from.length) return;
        to.push(last);
        last = from.pop();
        restore(JSON.parse(last));
        last = JSON.stringify(read());
        schedule();
    }
    function refresh() {
        if (current !== key()) {
            last = JSON.stringify(read());
            undo.length = redo.length = 0;
        }
        current = key();
        previous = JSON.stringify(read());
        const drafts = entries(current);
        versions.replaceChildren(
            ...[...drafts, ...entries(presets)].map((item, i) => new Option(item.label, i))
        );
        status.textContent = drafts.length
            ? 'Local drafts available · restore a version or keep editing.'
            : 'Edits autosave in this browser. Applying changes still requires review.';
    }
    function save() {
        if (!parent.isConnected || current !== key()) return;
        const data = read(),
            serial = JSON.stringify(data);
        if (previous === serial) return;
        if (!replaying && previous !== undefined) {
            pastDesigns.push({ key: current, ...destination(), before: previous, after: serial });
            if (pastDesigns.length > 40) pastDesigns.shift();
            futureDesigns.length = 0;
        }
        try {
            const drafts = entries(current);
            const now = Date.now();
            if (now - (drafts[0]?.time || 0) < 15000) drafts.shift();
            drafts.unshift({ label: new Date().toLocaleString(), time: now, data });
            localStorage.setItem(current, JSON.stringify(drafts.slice(0, 8)));
            refresh();
            status.textContent = 'Draft saved locally · ' + drafts[0].label;
        } catch {
            status.textContent = 'Browser storage full. Clear local drafts or review your changes now.';
        }
    }
    function schedule() {
        clearTimeout(lastEdit);
        lastEdit = setTimeout(track, 60);
        clearTimeout(timer);
        timer = setTimeout(save, 300);
    }
    line.append(
        button('Restore selected', () => {
            const item = [...entries(current), ...entries(presets)][versions.selectedIndex];
            if (!item) throw new Error('Choose a draft or preset.');
            save();
            restore(item.data);
            schedule();
        }),
        button('Clear drafts', () => {
            localStorage.removeItem(current);
            refresh();
        })
    );
    const tools = bar(box);
    const name = field(tools, 'Preset name');
    tools.append(
        button('Save preset', () => {
            const label = name.value.trim();
            if (!label) throw new Error('Enter a preset name.');
            const saved = entries(presets).filter((item) => item.label !== label);
            saved.unshift({ label, data: read() });
            localStorage.setItem(presets, JSON.stringify(saved.slice(0, 20)));
            refresh();
            name.value = '';
        }),
        button('Delete preset', () => {
            const index = versions.selectedIndex - entries(current).length;
            if (index < 0) throw new Error('Choose a preset.');
            localStorage.setItem(presets, JSON.stringify(entries(presets).filter((_, i) => i !== index)));
            refresh();
        })
    );
    sharedDrafts(box, key, read, restore, save, schedule);
    box.append(status);
    parent.append(box);
    bar(
        box,
        button('Undo across builders', () => travelDesigns(false)),
        button('Redo across builders', () => travelDesigns(true))
    );
    activeJournal = {
        key,
        replay: (serial) => {
            clearTimeout(timer);
            clearTimeout(lastEdit);
            restore(JSON.parse(serial));
            last = JSON.stringify(read());
            undo.length = redo.length = 0;
            save();
        },
    };
    flushBuilderDraft = save;
    return { refresh, schedule, save, undo: () => travel(undo, redo), redo: () => travel(redo, undo) };
}

function builderSamples(columns, n = 3) {
    return Array.from({ length: n }, (_, i) =>
        Object.fromEntries(
            Object.entries(columns).map(([name, type]) => [
                name,
                ['integer', 'bigInteger', 'decimal'].includes(type)
                    ? (i + 1) * 12
                    : type === 'boolean'
                      ? i % 2
                      : type === 'date'
                        ? '2026-01-0' + (i + 1)
                        : type === 'dateTime'
                          ? '2026-01-0' + (i + 1) + 'T09:00'
                          : name.includes('email')
                            ? 'example' + i + '@example.com'
                            : name.replaceAll('_', ' ') + ' ' + (i + 1),
            ])
        )
    );
}

function importRecordScreen(db, name) {
    const cols = db.tables[name];
    if (
        !/^[a-z][a-z0-9_]{0,62}$/.test(name) ||
        !cols.some(
            (c) => c.name === 'id' && ['integer', 'bigInteger'].includes(c.type) && c.primary !== false
        )
    )
        throw new Error('Select a lowercase table with an integer id primary key.');
    if (/session|token|credential|secret|password|cache|queue/i.test(name))
        throw new Error('Choose an application records table.');
    const box = $('settings');
    box.replaceChildren(
        node('h2', 'Build a screen for ' + name),
        node(
            'p',
            'Choose columns for HTML and JSON. Starts read-only. Before enabling writes verify that id is generated and omitted columns accept defaults.'
        )
    );
    const keys = new Map();
    for (const c of cols) {
        if (
            ['id', 'created_at', 'updated_at', 'deleted_at'].includes(c.name) ||
            !/^[a-z][a-z0-9_]{0,62}$/.test(c.name) ||
            /password|secret|token|credential|salt|hash|payload|private|key|session|binary/i.test(c.name)
        )
            continue;
        keys.set(c, field(box, c.name + ' · ' + c.sql, false, null, 'checkbox'));
    }
    showSettings(
        button('Open visual builder', () => {
            const fields = [...keys]
                .filter(([, input]) => input.checked)
                .map(([c]) => {
                    const widget =
                        {
                            boolean: 'toggle',
                            date: 'date',
                            dateTime: 'datetime-local',
                            text: 'textarea',
                            string: 'text',
                        }[c.type] || 'number';
                    return {
                        name: c.name,
                        type: c.type,
                        size: Number(c.size),
                        scale: Number(c.scale),
                        nullable: c.nullable,
                        widget,
                        label: c.name.replaceAll('_', ' '),
                        editable: true,
                        list: true,
                    };
                });
            if (!fields.length) throw new Error('Choose at least one column.');
            $('preferences').close();
            return tool('Visual builder', {
                existing: name,
                fields,
                soft: cols.some((c) => c.name === 'deleted_at'),
                timestamps: ['created_at', 'updated_at'].every((k) => cols.some((c) => c.name === k)),
            });
        })
    );
}
