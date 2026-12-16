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
    row.append(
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
    row.append(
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
    row.append(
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
    const log = article('Recent webhook deliveries'),
        queue = article('Failed webhook and report jobs');
    const draw = async (req = {}) => {
        const [events, jobs] = await Promise.all([
            api('logs', { file: 'studio-workflows.jsonl' }),
            api('workflowRuns', req),
        ]);
        if (!log.isConnected) return;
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
        button('Save project defaults', async () => {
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
