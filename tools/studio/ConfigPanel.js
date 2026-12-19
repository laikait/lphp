'use strict';

// The server returns masked rows. Raw credentials never populate fields or exports.
function configControls({ name, revision, data, drivers, files, call, review, toolbar, edit, redraw }) {
    const base = { file: name, revision, branch: data.selectedBranch || '' };
    const modal = $('settings');
    const key = (path) => JSON.stringify(path);
    const byPath = new Map(data.rows.map((row) => [key(row.path), row]));
    const title = (path) => path.join(' › ') || 'Root';
    const children = new Map();
    for (const row of data.rows) {
        if (!row.path.length) continue;
        const parent = key(row.path.slice(0, -1));
        if (!children.has(parent)) children.set(parent, []);
        children.get(parent).push(row);
    }
    const collapsed = new Set();
    function dialog(label, path = []) {
        modal.replaceChildren(node('h2', label), node('p', name + ' · ' + title(path)));
    }
    function secret(parent, label) {
        const control = field(parent, label, '', null, 'password');
        control.autocomplete = 'new-password';
        control.spellcheck = false;
        return control;
    }
    function reviewChange(operation, path, params, label, description) {
        return review({ ...base, operation, path, ...params }, label, title(path), description);
    }
    function replace(row) {
        dialog('Replace protected value', row.path);
        const value = secret(modal, 'New protected value');
        const empty = field(modal, 'Store an empty string', false, null, 'checkbox');
        empty.onchange = () => (value.disabled = empty.checked);
        modal.append(
            node('p', 'Stored as a PHP string. Use Bind to keep secrets in your environment instead.')
        );
        showSettings(
            primaryButton('Review replacement', () => {
                if (!empty.checked && !value.value) return value.reportValidity() && value.focus();
                return reviewChange(
                    'replaceProtected',
                    row.path,
                    { value: empty.checked ? '' : value.value },
                    'Replace protected value',
                    empty.checked ? 'Empty string' : 'Masked replacement'
                );
            })
        );
        value.required = true;
    }
    async function bind(row) {
        const { rows } = await api('environment', {});
        dialog('Bind environment variable', row.path);
        const variable = field(modal, 'Variable name', row.binding?.name || '');
        const names = node('datalist');
        names.id = 'configVariables';
        for (const item of rows) names.append(new Option(item.name, item.name));
        variable.setAttribute('list', names.id);
        modal.append(names);
        const type = field(
            modal,
            'Read as',
            row.binding?.type || (['boolean', 'integer'].includes(row.type) ? row.type : 'string'),
            ['string', 'integer', 'boolean', 'array']
        );
        const useFallback = field(modal, 'Use fallback', false, null, 'checkbox');
        const fallback = field(
            modal,
            'Fallback value',
            '',
            null,
            row.type === 'protected' ? 'password' : 'text'
        );
        fallback.autocomplete = 'off';
        const boolean = field(modal, 'Fallback boolean', 'false', ['false', 'true']);
        if (row.binding?.fallback)
            modal.append(
                node(
                    'p',
                    'This binding has a hidden fallback. Enter a new fallback or leave the option off to remove it.'
                )
            );
        const fallbackValue = () => {
            if (type.value === 'boolean') return boolean.value;
            if (type.value === 'array')
                return fallback.value
                    .split(',')
                    .map((s) => s.trim())
                    .filter(Boolean);
            return fallback.value;
        };
        const notice = node('p');
        const validate = inlineCheck(
            variable,
            /^[A-Za-z_][A-Za-z0-9_]{0,119}$/,
            'Use a valid environment variable name.'
        );
        function explain() {
            fallback.parentElement.hidden = !useFallback.checked || type.value === 'boolean';
            boolean.parentElement.hidden = !useFallback.checked || type.value !== 'boolean';
            fallback.placeholder =
                type.value === 'array'
                    ? 'Comma-separated strings'
                    : type.value === 'integer'
                      ? 'Whole number'
                      : '';
            const exists = rows.some((item) => item.name === variable.value.trim() && item.present);
            notice.textContent =
                (exists
                    ? 'Listed in .env. '
                    : 'Missing from .env. Set it in Environment manager or the process environment. ') +
                (useFallback.checked
                    ? 'Fallback is written to PHP and used for absent or empty variables.'
                    : type.value === 'array'
                      ? 'Lists default to an empty array.'
                      : 'An absent variable returns null.');
        }
        useFallback.onchange = variable.oninput = type.onchange = explain;
        explain();
        modal.append(notice);
        showSettings(
            button('Manage .env', () => {
                $('preferences').close();
                return tool('Environment manager');
            }),
            primaryButton(
                'Review binding',
                () =>
                    validate() &&
                    reviewChange(
                        'bind',
                        row.path,
                        {
                            variable: variable.value.trim(),
                            type: type.value,
                            ...(useFallback.checked ? { fallback: fallbackValue() } : {}),
                        },
                        'Environment binding',
                        type.value +
                            ' · ' +
                            variable.value.trim() +
                            (useFallback.checked
                                ? ' · With fallback'
                                : row.binding?.fallback
                                  ? ' · Remove fallback'
                                  : '')
                    )
            )
        );
    }
    function expression(row) {
        dialog('Replace PHP expression', row.path);
        modal.append(
            node(
                'p',
                'The existing expression is hidden. Enter one trusted PHP expression without the semicolon. PHP runs when the application loads configuration.'
            )
        );
        const value = node('textarea');
        value.setAttribute('aria-label', 'New PHP expression');
        value.placeholder = "__DIR__ . '/storage'";
        modal.append(value);
        showSettings(
            primaryButton('Review expression', () =>
                reviewChange(
                    'expression',
                    row.path,
                    { value: value.value },
                    'Replace expression',
                    'New PHP expression'
                )
            )
        );
    }
    async function usages(path) {
        const result = await call({ ...base, operation: 'usages', path });
        dialog('Configuration usages', path);
        modal.append(
            node(
                'p',
                result.name +
                    ' · ' +
                    result.matches.length +
                    ' possible references. ' +
                    (result.limited ? 'Scan limit reached. ' : '') +
                    'Quoted keys in PHP and Twig only. Check dynamic lookups separately.'
            )
        );
        grid(modal, result.matches);
        showSettings();
    }
    function structure(row) {
        const path = row.path;
        dialog('Manage setting', path);
        const siblings = children.get(key(path.slice(0, -1)));
        const index = siblings.indexOf(row);
        const line = bar(modal);
        for (const [op, label, disabled] of [
            ['up', 'Move up', !index],
            ['down', 'Move down', index === siblings.length - 1],
        ]) {
            const move = button(label, () => reviewChange(op, path, {}, label, 'Swap adjacent entries'));
            move.disabled = disabled;
            line.append(move);
        }
        const actions = [button('Find usages', () => usages(path))];
        if (row.type === 'array') {
            if (!/^\d+$/.test(path.at(-1))) {
                const target = field(modal, 'New group name');
                for (const op of ['rename', 'duplicate'])
                    actions.push(
                        button(op === 'rename' ? 'Rename group' : 'Duplicate group', () =>
                            reviewChange(
                                op,
                                path,
                                { key: target.value.trim() },
                                op + ' group',
                                target.value.trim() + ' · includes nested values and bindings'
                            )
                        )
                    );
            }
            actions.push(
                dangerButton('Delete group', () =>
                    reviewChange('remove', path, {}, 'Delete group', 'Remove all children')
                )
            );
        }
        showSettings(...actions);
    }
    function controls(row) {
        const line = node('div');
        line.className = 'bar configActions';
        if (row.type === 'array') {
            if (!row.list || !row.value) line.append(button('Add setting', () => edit(row, 'add')));
            if (row.list) line.append(button('Append item', () => edit(row, 'append')));
        } else {
            line.append(
                row.type === 'protected'
                    ? button('Replace', () => replace(row))
                    : row.type === 'expression'
                      ? button('Expression', () => expression(row))
                      : button('Edit', () => edit(row, 'set')),
                button('Bind', () => bind(row))
            );
        }
        if (row.path.length) {
            const more = button('•••', () => structure(row));
            more.setAttribute('aria-label', 'Manage ' + title(row.path));
            more.title = 'Move, find usages or manage group';
            line.append(more);
        }
        return line;
    }
    function label(row, searching) {
        const wrap = node('div');
        wrap.className = 'configBranch';
        const name = title(row.path);
        const id = key(row.path);
        wrap.style.paddingLeft = Math.min(row.path.length, 5) * 10 + 'px';
        if (row.type === 'array' && row.value && !searching) {
            const toggle = button(name, () => {
                if (collapsed.has(id)) collapsed.delete(id);
                else collapsed.add(id);
                redraw();
                Array.from(document.querySelectorAll('#panel .configBranch button'))
                    .find((b) => b.getAttribute('aria-label') === name)
                    ?.focus({ preventScroll: true });
            });
            toggle.setAttribute('aria-label', name);
            toggle.setAttribute('aria-expanded', String(!collapsed.has(id)));
            wrap.append(toggle);
        } else wrap.append(node('span', name));
        const rule = data.rules?.[row.path.join('.')];
        if (rule) {
            const hint = [
                rule.help,
                rule.required !== false ? 'Required' : 'Optional',
                rule.type,
                rule.min != null ? 'Min ' + rule.min : '',
                rule.max != null ? 'Max ' + rule.max : '',
                rule.choices?.join(', '),
            ].filter(Boolean);
            wrap.append(node('small', hint.join(' · ')));
        }
        return wrap;
    }
    function visible(row, query) {
        if (query) return row.path.join('.').toLowerCase().includes(query);
        return !row.path.some((_, i) => collapsed.has(key(row.path.slice(0, i))));
    }
    async function source() {
        const result = await call({ ...base, operation: 'source' });
        dialog('PHP configuration source');
        modal.append(
            node(
                'p',
                'Edit the returned array. Keep masked values and comment markers intact. Use row actions to replace hidden expressions. Apply only trusted PHP. Studio parses changes without executing them.'
            )
        );
        const host = node('div');
        host.className = 'configSource';
        modal.append(host);
        const editor = createEditor(host, () => {});
        editor.open(name, result.source);
        host.querySelector('.cm-content').setAttribute('aria-label', 'PHP configuration source');
        showSettings(
            primaryButton('Review PHP changes', () =>
                review(
                    { ...base, operation: 'saveSource', source: editor.value },
                    'PHP array',
                    'Current source',
                    'Edited source · review PHP before applying'
                )
            )
        );
    }
    function schema() {
        dialog('Configuration schema');
        modal.append(
            node(
                'p',
                'Use dotted setting paths. Each rule needs a type. Add required, min, max, choices or help. Rules are checked before saving.'
            )
        );
        const json = node('textarea');
        json.setAttribute('aria-label', 'Schema JSON');
        json.value = JSON.stringify({ ...data.rules }, null, 2);
        json.placeholder = '{"limit":{"type":"integer","min":1,"help":"Rows per page"}}';
        modal.append(json);
        const candidates = data.rows.filter(
            (r) => r.path.length && (r.binding || !['protected', 'expression'].includes(r.type))
        );
        const paths = candidates.map((r) => r.path.join('.'));
        const path = field(modal, 'Setting path', paths[0] || '');
        const options = node('datalist');
        options.id = 'schemaPaths';
        for (const name of paths) options.append(new Option(name, name));
        path.setAttribute('list', options.id);
        modal.append(options);
        const suggestion = node('small');
        suggestion.setAttribute('role', 'status');
        modal.append(suggestion);
        const limits = bar(modal);
        const minimum = field(limits, 'Minimum', '', null, 'number'),
            maximum = field(limits, 'Maximum', '', null, 'number');
        const choices = field(modal, 'Allowed values');
        choices.placeholder = 'Comma-separated values';
        const help = field(modal, 'Field help');
        const required = field(modal, 'Required setting', true, null, 'checkbox');
        function read() {
            const rules = JSON.parse(json.value);
            if (!rules || typeof rules !== 'object' || Array.isArray(rules))
                throw Error('Enter a JSON object of rules.');
            return rules;
        }
        const find = () => candidates.find((r) => r.path.join('.') === path.value);
        const suggest = () => {
            const row = find(),
                type = row?.binding?.type || row?.type;
            const rule = read()[path.value];
            help.value = rule?.help || '';
            required.checked = rule?.required !== false;
            minimum.value = rule?.min ?? '';
            maximum.value = rule?.max ?? '';
            limits.hidden = !['integer', 'float'].includes(type);
            choices.parentElement.hidden = ['null', 'array'].includes(type);
            choices.value = rule?.choices?.join(', ') || '';
            const recommended = {
                'app.php:env': 'local, testing, staging, production',
                'cache.php:store': 'array, file, database',
                'session.php:store': 'file, array, database',
                'mail.php:transport': 'log, smtp, sendmail, array',
            }[name + ':' + path.value];
            if (!rule && recommended) choices.value = recommended;
            if (!rule && type === 'integer' && /(^|\.)port$/i.test(path.value)) {
                minimum.value = 1;
                maximum.value = 65535;
            }
            suggestion.textContent = row
                ? 'Detected ' +
                  type +
                  (row.binding ? ' from ' + row.binding.name : '') +
                  ' · ' +
                  (rule ? 'Existing rule' : 'Suggested rule')
                : 'Choose an existing setting.';
        };
        path.oninput = path.onchange = run(suggest);
        suggest();
        showSettings(
            button('Update rule', () => {
                const row = find();
                if (!row) throw Error('Choose a setting.');
                const rules = read();
                json.value = JSON.stringify(
                    {
                        ...rules,
                        [path.value]: {
                            ...rules[path.value],
                            type: row.binding?.type || row.type,
                            min: !limits.hidden && minimum.value !== '' ? Number(minimum.value) : undefined,
                            max: !limits.hidden && maximum.value !== '' ? Number(maximum.value) : undefined,
                            choices:
                                !choices.parentElement.hidden && choices.value.trim()
                                    ? choices.value.split(',').map((v) => v.trim())
                                    : undefined,
                            required: required.checked,
                            help: help.value,
                        },
                    },
                    null,
                    2
                );
            }),
            primaryButton('Review schema', () =>
                review(
                    { ...base, operation: 'saveSchema', rules: read() },
                    'Schema rules',
                    'Current schema',
                    'Updated schema'
                )
            )
        );
    }
    async function compare() {
        dialog('Compare configurations');
        const other = field(
            modal,
            'Compare with file',
            '',
            files.filter((f) => f !== name)
        );
        const results = node('div');
        modal.append(results);
        other.onchange = run(async () => {
            const target = other.value;
            const result = await call({ file: target });
            if (other.value !== target) return;
            const compared = new Map(result.rows.map((r) => [key(r.path), r]));
            const display = (r) =>
                !r
                    ? 'Missing'
                    : r.type === 'protected' || r.type === 'expression'
                      ? 'Hidden'
                      : r.type + ' · ' + r.value;
            const changes = [];
            for (const [id, row] of new Map([...byPath, ...compared])) {
                const left = display(byPath.get(id)),
                    right = display(compared.get(id));
                if (left !== right || left === 'Hidden')
                    changes.push({ Setting: title(row.path), Current: left, Compared: right });
            }
            results.replaceChildren(node('p', 'Hidden values cannot be compared here.'));
            grid(results, changes, false);
        });
        showSettings();
        await other.onchange();
    }
    function exportSettings() {
        const entries = data.rows
            .filter((r) => r.path.length && !['protected', 'expression'].includes(r.type))
            .map(({ path, type, value }) => ({ path, type, value: type === 'array' ? '' : value }));
        downloadData(name + '.settings.json', { format: 'studio-config-1', entries });
    }
    function importSettings() {
        dialog('Import settings');
        modal.append(
            node(
                'p',
                'Merge a Studio JSON export. Unlisted settings are preserved. Protected values and PHP expressions are excluded.'
            )
        );
        const upload = field(modal, 'Settings JSON', '', null, 'file');
        upload.accept = '.json';
        showSettings(
            primaryButton('Review import', async () => {
                const source = upload.files[0];
                if (!source || source.size > 2000000) throw Error('Select a settings export up to 2 MB.');
                const doc = JSON.parse(await source.text());
                if (doc.format !== 'studio-config-1' || !Array.isArray(doc.entries))
                    throw Error('Select a Studio settings export.');
                return review(
                    { ...base, operation: 'import', entries: doc.entries },
                    'Import settings',
                    'Current values',
                    doc.entries.length + ' entries'
                );
            })
        );
    }
    const box = node('details');
    box.className = 'configUtilities';
    box.append(node('summary', 'Source, schema and transfer'));
    const tools = bar(
        box,
        button('PHP source', source),
        button('Edit schema', schema),
        button('Find usages', () => usages([])),
        button('Export JSON', exportSettings),
        button('Import JSON', importSettings)
    );
    if (files.length > 1) tools.append(button('Compare files', compare));
    if (name === 'database.php')
        toolbar.prepend(
            primaryButton('Database connections', () => configDatabase(data.rows, base, review, drivers))
        );
    return { box, label, visible, controls };
}

// Connection changes form one reviewed batch. A blank replacement keeps the current credential.
function configDatabase(rows, base, review, drivers) {
    const box = $('settings');
    box.replaceChildren(
        node('h2', 'Database connections'),
        node(
            'p',
            'Build a PDO connection without connecting to a server. Editing a connection retains its existing options.'
        )
    );
    box.append(node('small', 'Available PDO drivers · ' + (drivers.join(', ') || 'None')));
    const connections = rows
        .filter((row) => row.type === 'array' && row.path.length === 2 && row.path[0] === 'connections')
        .map((row) => row.path[1]);
    const pick = field(box, 'Connection', '', ['', ...connections]);
    pick.options[0].textContent = 'New connection';
    const name = field(box, 'Connection name');
    const valid = inlineCheck(
        name,
        /^[a-zA-Z_][a-zA-Z0-9_-]{0,80}$/,
        'Use a connection name beginning with a letter or underscore.'
    );
    const driver = field(box, 'Driver', 'MySQL', ['MySQL', 'PostgreSQL', 'SQLite', 'SQL Server']);
    const address = bar(box);
    const host = field(address, 'Server host', 'localhost');
    const port = field(address, 'Port', '3306', null, 'number');
    const database = field(box, 'Database name');
    const sqlite = field(box, 'SQLite file or :memory:');
    const auth = node('details');
    auth.open = true;
    auth.append(
        node('summary', 'Credentials'),
        node(
            'p',
            'Leave fields blank to keep existing credentials. Use Bind on each setting for environment variables.'
        )
    );
    const username = field(auth, 'New username', '', null, 'password');
    const password = field(auth, 'New password', '', null, 'password');
    for (const control of [username, password]) control.autocomplete = 'new-password';
    box.append(auth);
    const makeDefault = field(box, 'Use as default connection', false, null, 'checkbox');
    const ports = { MySQL: 3306, PostgreSQL: 5432, 'SQL Server': 1433 };
    driver.onchange = () => {
        address.hidden = database.parentElement.hidden = auth.hidden = driver.value === 'SQLite';
        sqlite.parentElement.hidden = !address.hidden;
        port.value = ports[driver.value] || '';
    };
    pick.onchange = () => {
        name.value = pick.value;
        name.readOnly = !!pick.value;
        database.value = sqlite.value = username.value = password.value = '';
        makeDefault.checked = !connections.length;
    };
    driver.onchange();
    pick.onchange();
    const has = (path) => rows.some((r) => JSON.stringify(r.path) === JSON.stringify(path));
    const probeResult = node('p');
    probeResult.setAttribute('role', 'status');
    box.append(probeResult);
    const probe = button('Test saved connection', async () => {
        if (!pick.value) throw Error('Select a saved connection first.');
        if (
            !confirm(
                'Connect to the saved database using its stored credentials? Unsaved changes are ignored.'
            )
        )
            return;
        probeResult.textContent = 'Testing saved connection…';
        try {
            const result = await api('configManager', {
                ...base,
                operation: 'probe',
                connection: pick.value,
            });
            probeResult.textContent = result.driver + ' connected · ' + result.ms + ' ms';
        } catch (error) {
            probeResult.textContent = error.message;
        }
    });
    pick.addEventListener('change', () => {
        probe.disabled = !pick.value;
        probeResult.textContent = '';
    });
    probe.disabled = true;
    showSettings(
        probe,
        primaryButton('Review connection', () => {
            if (!valid()) return;
            const connection = name.value.trim();
            const path = ['connections', connection];
            if (!pick.value && has(path)) throw Error('Select the existing connection to edit it.');
            const steps = [];
            if (!has(['connections']))
                steps.push({ operation: 'add', path: [], key: 'connections', type: 'array', value: '' });
            if (!has(path))
                steps.push({
                    operation: 'add',
                    path: ['connections'],
                    key: connection,
                    type: 'array',
                    value: '',
                });
            const set = (key, value) =>
                steps.push({ operation: 'replaceProtected', path: [...path, key], value });
            if (driver.value === 'SQLite') {
                const file = sqlite.value.trim();
                if (!file || /[\r\n\0]/.test(file)) throw Error('Enter an SQLite file or :memory:.');
                set('dsn', 'sqlite:' + file);
            } else {
                const server = host.value.trim(),
                    db = database.value.trim(),
                    number = Number(port.value);
                if (
                    !/^[a-zA-Z0-9._:\[\]-]+$/.test(server) ||
                    !/^[\w .-]+$/.test(db) ||
                    !Number.isInteger(number) ||
                    number < 1 ||
                    number > 65535
                )
                    throw Error('Enter a host, port from 1 to 65535 and a database name.');
                const dsn = {
                    MySQL: 'mysql:host=' + server + ';port=' + number + ';dbname=' + db + ';charset=utf8mb4',
                    PostgreSQL: 'pgsql:host=' + server + ';port=' + number + ';dbname=' + db,
                    'SQL Server': 'sqlsrv:Server=' + server + ',' + number + ';Database=' + db,
                };
                set('dsn', dsn[driver.value]);
                if (username.value) set('username', username.value);
                if (password.value) set('password', password.value);
            }
            if (makeDefault.checked)
                steps.push({
                    ...(has(['default'])
                        ? { operation: 'set', path: ['default'] }
                        : { operation: 'add', path: [], key: 'default' }),
                    type: 'string',
                    value: connection,
                });
            return review(
                { ...base, operation: 'batch', steps },
                'Database connection',
                pick.value ? 'Replace DSN' : 'New connection',
                driver.value + ' · ' + connection + (makeDefault.checked ? ' · default' : '')
            );
        })
    );
}
