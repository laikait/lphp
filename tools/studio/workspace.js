'use strict';
function sharedDrafts(box, scope, read, restore, save, schedule) {
    const row = bar(box);
    const label = field(row, 'Shared draft name');
    const drafts = field(row, 'Project drafts', '', []);
    const update = async (data) => {
        const key = scope();
        const result = await api('sharedDrafts', { scope: key, ...data });
        if (scope() !== key) return;
        drafts.dataset.scope = key;
        drafts.replaceChildren(
            ...result.items.map((d) => new Option(d.id.slice(0, 15) + ' · ' + d.label, d.id))
        );
    };
    actionGroup(
        row,
        button('Share snapshot', () => update({ label: label.value, data: read() })),
        button('List snapshots', () => update()),
        button('Load snapshot', async () => {
            const key = scope();
            if (!drafts.value || drafts.dataset.scope !== key)
                throw Error('List snapshots for the current revision first.');
            const item = await api('sharedDrafts', { scope: key, id: drafts.value });
            if (key !== scope()) return;
            save();
            restore(item.data);
            schedule();
        })
    );
}
async function gitBranches(box) {
    const { active, names } = await api('branches');
    box.append(node('h3', 'Local branches · ' + (active || 'Detached HEAD')));
    const row = bar(box);
    const name = field(row, 'New branch name'),
        existing = field(row, 'Local branch', active, names);
    async function change(operation, branch) {
        cacheTab();
        if (operation === 'switch' && [...tabs.values()].some((t) => t.original !== t.state.doc.toString()))
            throw Error('Save open edits first.');
        if (
            !branch ||
            !confirm(
                (operation === 'switch'
                    ? 'Switch the whole checkout to '
                    : 'Create a branch at HEAD named ') +
                    branch +
                    '?'
            )
        )
            return;
        await api('branches', { operation, branch, base: active, confirm: branch });
        if (operation === 'switch') location.reload();
        else await tool('Git');
    }
    actionGroup(
        row,
        button('Create branch', () => change('create', name.value)),
        button('Switch branch', () => change('switch', existing.value))
    );
}
function timeline(box, module, items) {
    const list = [...new Set(items.flatMap((i) => i.files))].sort();
    if (!list.length) return;
    const row = bar(box);
    const file = field(row, 'Timeline file', list[0], list);
    const before = field(row, 'Compare snapshot', '', []),
        after = field(row, 'Against', '', []);
    const ref = () => ({ module, file: file.value });
    const load = run(async () => {
        const request = ref();
        const { versions } = await api('version', request);
        if (request.file !== file.value) return;
        for (const select of [before, after])
            select.replaceChildren(...versions.map((v) => new Option('Before ' + v, v)));
        after.prepend(new Option('Current file', 'current'));
        after.value = 'current';
        before.disabled = !versions.length;
    });
    file.onchange = load;
    load();
    actionGroup(
        row,
        button('Compare versions', async () => {
            if (!before.value) throw Error('This file has no earlier snapshot.');
            const key = ref();
            const [left, right] = await Promise.all(
                [before, after].map((s) => api('version', { ...key, revision: s.value }))
            );
            review(
                { [key.file]: right.content },
                { [key.file]: left.content },
                () => $('review').close(),
                'Close comparison'
            );
            $('reviewTitle').textContent =
                before.selectedOptions[0].textContent + ' ↔ ' + after.selectedOptions[0].textContent;
        }),
        button('Review file restore', () => {
            if (!before.value) throw Error('Select an earlier snapshot.');
            return generate({ ...ref(), kind: 'restoreFile', revision: before.value }, () => tool('Backups'));
        })
    );
}
async function resolveSource() {
    const local = code.value,
        target = { module: current, file },
        base = hash;
    const source = await api('read', target);
    function ensureActive() {
        if (target.module !== current || target.file !== file || hash !== base || local !== code.value)
            throw Error('The editor changed. Review the active file again.');
    }
    ensureActive();
    if (source.hash === hash) return true;
    const box = $('settings');
    box.replaceChildren(
        node('h2', 'Source changed on disk'),
        node(
            'p',
            'Compare the disk copy on the left with your edits on the right. Edit the merged text below, then review it against the latest file.'
        )
    );
    const diff = node('div');
    box.append(diff);
    const comparison = compareCode(diff, file, source.content, local);
    const merged = node('textarea');
    merged.rows = 12;
    merged.style.width = '100%';
    merged.value = local;
    merged.setAttribute('aria-label', 'Merged source');
    box.append(merged);
    $('preferences').addEventListener('close', () => comparison.destroy(), { once: true });
    showSettings(
        button('Review merged text', () => {
            ensureActive();
            $('preferences').close();
            original = source.content;
            hash = source.hash;
            code.value = merged.value;
            $('save').disabled = false;
            $('save').click();
        })
    );
    return false;
}
async function workflowRuns() {
    const traces = article('Saved workflow matches');
    const log = article('Recent webhook deliveries'),
        queue = article('Failed webhook and report jobs');
    const workers = article('Queue worker settings');
    const attempts = field(workers, 'Attempts per job', 3, null, 'number'),
        parallel = field(workers, 'Worker processes', 2, null, 'number');
    const command = node('pre');
    workers.append(
        command,
        node(
            'p',
            'Run the command in each worker process on a shared persistent queue. Failed jobs use worker backoff. Retrying a delivery keeps its original idempotency key.'
        )
    );
    attempts.min = parallel.min = 1;
    attempts.max = 10;
    parallel.max = 16;
    attempts.oninput = parallel.oninput = () => {
        command.textContent =
            attempts.value && parallel.value && attempts.checkValidity() && parallel.checkValidity()
                ? parallel.value + ' × php laika queue:work --tries=' + attempts.value
                : 'Choose 1–16 workers and 1–10 attempts.';
    };
    attempts.oninput();
    const draw = async (req = {}) => {
        const [events, jobs, matches] = await Promise.all([
            api('logs', { file: 'studio-workflows.jsonl' }),
            api('workflowRuns', req),
            api('logs', { file: 'studio-rules.jsonl' }),
        ]);
        if (!log.isConnected) return;
        traces.replaceChildren(node('h2', 'Saved workflow matches'));
        const records = matches.output
            .split('\n')
            .flatMap((line) => {
                try {
                    return [JSON.parse(line)];
                } catch {
                    return [];
                }
            })
            .reverse()
            .slice(0, 200);
        grid(traces, records);
        log.replaceChildren(
            node('h2', 'Recent webhook deliveries'),
            button('Refresh', () => draw())
        );
        grid(
            log,
            events.output
                .trim()
                .split('\n')
                .flatMap((s) => {
                    try {
                        return [JSON.parse(s)];
                    } catch {
                        return [];
                    }
                })
                .reverse()
                .slice(0, 200)
        );
        queue.replaceChildren(node('h2', 'Failed webhook and report jobs'));
        grid(
            queue,
            jobs.failed.map((job) => ({
                ...job,
                action: button('Retry job', async () => {
                    if (confirm('Requeue ' + job.id + '? The receiver may already have processed it.'))
                        await draw({ retry: job.id, confirm: job.id });
                }),
            }))
        );
        if (req.retry) message(jobs.retried ? 'Job requeued.' : 'Job no longer available.');
    };
    await draw();
}

function projectDefaults() {
    const box = article('Project defaults');
    box.append(
        node(
            'p',
            'These defaults apply to new screens and templates for everyone using this checkout. Existing designs keep their settings.'
        )
    );
    const row = bar(box),
        p = project.defaults || {};
    const group = field(row, 'Default module folder', p.group || '');
    const layout = field(row, 'Default form layout', p.layout || 'sections', ['sections', 'tabs', 'steps']);
    const size = field(row, 'Default page size', p.size || 25, [10, 25, 50, 100]);
    const folder = field(row, 'Default template folder', p.folder || '');
    const accent = field(row, 'Default accent', p.accent || '#3455cf', null, 'color');
    row.append(
        primaryButton('Save project defaults', async () => {
            const data = {
                group: group.value.trim(),
                folder: folder.value.trim(),
                layout: layout.value,
                size: Number(size.value),
                accent: accent.value,
            };
            project.defaults = await api('projectDefaults', { data, base: p.revision || '' });
            await tool('Project settings');
            message('Saved defaults for this checkout.');
        })
    );
}

// Comments live with project drafts, outside the files included in a restore.
function reviewNotes(scope) {
    const thread = node('details');
    thread.append(node('summary', 'Review notes'));
    const who = field(thread, 'Reviewer name'),
        decision = field(thread, 'Review decision', 'Comment', ['Comment', 'Request changes', 'Approve']);
    const text = field(thread, 'Review comment');
    const history = node('div');
    async function load(payload = {}) {
        const { items } = await api('sharedDrafts', { scope, ...payload });
        history.replaceChildren();
        for (const item of items) {
            const comment = node('details');
            comment.append(node('summary', item.id.slice(0, 15) + ' · ' + item.label));
            comment.ontoggle = run(async () => {
                if (!comment.open || comment.children.length > 1) return;
                const { data } = await api('sharedDrafts', { scope, id: item.id });
                comment.append(node('p', data.text));
            });
            history.append(comment);
        }
    }
    thread.ontoggle = run(async () => {
        if (thread.open) await load();
    });
    thread.append(
        node('p', 'Local notes for this snapshot. Names and decisions are self-reported.'),
        button('Post review note', async () => {
            if (!who.value.trim() || !text.value.trim()) throw Error('Enter a name and comment.');
            await load({ label: decision.value + ' · ' + who.value.trim(), data: { text: text.value } });
            text.value = '';
        }),
        history
    );
    return thread;
}

// Resolve ordinary two-sided Git markers in the working buffer only.
function resolveMarkers() {
    const source = code.value;
    const box = $('settings');
    box.replaceChildren(
        node('h2', 'Compare Git conflicts'),
        node(
            'p',
            'Choose a result for each conflict. The result opens in the current editor for review. Saving and staging are separate steps.'
        )
    );
    const markers = /^<<<<<<< [^\n]*\n([\s\S]*?)^=======\r?\n([\s\S]*?)^>>>>>>> [^\n]*(?:\n|$)/gm;
    const chunks = [...source.matchAll(markers)];
    const count = [...source.matchAll(/^(?:<{7}|>{7}|={7}|\|{7})(?: |\r?$)/gm)].length;
    if (
        !chunks.length ||
        count !== chunks.length * 3 ||
        chunks.some((m) => /^(?:<{7}|>{7}|={7}|\|{7})(?: |\r?$)/m.test(m[1] + m[2]))
    )
        throw Error(
            'Expected standard two-sided Git conflict markers. Resolve nested or diff3 conflicts in source.'
        );
    const decisions = chunks.map((m, i) => {
        const panel = article('Conflict ' + (i + 1), box);
        const diff = node('div');
        panel.append(diff);
        const view = compareCode(diff, file, m[1], m[2]);
        $('preferences').addEventListener('close', () => view.destroy(), { once: true });
        return field(panel, 'Resolution ' + (i + 1), 'Choose', ['Choose', 'Left', 'Right', 'Both']);
    });
    showSettings(
        button('Update editor buffer', () => {
            if (source !== code.value) throw Error('The buffer changed. Compare conflicts again.');
            if (decisions.some((d) => d.value === 'Choose')) throw Error('Resolve every conflict first.');
            let index = 0;
            const merged = source.replace(
                markers,
                (_, left, right) =>
                    ({ Left: left, Right: right, Both: left + right })[decisions[index++].value]
            );
            $('preferences').close();
            code.value = merged;
        })
    );
}

async function configManager(selected) {
    const box = article('Project configuration');
    const initialFilter = selected?.filter || '';
    const queue = new Map();
    let branch = typeof selected === 'object' ? selected?.branch || '' : '';
    if (typeof selected === 'object') selected = selected?.file;
    const call = (data) => api('configManager', { branch: data.file === file?.value ? branch : '', ...data });
    const { files, cached, cacheTime, stale, drivers } = await api('configManager', {});
    const status = node(
        'small',
        cached
            ? (stale ? 'Cache outdated · ' : 'Cached · ') + new Date(cacheTime * 1000).toLocaleString()
            : 'Cache inactive'
    );
    status.className = 'pill';
    box.firstElementChild.append(status);
    if (cached)
        bar(
            box,
            button('Clear config cache', async () => {
                if (!confirm('Delete the generated system/Cache/config.php file?')) return;
                await call({ operation: 'clearCache' });
                await tool('Config manager', file.value);
            })
        );
    const project = configProject(box, files, review, { cached, stale, drivers });
    const top = bar(box);
    const file = field(top, 'Config file', files.includes(selected) ? selected : files[0], files);
    const filter = field(top, 'Find setting', initialFilter);
    const create = field(top, 'New config file');
    create.placeholder = 'billing/features.php';
    const validFile = inlineCheck(
        create,
        /^(?:[A-Za-z0-9_-]{1,48}\/){0,6}[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,90}\.php$/,
        'Enter a relative PHP filename such as billing/features.php.'
    );
    const body = node('div');
    box.append(
        node(
            'p',
            'Choose a group to collapse it. Replace masked settings or bind them to environment variables. Use ••• for dependencies and group actions.'
        ),
        body
    );
    async function review(plan, label, before, after) {
        if (queue.size && plan.operation !== 'changeSet')
            throw Error('Review or discard queued values before saving another change.');
        plan = { branch: plan.file === file.value ? branch : '', ...plan };
        const { apply, diff, schemaPreview, warnings } = await call(plan).catch((error) => {
            if (!$('preferences').open) throw error;
            const notice = $('settings').querySelector('.configError') || node('p');
            notice.className = 'configError';
            notice.setAttribute('role', 'alert');
            notice.textContent = error.message;
            $('settings').append(notice);
            return {};
        });
        if (!apply) return;
        if ($('preferences').open) $('preferences').close();
        $('settings').replaceChildren(
            node('h2', 'Review config change'),
            node('p', plan.file ? 'config/' + plan.file + ' · ' + label : label),
            node(
                'pre',
                '− ' +
                    before +
                    '\n+ ' +
                    (['set', 'add', 'append'].includes(plan.operation) &&
                    diff?.some((d) => d.after?.type === 'protected')
                        ? 'Protected value hidden'
                        : after)
            )
        );
        if (schemaPreview) $('settings').append(node('pre', schemaPreview));
        if (cached)
            $('settings').append(
                node('p', 'Cached settings stay active until you clear the configuration cache.')
            );
        const guide = plan.operation === 'rename' ? await project.rename(plan) : null;
        if (warnings?.length) {
            const warning = node(
                'p',
                'Check callers before changing the type or removing ' + warnings.slice(0, 8).join(', ') + '.'
            );
            $('settings').append(warning);
            const usages = !plan.file
                ? { matches: [] }
                : await call({ file: plan.file, operation: 'usages', path: plan.path || [] }).catch(
                      () => null
                  );
            if (!usages) $('settings').append(node('p', 'Usage scan failed. Check callers manually.'));
            else if (usages.matches.length) grid($('settings'), usages.matches, false);
        }
        if (diff.length) {
            const display = (row) =>
                !row
                    ? '—'
                    : row.binding
                      ? 'Env · ' + row.binding.name + (row.binding.fallback ? ' · Fallback' : '')
                      : row.type + ' ' + (row.value ?? '••••');
            grid(
                $('settings'),
                diff.map((d) => ({
                    ...(d.file ? { File: d.file } : {}),
                    Setting: d.path.join(' › ') || 'Root',
                    Before: display(d.before),
                    After: display(d.after),
                })),
                false
            );
        }
        showSettings(
            primaryButton('Apply configuration', async () => {
                const result = await call({ ...plan, apply });
                $('preferences').close();
                await tool('Config manager', {
                    file: result.saved,
                    branch: ['restore', 'snapshotRestore'].includes(plan.operation) ? '' : plan.branch,
                });
                if (guide) guide();
                message(
                    !plan.file
                        ? 'Saved change ' + result.id + ' · See History for recovery.'
                        : 'Saved config/' +
                              (schemaPreview ? result.saved.slice(0, -4) + '.schema.json' : result.saved) +
                              (result.backup
                                  ? ' · Backup in system/Backups/studio-config/' + result.backup
                                  : '')
                );
            })
        );
    }
    const fileActions = actionGroup(
        top,
        primaryButton(
            'Create config',
            () =>
                validFile() &&
                review(
                    { file: create.value.trim(), operation: 'create' },
                    'New file',
                    'Absent',
                    'Empty configuration array'
                )
        )
    );
    let version = 0;
    async function load() {
        const ticket = ++version,
            name = file.value;
        body.replaceChildren();
        filter.oninput = null;
        if (!name) return;
        let data;
        try {
            data = await call({ file: name });
        } catch (error) {
            if (ticket === version) body.append(node('p', error.message));
            return;
        }
        const { rows, revision } = data;
        if (ticket !== version) return;
        const toolbar = node('div');
        toolbar.className = 'bar';
        if (data.branches.length > 1) {
            const picker = field(toolbar, 'PHP branch', branch || data.branches[0], data.branches);
            picker.onchange = run(() => {
                branch = picker.value;
                return load();
            });
        } else if (data.branches[0] !== 'Returned array') toolbar.append(node('small', data.branches[0]));
        if (data.schema) toolbar.append(node('p', data.errors.join(' · ') || 'Schema valid'));
        if (!data.schema)
            toolbar.append(
                button('Generate schema', () =>
                    review(
                        { file: name, revision, operation: 'schema' },
                        'Require the current named settings and their types',
                        'No schema',
                        name.slice(0, -4) + '.schema.json'
                    )
                )
            );
        if (data.history.length) {
            const backup = field(toolbar, 'Configuration history', data.history[0], data.history);
            toolbar.append(
                button('Compare and restore', () =>
                    review(
                        { file: name, revision, operation: 'restore', backup: backup.value },
                        backup.value,
                        'Current file',
                        'Full backup, including PHP and hidden values. Review the original backup on disk before applying.'
                    )
                )
            );
        }
        const reviewAll = primaryButton('Review batch', () => {
            const grouped = new Map();
            for (const step of queue.values()) {
                const { file, revision, branch } = step;
                if (!grouped.has(file)) grouped.set(file, { file, revision, branch, steps: [] });
                const plan = grouped.get(file);
                if (plan.branch !== branch || plan.revision !== revision)
                    throw Error(
                        'Queue one revision and PHP branch per file. Discard and reload to start again.'
                    );
                plan.steps.push(step);
            }
            return review(
                { operation: 'changeSet', plans: [...grouped.values()] },
                queue.size + ' changes across ' + grouped.size + ' file(s)',
                'Current settings',
                'Queued settings with rollback history'
            );
        });
        const reset = dangerButton('Discard batch', () => {
            queue.clear();
            draw();
        });
        actionGroup(toolbar, reviewAll, reset);
        function edit(row, operation) {
            const add = operation !== 'set';
            const path = row.path;
            const label = path.join(' › ') || 'Root';
            const modal = $('settings');
            modal.replaceChildren(
                node('h2', add ? 'Add setting' : 'Edit setting'),
                node('p', name + ' · ' + label)
            );
            const key = operation === 'add' ? field(modal, 'Setting name') : null;
            const validKey =
                key &&
                inlineCheck(
                    key,
                    /^[a-zA-Z_][a-zA-Z0-9_.-]{0,99}$/,
                    'Start with a letter or underscore and use up to 100 characters.'
                );
            if (row.listItem) modal.append(node('p', 'Removing a list item renumbers later entries.'));
            const type = field(modal, 'Value type', add ? 'string' : row.type, [
                ...(key ? ['protected'] : []),
                'string',
                'integer',
                'float',
                'boolean',
                'null',
                'array',
            ]);
            const value = node('textarea');
            value.setAttribute('aria-label', 'Setting value');
            value.value = add ? '' : row.value;
            modal.append(value);
            const masked = field(modal, 'Protected value', '', null, 'password');
            masked.autocomplete = 'new-password';
            const bool = field(modal, 'Boolean value', row.value === 'true' ? 'true' : 'false', [
                'true',
                'false',
            ]);
            type.onchange = () => {
                value.hidden = !['string', 'float', 'integer'].includes(type.value);
                bool.parentElement.hidden = type.value !== 'boolean';
                masked.parentElement.hidden = type.value !== 'protected';
            };
            type.onchange();
            const submit = async (op) => {
                if (validKey && !validKey()) return;
                if (key && type.value === 'protected')
                    return review(
                        {
                            file: name,
                            revision,
                            operation: 'replaceProtected',
                            createOnly: true,
                            path: [...path, key.value.trim()],
                            value: masked.value,
                        },
                        'New protected setting',
                        'Absent',
                        'Masked value'
                    );
                const v =
                    type.value === 'boolean'
                        ? bool.value
                        : type.value === 'null'
                          ? 'null'
                          : type.value === 'array'
                            ? '[]'
                            : value.value;
                const plan = {
                    file: name,
                    revision,
                    operation: op,
                    path,
                    type: type.value,
                    value: v,
                    key: key?.value,
                };
                if (op === 'queue') {
                    queue.set(JSON.stringify([name, branch, path]), { ...plan, branch, operation: 'set' });
                    $('preferences').close();
                    draw();
                    return;
                }
                const before = add ? 'Absent' : row.type + ' ' + JSON.stringify(row.value);
                const after = op === 'remove' ? 'Removed' : type.value + ' ' + JSON.stringify(v);

                return review(plan, add ? label + ' › ' + (plan.key ?? 'Append') : label, before, after);
            };
            const actions = [primaryButton('Review setting', () => submit(operation))];
            if (!add && (row.listItem || !/^\d+$/.test(path.at(-1))))
                actions.push(dangerButton('Review removal', () => submit('remove')));
            if (!add) {
                actions.push(button('Queue value', () => submit('queue')));
                if (!row.listItem && !/^\d+$/.test(path.at(-1))) {
                    const target = field(modal, 'New key name');
                    for (const op of ['rename', 'duplicate'])
                        actions.push(
                            button(op === 'rename' ? 'Rename key' : 'Duplicate key', () =>
                                review(
                                    { file: name, revision, operation: op, path, key: target.value.trim() },
                                    op + ' · ' + label,
                                    label,
                                    target.value.trim()
                                )
                            )
                        );
                }
            }
            showSettings(...actions);
        }
        const panelTools = configControls({
            name,
            revision,
            data,
            drivers,
            files,
            call,
            review,
            toolbar,
            edit,
            redraw: draw,
        });
        function draw() {
            const query = filter.value.trim().toLowerCase();
            const matches = rows.filter((row) => panelTools.visible(row, query));
            reviewAll.disabled = reset.disabled = !queue.size;
            reviewAll.textContent = 'Review batch (' + queue.size + ')';
            body.replaceChildren(toolbar, panelTools.box, node('p', matches.length + ' settings and groups'));
            if (queue.size)
                body.append(
                    node(
                        'p',
                        'Queued · ' +
                            [...queue.values()].map((q) => q.file + ' / ' + q.path.join('.')).join(', ') +
                            ' · Switch files to queue more. Leaving Config manager discards the queue.'
                    )
                );
            grid(
                body,
                matches.map((r) => ({
                    get Setting() {
                        return panelTools.label(r, !!query);
                    },
                    Type: r.type,
                    Value: r.binding
                        ? 'Env · ' + r.binding.name + (r.binding.fallback ? ' · Fallback' : '')
                        : r.type === 'protected'
                          ? '••••'
                          : r.type === 'expression'
                            ? 'PHP expression'
                            : r.type === 'array'
                              ? r.value + (r.value === 1 ? ' entry' : ' entries')
                              : String(r.value).slice(0, 160),
                    get Change() {
                        return panelTools.controls(r);
                    },
                })),
                false,
                { selectable: false, sortable: false }
            );
        }
        filter.oninput = draw;
        draw();
    }
    file.onchange = run(() => {
        filter.value = '';
        branch = '';
        return load();
    });
    fileActions.append(button('Reload config', () => tool('Config manager', { file: file.value, branch })));
    await load();
}

async function environmentManager(option = {}) {
    const box = article('Environment comparison');
    const data = await api('environment', option);
    const line = bar(box);
    const file = field(line, 'Environment file', option.file || '.env', data.files);
    const other = field(line, 'Compare with', option.other || '.env.example', data.files);
    const reload = () => tool('Environment manager', { file: file.value, other: other.value });
    file.onchange = other.onchange = run(reload);
    const editable = file.value !== '.env.example';
    box.append(
        node(
            'p',
            'Values stay masked. Missing means absent from the selected file. System variables and cached settings can override local changes. Replacing a line also replaces any inline comment.'
        )
    );
    function edit(key = '') {
        const modal = $('settings');
        modal.replaceChildren(node('h2', 'Update ' + file.value));
        const name = field(modal, 'Variable name', key);
        name.readOnly = !!key;
        const validName = inlineCheck(
            name,
            /^[A-Za-z_][A-Za-z0-9_]{0,119}$/,
            'Use letters, numbers and underscores. Start with a letter or underscore.'
        );
        const value = field(modal, 'Replacement value', '', null, 'password');
        value.type = 'password';
        value.autocomplete = 'new-password';
        const change = async (operation) => {
            if (!validName()) return;
            const plan = {
                file: file.value,
                other: other.value,
                revision: data.revision,
                name: name.value.trim(),
                operation,
                value: value.value,
            };
            const { apply } = await api('environment', plan);
            if (
                !confirm(
                    (operation === 'remove' ? 'Remove ' : plan.value ? 'Set ' : 'Set empty value for ') +
                        plan.name +
                        ' in ' +
                        plan.file +
                        '?'
                )
            )
                return;
            await api('environment', { ...plan, apply });
            value.value = '';
            $('preferences').close();
            await reload();
            message('Updated ' + plan.file);
        };
        const actions = [primaryButton('Review variable', () => change('set'))];
        if (data.rows.some((r) => r.name === key && r.present))
            actions.push(dangerButton('Remove variable', () => change('remove')));
        showSettings(...actions);
        $('preferences').addEventListener(
            'close',
            () => {
                value.value = '';
            },
            { once: true }
        );
    }
    const actions = actionGroup(line);
    if (editable) actions.append(primaryButton('New variable', () => edit()));
    actions.append(button('Reload comparison', reload));
    grid(
        box,
        data.rows.map((r) => ({
            Variable: r.name,
            Value: r.present ? (r.empty ? 'Empty' : '••••') : '—',
            Comparison: r.status,
            Change: editable ? button(r.present ? 'Replace' : 'Add', () => edit(r.name)) : 'Read only',
        }))
    );
}

// Appearance belongs to this browser, independently of generated designs.
function studioAppearance() {
    const root = document.documentElement;
    root.dataset.accent = localStorage.getItem('studio.accent') || 'Indigo';
    root.dataset.density = localStorage.getItem('studio.density') || 'Comfortable';
    const collapsed = localStorage.getItem('studio.collapsed') === '1';
    document.body.classList.toggle('sidebarClosed', collapsed);
    $('sidebarToggle').setAttribute('aria-expanded', String(!collapsed));
}
function studioHeading(id, title, crumb) {
    const item = [...$('tools').children].find((el) => el.dataset.tool === title);
    $('crumb').textContent = ' / ' + (id === 'panel' ? item?.dataset.group || 'Tools' : crumb);
    $('title').prepend(
        studioIcon(id === 'panel' ? tools[title] || tools.Projects : tools['Application builder'])
    );
    document.title = title + ' · LPHP Studio';
    $('pageAction')?.remove();
    const targets = {
        'Config manager': 'Environment manager',
        'Environment manager': 'Config manager',
        'Application builder': 'Application pages',
        'Application pages': 'Application builder',
        'Visual builder': 'Relationships',
        Relationships: 'Visual builder',
        Templates: 'Design library',
        'Design library': 'Templates',
        Database: 'Query builder',
        'Query builder': 'Live dashboard',
        'Live dashboard': 'Query builder',
        Routes: 'API client',
    };
    const target = id === 'panel' && targets[title];
    if (target) {
        const jump = button('Open ' + target, () => tool(target));
        jump.id = 'pageAction';
        jump.prepend(studioIcon(tools[target]));
        $('pinBuilder').after(jump);
    }
}
let toastTimeout;
function studioFeedback(text, bad) {
    clearTimeout(toastTimeout);
    const toast = $('status');
    toast.classList.toggle('toast', !!text);
    if (text) toastTimeout = setTimeout(() => toast.classList.remove('toast'), bad ? 6000 : 3200);
}
let activeRequests = 0,
    progressTimeout;
function studioRequest() {
    if (++activeRequests === 1)
        progressTimeout = setTimeout(() => ($('requestProgress').hidden = false), 250);
    const host = $('panel');
    // A separate overlay keeps asynchronous renders free to append their own children.
    const skeleton = !host.hidden && !host.childElementCount;
    if (skeleton) host.classList.add('awaitingContent');
    return () => {
        if (skeleton) host.classList.remove('awaitingContent');
        if (--activeRequests === 0) {
            clearTimeout(progressTimeout);
            $('requestProgress').hidden = true;
        }
    };
}
