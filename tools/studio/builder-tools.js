'use strict';

// Keep local drafts separate from file backups. Only recover against the same saved revision.
let flushBuilderDraft = () => {};
const failedDrafts = new Set();
document.addEventListener('visibilitychange', () => {
    if (document.hidden) flushBuilderDraft();
});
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
        await activeJournal.replay(forward ? entry.after : entry.before);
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
            return Array.isArray(items)
                ? items.filter(
                      (item) =>
                          item && typeof item.label === 'string' && item.data && typeof item.data === 'object'
                  )
                : [];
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
    function refresh(preserveSelection = false) {
        const selected =
            preserveSelection && current === key() ? versions.selectedOptions[0]?.dataset.entry : null;
        if (current !== key()) {
            last = JSON.stringify(read());
            undo.length = redo.length = 0;
        }
        current = key();
        previous = JSON.stringify(read());
        const drafts = entries(current);
        versions.replaceChildren(
            ...[...drafts, ...entries(presets)].map((item, i) => {
                const option = new Option(item.label, i);
                option.dataset.entry = i < drafts.length ? 'draft:' + item.time : 'preset:' + item.label;
                return option;
            })
        );
        const retained =
            selected && Array.from(versions.options).find((option) => option.dataset.entry === selected);
        if (retained) retained.selected = true;
        status.textContent = drafts.length
            ? 'Local drafts available · restore a version or keep editing.'
            : 'Edits autosave in this browser. Applying changes still requires review.';
    }
    function save() {
        if (!parent.isConnected || current !== key()) return;
        const data = read(),
            serial = JSON.stringify(data);
        if (previous === serial) {
            failedDrafts.delete(current);
            return;
        }
        try {
            const drafts = entries(current);
            const now = Date.now();
            if (now - (drafts[0]?.time || 0) < 15000) drafts.shift();
            drafts.unshift({ label: new Date().toLocaleString(), time: now, data });
            localStorage.setItem(current, JSON.stringify(drafts.slice(0, 8)));
            failedDrafts.delete(current);
            if (!replaying && previous !== undefined) {
                pastDesigns.push({ key: current, ...destination(), before: previous, after: serial });
                if (pastDesigns.length > 40) pastDesigns.shift();
                futureDesigns.length = 0;
            }
            refresh(true);
            status.textContent = 'Draft saved locally · ' + drafts[0].label;
        } catch {
            failedDrafts.add(current);
            status.textContent = 'Draft not saved. Check browser storage or review changes before leaving.';
            message(status.textContent, true);
        }
    }
    function schedule() {
        clearTimeout(lastEdit);
        lastEdit = setTimeout(track, 60);
        clearTimeout(timer);
        timer = setTimeout(save, 300);
    }
    actionGroup(
        line,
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
    actionGroup(
        tools,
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
    liveEditing(box, key, read, restore, save, schedule);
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

// Compare serialized definitions only. Sample responses and undo history stay local.
function liveEditing(host, key, read, restore, save, schedule) {
    const box = node('details'),
        status = node('p'),
        choices = node('div');
    box.append(
        node('summary', 'Live editing'),
        node(
            'p',
            'Join the same builder, revision and room in another local Studio window. Joining shares the current definition. Applying files still requires review.'
        )
    );
    host.append(box);
    const controls = bar(box),
        author = field(controls, 'Editor name'),
        room = field(controls, 'Room name');
    let session = null,
        timer;
    const team = node('div'),
        notes = node('div'),
        markers = node('div');
    team.hidden = true;
    const comment = field(team, 'Room comment');
    const layer = field(team, 'Top-level layer or field number', '1', null, 'number');
    layer.min = 1;
    const versions = field(team, 'Room history', '', []);
    bar(
        team,
        button('Send comment', () => {
            if (!comment.value.trim() || new TextEncoder().encode(comment.value).length > 500)
                throw Error('Write up to 500 bytes.');
            session.pending.comment = comment.value;
            comment.value = '';
        }),
        button('Lock item', () => {
            const index = Number(layer.value) - 1;
            const draft = read();
            if (!(draft.design?.blocks || draft.fields)?.[index])
                throw Error('Select an existing layer or field number.');
            session.pending.lock = index;
        }),
        button('Unlock', () => (session.pending.lock = -1)),
        button('Load room version', () => {
            if (versions.value && confirm('Replace your draft and share the selected revision?'))
                session.pending.restore = versions.value;
        })
    );
    team.append(notes);
    function surface() {
        return document.querySelector('.artboard .viewCanvas') || panel;
    }
    function point(e) {
        if (!session) return;
        const r = surface().getBoundingClientRect();
        session.pointer =
            e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom
                ? [
                      Math.round((1000 * (e.clientX - r.left)) / r.width),
                      Math.round((1000 * (e.clientY - r.top)) / r.height),
                  ]
                : null;
    }
    function presence(result) {
        const selected = versions.value;
        versions.replaceChildren(
            ...result.history
                .slice()
                .reverse()
                .map((v) => new Option(v.label, v.id))
        );
        if (result.history.some((v) => v.id === selected)) versions.value = selected;
        notes.replaceChildren(...result.comments.map((c) => node('p', c)));
        markers.replaceChildren();
        const r = surface().getBoundingClientRect();
        for (const m of result.members) {
            if (m.lock != null) notes.prepend(node('strong', m.label + ' locked item ' + (m.lock + 1) + ' '));
            if (!m.self && m.pointer) {
                const cursor = node('span', '↖ ' + m.label);
                cursor.style.cssText =
                    'position:fixed;z-index:50;pointer-events:none;background:#3149be;color:white;border-radius:4px;padding:3px 7px';
                cursor.style.left = r.left + (r.width * m.pointer[0]) / 1000 + 'px';
                cursor.style.top = r.top + (r.height * m.pointer[1]) / 1000 + 'px';
                markers.append(cursor);
            }
        }
    }
    function leave() {
        clearTimeout(timer);
        document.removeEventListener('pointermove', point);
        markers.remove();
        team.hidden = true;
        if (session)
            api('liveDraft', { ...session.request, leave: true, base: session.base }).catch(() => {});
        session = null;
        choices.replaceChildren();
        status.textContent = 'Disconnected';
        quit.disabled = true;
        room.disabled = author.disabled = join.disabled = false;
    }
    function apply(remote) {
        save();
        restore(JSON.parse(remote));
        schedule();
    }
    async function tick(state) {
        if (session !== state) return;
        if (!box.isConnected || state.key !== key()) {
            leave();
            return;
        }
        try {
            const serial = JSON.stringify(read());
            const update = serial !== state.local && !state.conflict;
            const pending = state.pending;
            state.pending = {};
            const result = await api('liveDraft', {
                ...pending,
                pointer: state.pointer,
                ...state.request,
                base: state.base,
                ...(update ? { body: serial } : {}),
            });
            if (session !== state) return;
            if (state.key !== key() || !box.isConnected) {
                leave();
                return;
            }
            status.textContent = 'Connected · ' + result.people.join(', ');
            presence(result);
            if (result.blocked)
                status.textContent += ' · Change held by ' + result.blocked + '’s lock. Waiting for release.';
            if (result.accepted) {
                state.base = result.revision;
                state.local = serial;
            } else if (result.body) {
                const local = JSON.stringify(read());
                if (local === result.body) {
                    state.local = local;
                    state.base = result.revision;
                    state.conflict = false;
                    choices.replaceChildren();
                } else if (local === state.local && !state.conflict) {
                    const focus = document.activeElement;
                    if (
                        !focus?.matches('input,select,textarea') &&
                        !document.querySelector('.viewCanvas')?.shadowRoot?.querySelector('[contenteditable]')
                    ) {
                        apply(result.body);
                        state.local = JSON.stringify(read());
                        state.base = result.revision;
                    } else status.textContent += ' · Update pending until editing finishes';
                } else {
                    state.conflict = true;
                    status.textContent += ' · Different edits detected. Synchronization paused.';
                    choices.replaceChildren(
                        button('Use shared draft', () => {
                            apply(result.body);
                            state.local = JSON.stringify(read());
                            state.base = result.revision;
                            state.conflict = false;
                            choices.replaceChildren();
                        }),
                        button('Publish my draft', () => {
                            if (!confirm('Replace the shared draft with this local version?')) return;
                            state.base = result.revision;
                            state.local = null;
                            state.conflict = false;
                            choices.replaceChildren();
                        }),
                        button('Download my draft', () => downloadData('local-draft.json', read()))
                    );
                }
            } else if (!result.revision) {
                state.base = '';
                state.local = null;
                state.conflict = false;
                choices.replaceChildren();
            }
            if (result.restore && !state.conflict && !result.blocked && serial === JSON.stringify(read())) {
                apply(result.restore);
                state.local = null;
            }
        } catch (e) {
            leave();
            status.textContent = e.message;
            return;
        }
        if (session === state) timer = setTimeout(() => tick(state), 1200);
    }
    const join = button('Join room', () => {
        if (!author.value.trim() || !room.value.trim()) throw Error('Enter your name and a room name.');
        const id = key();
        document.addEventListener('pointermove', point);
        document.body.append(markers);
        team.hidden = false;
        session = {
            pending: {},
            request: {
                scope: JSON.stringify([id, room.value.trim()]),
                client: crypto.randomUUID(),
                label: author.value.trim(),
            },
            key: id,
            base: '',
            local: null,
        };
        author.disabled = room.disabled = join.disabled = true;
        quit.disabled = false;
        tick(session);
    });
    const quit = button('Leave room', leave);
    quit.disabled = true;
    actionGroup(controls, join, quit);
    box.append(status, choices, team);
}
