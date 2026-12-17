'use strict';

function configProject(box, files, review, status) {
    const modal = $('settings');
    const call = (operation, params = {}) => api('configManager', { ...params, operation });
    const start = (title, text) => modal.replaceChildren(node('h2', title), node('p', text));
    const open = (file) => {
        $('preferences').close();
        return tool('Config manager', file);
    };
    const read = async (file) =>
        files.includes(file) ? api('configManager', { file }) : { rows: [], branches: [] };
    const table = (parent, rows) => {
        if (rows.length) grid(parent, rows, rows.length > 8, { selectable: false });
    };
    const env = (file) => {
        $('preferences').close();
        return tool('Environment manager', { file, other: file === '.env' ? '.env.example' : '.env' });
    };
    const profiles = ['local', 'testing', 'staging', 'production'];

    async function health(profile = '') {
        const { issues, dependencies, availableProfiles, unused, limited } = await call('health', {
            profile,
        });
        start(
            'Configuration health',
            'Static checks cover both branches. Defaults, computed paths and system variables may resolve missing settings at runtime.'
        );
        const pick = field(modal, 'Check environment', profile || '.env', ['.env', ...availableProfiles]);
        pick.onchange = run(() => health(pick.value === '.env' ? '' : pick.value));
        const metrics = node('div');
        metrics.className = 'configMetrics';
        if (status.stale)
            issues.unshift(['', 'Configuration cache predates local changes. Clear it from Config manager.']);
        for (const [label, value] of [
            ['Files', files.length],
            ['Dependencies', dependencies.length],
            ['Review', issues.length],
        ]) {
            const item = node('div');
            item.append(node('strong', String(value)), node('small', label));
            metrics.append(item);
        }
        modal.append(metrics, node('p', 'Available PDO drivers · ' + (status.drivers.join(', ') || 'None')));
        table(
            modal,
            issues.map(([file, issue]) => ({
                File: file,
                Finding: issue,
                Action: file ? button('Inspect', () => open(file)) : 'Clear cache',
            }))
        );
        if (dependencies.length) modal.append(node('h3', 'Dependency map'));
        table(
            modal,
            dependencies.map((d) => ({
                Source: d.file + ' · ' + d.line,
                Reference: d.name,
                Status: d.status,
                Action:
                    d.kind === 'Environment'
                        ? button('Variables', () => env(profile ? '.env.' + profile : '.env'))
                        : button('Update reference', () => rewrite(d.file, d.name, '')),
            }))
        );
        if (unused.length || limited) {
            const details = node('details');
            details.append(
                node('summary', 'Possibly unused settings · ' + unused.length),
                node(
                    'p',
                    'No literal callers found. Dynamic references and framework defaults may still use these settings.' +
                        (limited ? ' Scan or result limit reached.' : '')
                )
            );
            details.ontoggle = () => {
                if (!details.open || details.querySelector('table')) return;
                table(
                    details,
                    unused.map((item) => ({
                        Setting: item.path,
                        Action: button('Inspect', () =>
                            open({ file: item.file, filter: item.path.slice(item.file.length - 3) })
                        ),
                    }))
                );
            };
            modal.append(details);
        }
        showSettings(
            button('Profiles', profileList),
            button('Dependency graph', () => graph(dependencies, profile))
        );
    }

    function graph(edges, profile) {
        start(
            'Dependency graph',
            'Select a source or target to explore its links. Open a file to inspect the setting.'
        );
        const destination = (edge) =>
            edge.kind === 'Environment'
                ? profile
                    ? '.env.' + profile
                    : '.env'
                : edge.name.split('.')[0] + '.php';
        const nodes = [...new Set(edges.flatMap((edge) => [edge.file, destination(edge)]))].sort();
        const focus = field(modal, 'Focus file', 'All files', ['All files', ...nodes]);
        const filter = field(modal, 'Filter references');
        const canvas = node('div');
        canvas.className = 'configGraph';
        const count = node('p');
        count.setAttribute('role', 'status');
        modal.append(count, canvas);
        let page = 0;
        const prev = button('Previous links', () => {
            page--;
            render();
        });
        const next = button('Next links', () => {
            page++;
            render();
        });
        const jump = (name) => {
            focus.value = name;
            page = 0;
            render();
            focus.focus();
        };
        const render = () => {
            const query = filter.value.toLowerCase();
            const matching = edges.filter(
                (e) =>
                    (focus.value === 'All files' ||
                        focus.value === e.file ||
                        focus.value === destination(e)) &&
                    e.name.toLowerCase().includes(query)
            );
            const offset = page * 12;
            count.textContent = matching.length
                ? offset +
                  1 +
                  '–' +
                  Math.min(matching.length, offset + 12) +
                  ' of ' +
                  matching.length +
                  ' links'
                : 'No matching links';
            prev.disabled = page === 0;
            next.disabled = offset + 12 >= matching.length;
            canvas.replaceChildren();
            for (const edge of matching.slice(offset, offset + 12)) {
                const line = node('div');
                const target = destination(edge);
                const link = node('div');
                link.append(node('strong', edge.name), node('small', edge.status + ' · line ' + edge.line));
                const inspect = button('Open', () =>
                    edge.kind === 'Environment'
                        ? env(target)
                        : open({ file: target, filter: edge.name.slice(edge.name.indexOf('.') + 1) })
                );
                inspect.disabled = edge.kind === 'Config' && !files.includes(target);
                inspect.setAttribute('aria-label', 'Open ' + edge.name);
                line.append(
                    button(edge.file, () => jump(edge.file)),
                    link,
                    button(target, () => jump(target)),
                    inspect
                );
                canvas.append(line);
            }
        };
        focus.onchange = filter.oninput = () => {
            page = 0;
            render();
        };
        render();
        showSettings(
            button('Back to health', () => health(profile)),
            prev,
            next
        );
    }
    async function timeline(offset = 0) {
        const { events, count, pending } = await call('timeline', { offset });
        start(
            'Settings history',
            'Local Studio saves in UTC. A rollback restores complete files and requires every current revision to match the recorded change.'
        );
        if (pending)
            modal.append(
                node(
                    'p',
                    pending +
                        ' incomplete saves. Check private journals in system/Backups/studio-history before continuing.'
                )
            );
        if (!events.length) modal.append(node('p', 'No Studio saves recorded yet.'));
        const labels = {
            changeSet: 'Queued edits',
            rollback: 'Rollback',
            saveSource: 'PHP source',
            bind: 'Binding',
            replaceProtected: 'Protected value',
            createBatch: 'Visual settings',
        };
        for (const event of events) {
            const entry = node('details');
            entry.className = 'configEvent';
            entry.append(
                node(
                    'summary',
                    event.time.replace('T', ' ').replace('+00:00', '') +
                        ' · ' +
                        (labels[event.operation] || event.operation) +
                        ' · ' +
                        event.files.length +
                        ' file(s)'
                )
            );
            entry.append(node('small', event.id));
            for (const name of event.files) entry.append(node('p', name));
            if (event.reversible)
                entry.append(
                    button('Review rollback', () =>
                        review(
                            { operation: 'rollback', id: event.id },
                            'Roll back ' + event.id,
                            'Current files',
                            'Restore all previous PHP contents, including hidden settings'
                        )
                    )
                );
            modal.append(entry);
        }
        showSettings(
            ...(offset ? [button('Newer saves', () => timeline(offset - 40))] : []),
            ...(offset + 40 < count ? [button('Older saves', () => timeline(offset + 40))] : [])
        );
    }
    async function profileList() {
        const state = await call('profiles');
        start(
            'Environment profiles',
            'Profiles are local files. Activating one copies its complete contents to .env. Check that these files are ignored by Git.'
        );
        for (const profile of profiles) {
            const line = bar(modal);
            line.classList.add('configProfile');
            const info = state.profiles[profile];
            const title = node('div');
            title.append(
                node('strong', profile),
                node(
                    'small',
                    info.exists
                        ? info.count + ' variables' + (info.same ? ' · matches .env' : '')
                        : 'Not created'
                )
            );
            line.append(title);
            const change = async (mode) => {
                const plan = { profile, mode };
                const result = await call('switchProfile', plan);
                start(
                    'Replace ' + result.destination,
                    'Copy ' +
                        (mode === 'save'
                            ? '.env'
                            : mode === 'empty'
                              ? 'APP_ENV=' + profile
                              : '.env.' + profile) +
                        ' into ' +
                        result.destination +
                        '. All lines including comments are replaced. The previous file will be backed up privately.'
                );
                table(
                    modal,
                    result.changes.map((c) => ({ Variable: c.variable, Change: c.change }))
                );
                showSettings(
                    button('Back', profileList),
                    primaryButton('Apply profile', async () => {
                        await call('switchProfile', { ...plan, apply: result.apply });
                        await profileList();
                        modal.prepend(
                            node(
                                'p',
                                'Saved ' + result.destination + '. Reload cached settings after activation.'
                            )
                        );
                    })
                );
            };
            if (info.exists)
                line.append(
                    button('Edit', () => env('.env.' + profile)),
                    button('Check', () => health(profile))
                );
            else line.append(button('Initialize', () => change('empty')));
            if (state.activeExists && !info.same) line.append(button('Copy .env', () => change('save')));
            if (info.exists && !info.same) line.append(primaryButton('Activate', () => change('activate')));
        }
        showSettings();
    }

    async function rewrite(file, from, to) {
        const data = await read(file);
        start(
            'Update reference in ' + file,
            'Replace matching literal configuration lookups and their descendants throughout this PHP file. Review other callers separately.'
        );
        const target = field(modal, 'New configuration path', to);
        modal.append(node('p', 'Current path · ' + from));
        showSettings(
            primaryButton('Review references', () =>
                review(
                    {
                        file,
                        revision: data.revision,
                        operation: 'rewriteReference',
                        branch: '',
                        from,
                        to: target.value.trim(),
                    },
                    'Update configuration calls',
                    from,
                    target.value.trim()
                )
            )
        );
    }
    async function rename(plan) {
        const prefix = plan.file.slice(0, -4) + '.';
        const from = prefix + plan.path.join('.');
        const to = prefix + [...plan.path.slice(0, -1), plan.key].join('.');
        const scan = await call('health').catch(() => null);
        if (!scan) {
            modal.append(node('p', 'Dependency scan unavailable. Check configuration callers manually.'));
            return;
        }
        const linked = [
            ...new Set(
                scan.dependencies
                    .filter((d) => d.kind === 'Config' && (d.name === from || d.name.startsWith(from + '.')))
                    .map((d) => d.file)
            ),
        ];
        if (!linked.length) return;
        modal.append(node('p', 'Review references after renaming in ' + linked.join(', ')));
        return () => {
            start(
                'Follow up on renamed setting',
                from +
                    ' → ' +
                    to +
                    '. Review each file separately. Remaining references also appear in Configuration health.'
            );
            for (const file of linked) modal.append(button('Update ' + file, () => rewrite(file, from, to)));
            showSettings();
        };
    }
    async function showSnapshots() {
        const { snapshots } = await call('catalog');
        start(
            'Configuration snapshots',
            'Save all configuration PHP files, including credentials and expressions, under system/Backups/studio-snapshots. Restore one file or selected literals. Schemas and .env stay separate.'
        );
        const create = primaryButton('Take snapshot', async () => {
            await call('snapshot');
            await showSnapshots();
        });
        const ids = Object.keys(snapshots);
        if (!ids.length) {
            modal.append(node('p', 'No snapshots yet.'));
            showSettings(create);
            return;
        }
        const id = field(modal, 'Snapshot (UTC)', ids[0], ids);
        const file = field(modal, 'Snapshot file', '', []);
        const list = node('div');
        modal.append(list);
        let token = 0;
        const update = async () => {
            const version = ++token;
            list.replaceChildren();
            const plan = {
                file: file.value,
                snapshot: id.value,
                branch: '',
                operation: files.includes(file.value) ? 'snapshotRestore' : 'recover',
            };
            const data = await read(plan.file);
            if (version !== token) return;
            plan.revision = data.revision;
            const entries = await call('snapshotRows', plan).catch(() => null);
            if (version !== token) return;
            const checks = [];
            if (entries)
                for (const row of entries.entries.filter((r) => r.type !== 'array')) {
                    const check = field(list, row.path.join(' › '), false, null, 'checkbox');
                    checks.push([check, row.path]);
                }
            if (!checks.length) list.append(node('p', 'Only full file recovery is available.'));
            const restore = (partial) => {
                const paths = checks.filter(([el]) => el.checked).map(([, p]) => p);
                if (partial && !paths.length) throw Error('Select at least one setting.');
                return review(
                    { ...plan, ...(partial ? { paths } : {}) },
                    'Restore ' + plan.snapshot,
                    'Current configuration',
                    partial
                        ? paths.length + ' selected settings'
                        : 'Entire PHP file including hidden values, conditions and expressions'
                );
            };
            showSettings(
                create,
                ...(checks.length ? [button('Restore selected', () => restore(true))] : []),
                dangerButton('Restore file', () => restore(false))
            );
        };
        file.onchange = run(update);
        const refresh = () => {
            file.replaceChildren(...snapshots[id.value].map((name) => new Option(name, name)));
            return update();
        };
        id.onchange = run(refresh);
        await refresh();
    }
    function transfer() {
        start(
            'Project transfer',
            'Export named PHP files as JSON containing visible literal settings. Review the export for sensitive data. Import one file at a time, merging keys into the target project.'
        );
        const input = field(modal, 'Project bundle', '', null, 'file');
        input.accept = '.json';
        const summary = node('div');
        modal.append(summary);
        const exportButton = button('Export project', async () => {
            const bundle = await call('bundle');
            if (!Object.keys(bundle.configs).length) throw Error('No portable settings found.');
            downloadData('studio-project.json', bundle);
            summary.replaceChildren(
                node(
                    'p',
                    'Exported ' +
                        Object.keys(bundle.configs).length +
                        ' files. Skipped empty or unsupported files · ' +
                        (bundle.skipped.join(', ') || 'None')
                )
            );
        });
        input.onchange = run(async () => {
            const source = input.files[0];
            if (!source) return;
            if (source.size > 15000000) throw Error('Choose a bundle under 15 MB.');
            const bundle = JSON.parse(await source.text());
            if (bundle.format !== 'studio-config-1' || !bundle.configs || Array.isArray(bundle.configs))
                throw Error('Choose a Studio project export.');
            summary.replaceChildren();
            table(
                summary,
                Object.entries(bundle.configs).map(([file, entries]) => ({
                    File: file,
                    Settings: String(entries.length),
                    Action: button(files.includes(file) ? 'Merge' : 'Create', async () => {
                        const data = await read(file);
                        if (data.branches.length > 1)
                            throw Error('Use the individual file importer to select a branch.');
                        return review(
                            {
                                file,
                                branch: '',
                                revision: data.revision,
                                operation: files.includes(file) ? 'import' : 'createImport',
                                entries,
                            },
                            'Transfer configuration',
                            files.includes(file) ? 'Existing file' : 'New file',
                            entries.length + ' entries'
                        );
                    }),
                }))
            );
        });
        showSettings(exportButton);
    }
    const strip = bar(box);
    strip.classList.add('configProject');
    for (const [label, handler, icon] of [
        ['Visual settings', () => visualSettings(read, review), 'Project settings'],
        ['Health', () => health(), 'Operations'],
        ['Profiles', profileList, 'Environment manager'],
        ['Snapshots', showSnapshots, 'Backups'],
        ['Transfer', transfer, 'Routes'],
        ['History', () => timeline(), 'Versions'],
    ]) {
        const action = button(label, handler);
        action.prepend(studioIcon(tools[icon]));
        strip.append(action);
    }
    return { rename };
}

async function visualSettings(read, review) {
    const modal = $('settings');
    const definitions = {
        Application: [
            'app',
            ['name', 'Application name'],
            ['env', 'Environment', ['local', 'testing', 'staging', 'production']],
            ['debug', 'Debug mode', ['false', 'true']],
            ['timezone', 'Time zone'],
            ['url', 'New application URL', 'password'],
            ['memory_limit', 'Memory limit'],
            ['max_execution_time', 'Execution limit (seconds)', 'number'],
        ],
        Mail: [
            'mail',
            ['transport', 'Transport', ['log', 'smtp', 'sendmail', 'array']],
            ['from.name', 'Sender name'],
            ['from.address', 'Sender email', 'email'],
            ['smtp.host', 'SMTP server'],
            ['smtp.port', 'SMTP port', 'number'],
            ['smtp.encryption', 'Encryption', ['tls', 'ssl', 'none']],
            ['smtp.timeout', 'Timeout (seconds)', 'number'],
            ['smtp.username', 'New SMTP username', 'password'],
            ['smtp.password', 'New SMTP password', 'password'],
        ],
        Cache: [
            'cache',
            ['store', 'Cache store', ['array', 'file', 'database']],
            ['namespace', 'Cache namespace'],
            ['ttl', 'Lifetime (seconds)', 'number'],
            ['connection', 'Database connection'],
            ['table', 'Cache table'],
        ],
        Session: [
            'session',
            ['store', 'Session store', ['file', 'database', 'array']],
            ['idle', 'Idle timeout (seconds)', 'number'],
            ['absolute', 'Absolute timeout (seconds)', 'number'],
            ['grace', 'Grace period (seconds)', 'number'],
            ['connection', 'Session connection'],
            ['table', 'Session table'],
        ],
        Filesystem: [
            'storage',
            ['default', 'Default disk'],
            ['disks.local.driver', 'Local driver', ['local']],
            ['disks.local.root', 'Local storage root'],
            ['disks.s3.driver', 'Cloud driver', ['s3']],
            ['disks.s3.bucket', 'Bucket'],
            ['disks.s3.region', 'Region'],
            ['disks.s3.endpoint', 'Endpoint'],
            ['disks.s3.key', 'New access key', 'password'],
            ['disks.s3.secret', 'New secret', 'password'],
        ],
    };
    modal.replaceChildren(node('h2', 'Visual settings'));
    const section = field(modal, 'Settings section', 'Application', Object.keys(definitions));
    const form = node('div');
    modal.append(form);
    let version = 0;
    async function draw() {
        const ticket = ++version;
        const [namespace, ...fields] = definitions[section.value];
        const file = namespace + '.php';
        form.replaceChildren();
        showSettings();
        const data = await read(file);
        if (ticket !== version) return;
        if (data.branches.length > 1)
            throw Error('Choose a PHP branch in the configuration tree to edit this file.');
        form.append(
            node(
                'p',
                'config/' +
                    file +
                    ' · Empty fields stay unchanged. Use Bind in the tree for environment variables.'
            )
        );
        const group = node('div');
        group.className = 'configForm';
        form.append(group);
        const encoded = (path) => JSON.stringify(path);
        const existing = new Map(data.rows.map((r) => [encoded(r.path), r]));
        const fieldsToSave = [];
        for (const [setting, label, spec] of fields) {
            const path = setting.split('.');
            const row = existing.get(encoded(path));
            const hidden = spec === 'password';
            const computed =
                row?.binding ||
                row?.type === 'expression' ||
                row?.type === 'array' ||
                (!hidden && row?.type === 'protected');
            const initial = hidden || computed ? '' : (row?.value ?? '');
            const options = Array.isArray(spec) ? [...new Set(['', ...spec, initial])] : null;
            const input = field(group, label, initial, options, options ? 'text' : spec || 'text');
            if (hidden) input.autocomplete = 'new-password';
            if (spec === 'number') {
                input.min = setting === 'smtp.port' ? 1 : 0;
                if (setting === 'smtp.port') input.max = 65535;
            }
            if (computed) {
                input.disabled = true;
                input.parentElement.append(
                    node('small', row.binding ? 'Bound to ' + row.binding.name : 'Edit in tree')
                );
            }
            const type = spec === 'number' ? 'integer' : setting === 'debug' ? 'boolean' : 'string';
            fieldsToSave.push({ path, row, hidden, initial, input, type });
        }
        showSettings(
            primaryButton('Review visual settings', () => {
                const steps = [];
                const added = new Set();
                for (const { path, row, hidden, initial, input, type } of fieldsToSave) {
                    if (input.disabled) continue;
                    if (!input.reportValidity()) return;
                    const value = hidden ? input.value : input.value.trim();
                    if (!value || value === initial) continue;
                    for (let i = 1; i < path.length; i++) {
                        const prefix = path.slice(0, i);
                        if (existing.has(encoded(prefix)) || added.has(encoded(prefix))) continue;
                        steps.push({
                            operation: 'add',
                            path: prefix.slice(0, -1),
                            key: prefix.at(-1),
                            type: 'array',
                            value: '',
                        });
                        added.add(encoded(prefix));
                    }
                    if (hidden) steps.push({ operation: 'replaceProtected', path, value });
                    else if (row) steps.push({ operation: 'set', path, type, value });
                    else
                        steps.push({
                            operation: 'add',
                            path: path.slice(0, -1),
                            key: path.at(-1),
                            type,
                            value,
                        });
                }
                if (!steps.length) throw Error('Change at least one setting.');
                return review(
                    {
                        file,
                        branch: '',
                        revision: data.revision,
                        operation: data.revision ? 'batch' : 'createBatch',
                        steps,
                    },
                    section.value,
                    data.revision ? 'Current settings' : 'New configuration',
                    steps.length + ' changes including new groups'
                );
            })
        );
    }
    section.onchange = run(draw);
    await draw();
}
