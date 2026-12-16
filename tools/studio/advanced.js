'use strict';
let layerClipboard;
function designSettings(parent, get, remember, preview) {
    const box = node('details');
    box.append(node('summary', 'Theme and breakpoints'));
    parent.append(box);
    const controls = bar(box);
    const specs = [
        ['mode', 'Theme mode', '', ['', 'Light', 'Dark', 'System', 'Inherit']],
        ['font', 'Theme font', 'System', ['System', 'Serif', 'Sans', 'Mono']],
        ['size', 'Base font size', 16],
        ['background', 'Dark background', '#121826'],
        ['ink', 'Dark text', '#e4ebfa'],
        ['accent', 'Dark accent', '#92abff'],
        ['mobile', 'Mobile maximum', 540],
        ['tablet', 'Tablet maximum', 900],
    ];
    const inputs = specs.map(([key, label, value, options]) => {
        const input = field(
            controls,
            label,
            value,
            options,
            options ? 'text' : typeof value === 'number' ? 'number' : 'color'
        );
        if (key === 'mode') input.options[0].textContent = 'Default';
        input.onfocus = remember;
        input.oninput = () => {
            const d = get(),
                obj = ['mobile', 'tablet'].includes(key) ? d : (d.theme ??= {});
            if (!input.value) delete obj[key];
            else obj[key] = input.value;
            preview();
        };
        return () =>
            (input.value = (['mobile', 'tablet'].includes(key) ? get() : get().theme)?.[key] ?? value);
    });
    box.append(
        node(
            'p',
            'Use a layout for shared styles. Extending pages use the layout theme. Choose Inherit for components inside a themed layout.'
        )
    );
    return () => inputs.forEach((update) => update());
}
function layerPosition(el, b, remember, commit) {
    el.draggable = false;
    el.style.cursor = 'move';
    el.style.touchAction = 'none';
    el.ondragstart = (e) => {
        e.stopPropagation();
        e.preventDefault();
    };
    el.addEventListener('pointerdown', (e) => {
        if (
            e.button !== 0 ||
            e.target.closest('button,[contenteditable]') ||
            e.target.closest('[data-block]') !== el
        )
            return;
        e.stopPropagation();
        e.preventDefault();
        const rect = el.parentElement.getBoundingClientRect();
        const start = [e.clientX, e.clientY],
            before = [(100 * el.offsetLeft) / rect.width, (100 * el.offsetTop) / rect.height];
        let changed = false;
        el.setPointerCapture(e.pointerId);
        el.onpointermove = (m) => {
            if (!changed && Math.hypot(m.clientX - start[0], m.clientY - start[1]) < 4) return;
            if (!changed) remember();
            changed = true;
            const offset = (n) => Math.max(0, Math.min(99, Math.round(n)));
            b.x = offset(before[0] + (100 * (m.clientX - start[0])) / rect.width);
            b.y = offset(before[1] + (100 * (m.clientY - start[1])) / rect.height);
            el.style.left = b.x + '%';
            el.style.top = b.y + '%';
        };
        el.onpointercancel = el.onpointerup = () => {
            el.onpointermove = null;
            if (changed) commit();
        };
    });
}

async function mediaManager() {
    const box = article('Media library');
    const { media } = await api('viewLibrary');
    const row = bar(box);
    const existing = field(row, 'Library image', '', ['', ...media.filter((p) => !p.endsWith('.svg'))]);
    const search = field(row,'Filter assets');
    search.oninput=()=>{
        const options=media.filter(path=>!path.endsWith('.svg') && path.toLowerCase().includes(search.value.toLowerCase()));
        existing.replaceChildren(new Option('Choose an image',''),...options.map(path=>new Option(path,path)));
        existing.dispatchEvent(new Event('change'));
    };
    row.append(button('Download asset inventory',()=>downloadData('assets.json',media)));
    const upload = field(row, 'New image', '', null, 'file');
    upload.accept = 'image/png,image/jpeg,image/webp';
    const name = field(row, 'Save under /assets/core/studio/', 'gallery/photo.webp');
    const options = bar(box);
    const crop = field(options, 'Center crop', 'Original', ['Original', 'Square', '16:9', '4:3']);
    const width = field(options, 'Maximum width', 1280, null, 'number');
    const quality = field(options, 'WebP quality', 85, null, 'number');
    const canvas = node('canvas');
    canvas.style.cssText = 'max-width:100%;max-height:340px;display:block;margin:1em auto';
    const status = node('p');
    box.append(canvas, status);
    let img, revision;
    function render() {
        if (!img) return;
        const ratio = { Square: 1, '16:9': 16 / 9, '4:3': 4 / 3 }[crop.value] || img.width / img.height;
        const w = Math.min(img.height * ratio, img.width),
            h = w / ratio;
        canvas.width = Math.max(1, Math.min(3000, +width.value, w));
        canvas.height = Math.max(1, Math.round(canvas.width / ratio));
        if (canvas.height * canvas.width > 6000000) {
            canvas.width = 0;
            throw new Error('Choose a smaller width.');
        }
        canvas
            .getContext('2d')
            .drawImage(
                img,
                (img.width - w) / 2,
                (img.height - h) / 2,
                w,
                h,
                0,
                0,
                canvas.width,
                canvas.height
            );
        status.textContent = canvas.width + ' × ' + canvas.height;
    }
    async function load(src) {
        img = null;
        const next = new Image();
        next.src = src;
        await next.decode();
        img = next;
        render();
    }
    existing.onchange = run(async () => {
        upload.value = '';
        revision = null;
        img = null;
        canvas.width = 0;
        status.textContent = '';
        if (!existing.value) return;
        const data = await api('mediaPreview', { url: existing.value });
        await load(data.src);
        revision = data.revision;
        name.value = existing.value.split('/').pop().split('.')[0] + '-copy.webp';
    });
    upload.onchange = run(async () => {
        const file = upload.files[0];
        if (!file) return;
        existing.value = '';
        revision = null;
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 16000000)
            throw new Error('Choose a JPEG, PNG or WebP up to 16 MB.');
        const reader = new FileReader();
        reader.onload = run(() => load(reader.result));
        reader.readAsDataURL(file);
    });
    crop.onchange = width.onchange = run(render);
    const prefix = '/assets/core/studio/';
    const save = async (move) => {
        if (!img || !canvas.width) throw new Error('Select an image first.');
        if (move && !existing.value.startsWith(prefix)) throw new Error('Only Studio uploads can be moved.');
        if (
            move &&
            !confirm('Move the original file without edits? Existing links must be updated manually.')
        )
            return;
        const data = move
            ? { from: existing.value.slice(prefix.length), revision }
            : { data: canvas.toDataURL('image/png').split(',')[1], quality: +quality.value };
        if (!move && data.data.length > 5333334) throw new Error('Reduce width before uploading.');
        const result = await api('saveMedia', { name: name.value, ...data });
        await tool('Media');
        message('Saved ' + result.url);
    };
    bar(
        box,
        button('Save optimized copy', () => save(false)),
        button('Move original', () => save(true))
    );
    box.append(
        node(
            'p',
            'Use folders in the file name. Saving writes a new WebP immediately. Existing files cannot be overwritten.'
        )
    );
}

function schemaTools(parent, db, module, table) {
    const box = node('details');
    parent.append(box);
    box.append(node('summary', 'Compare schemas and connect tables'));
    const row = bar(box);
    const other = field(
        row,
        'Compare with',
        Object.keys(db.tables).find((n) => n !== table.value) || table.value,
        Object.keys(db.tables)
    );
    const result = node('div');
    box.append(result);
    row.append(
        button('Compare columns', () => {
            const left = db.tables[table.value],
                right = db.tables[other.value];
            const spec = (c) =>
                c
                    ? [c.sql, c.size, c.scale, c.nullable ? 'nullable' : 'required', c.default].join(' ')
                    : 'Missing';
            result.replaceChildren();
            grid(
                result,
                [...new Set([...left, ...right].map((c) => c.name))]
                    .map((column) => ({
                        column,
                        selected: spec(left.find((c) => c.name === column)),
                        compared: spec(right.find((c) => c.name === column)),
                    }))
                    .filter((c) => c.selected !== c.compared),
                false
            );
        })
    );
    const fk = bar(box);
    const key = field(
        fk,
        'Foreign key column',
        '',
        db.tables[table.value].filter((c) => c.name !== 'id').map((c) => c.name)
    );
    key.selectedIndex = 0;
    const target = field(
        fk,
        'References table',
        '',
        Object.keys(db.tables).filter((n) => db.tables[n].some((c) => c.name === 'id'))
    );
    target.selectedIndex = 0;
    const action = field(fk, 'On delete', 'restrict', ['restrict', 'cascade', 'set null']);
    fk.append(
        button('Review foreign key', () =>
            generate({
                kind: 'migration',
                module: module.value,
                table: table.value,
                alter: true,
                operation: 'foreign',
                column: key.value,
                target: target.value,
                onDelete: action.value,
            })
        )
    );
    box.append(
        node(
            'p',
            db.driver === 'sqlite'
                ? 'SQLite needs a table rebuild to add a foreign key. Define it when creating the table.'
                : 'Check matching column types and existing values. The review includes the rollback migration.'
        )
    );
    if (!['mysql', 'pgsql'].includes(db.driver)) fk.hidden = true;
    if (['pgsql', 'mysql'].includes(db.driver)) {
        connectColumns(box, db, table, key, target);
        const types = { int: 'bigint', 'character varying': 'text', integer: 'bigint', smallint: 'integer' };
        const columns = db.tables[table.value].filter(
            (c) =>
                c.name !== 'id' &&
                (db.driver === 'pgsql' || c.plainInteger) &&
                !c.unbounded &&
                Object.hasOwn(types, c.sql)
        );
        if (columns.length) {
            const line = bar(box);
            const select = field(
                line,
                'Widen column',
                '',
                columns.map((c) => c.name)
            );
            select.selectedIndex = 0;
            const target = node('span');
            select.onchange = () => {
                const c = columns[select.selectedIndex];
                target.textContent = c.sql + ' → ' + types[c.sql];
            };
            select.onchange();
            line.append(
                target,
                button('Review type change', () => {
                    const c = columns[select.selectedIndex];
                    return generate({
                        kind: 'migration',
                        module: module.value,
                        table: table.value,
                        alter: true,
                        operation: 'widen',
                        column: c.name,
                        fromType: c.sql,
                        nullable: c.nullable,
                        plainInteger: c.plainInteger,
                        size: c.size,
                        driver: db.driver,
                    });
                })
            );
            box.append(
                node(
                    'p',
                    'Check dependent constraints and update the model separately. Rollback requires values that still fit the previous type.'
                )
            );
        }
    }
}

function runtimePanel(box, path) {
    const output = article('Application preview');
    const row = bar(box);
    const width = field(row, 'Render width', 'Desktop', ['Desktop', 'Tablet', 'Mobile']);
    const watch = field(row, 'Reload on module changes', false, null, 'checkbox');
    const owner = chooseModule(row);
    let timer,
        revision,
        busy = false;
    const frame = node('iframe');
    frame.title = 'Guest application response';
    frame.setAttribute('sandbox', '');
    frame.style.cssText = 'height:460px;width:100%;border:0;background:white';
    width.onchange = () =>
        (frame.style.maxWidth = { Desktop: '100%', Tablet: '768px', Mobile: '375px' }[width.value]);
    const render = async () => {
        if (busy) return;
        busy = true;
        try {
            const response = await api('request', {
                confirm: 'request',
                method: 'GET',
                path: path.value,
                html: true,
            });
            output.replaceChildren(
                node('h2', response.status + ' · ' + response.ms + ' ms · ' + response.type)
            );
            if (response.exception) output.append(node('pre', response.exception));
            if (response.type?.includes('text/html')) {
                frame.srcdoc =
                    "<meta http-equiv=\"Content-Security-Policy\" content=\"default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'\">" +
                    response.body;
                output.append(frame);
            } else output.append(node('pre', response.body));
            if (response.peak) profile(output, response);
            grid(output, response.queries, false);
        } finally {
            busy = false;
        }
    };
    row.append(button('Render guest GET', render));
    box.append(
        node(
            'p',
            'Runs the local application. Scripts, forms and external resources are disabled in the embedded response. Watch repeats GET after module edits.'
        )
    );
    const stop = () => {
        clearInterval(timer);
        watch.checked = false;
        revision = null;
    };
    owner.onchange = path.oninput = stop;
    watch.onchange = run(async () => {
        clearInterval(timer);
        if (!watch.checked) return stop();
        const tick = async () => {
            if (!box.isConnected) return stop();
            try {
                const current = await api('watchModule', { module: owner.value });
                if (revision !== current.hash) {
                    revision = current.hash;
                    await render();
                }
            } catch (e) {
                stop();
                throw e;
            }
        };
        timer = setInterval(run(tick), 2200);
        await tick();
    });
}

async function integrationBuilder() {
    const { sources } = await api('viewLibrary');
    const box = article('JSON endpoint builder');
    responseMapper(box);
    const names = Object.keys(sources);
    box.append(
        node(
            'p',
            'Map a records screen to a new JSON route. Incoming webhooks use POST with normal authentication, CSRF and record permissions. PUT replaces editable fields. Use ?id= for a single record.'
        )
    );
    if (!names.length) {
        box.append(node('p', 'Build a visual records module first.'));
        return;
    }
    reportBuilder(sources);
    const row = bar(box);
    const module = field(row, 'Records module', names[0], names);
    const verb = field(row, 'HTTP operation', 'GET', ['GET', 'POST', 'PUT']);
    const path = field(row, 'Endpoint path');
    const handler = field(row, 'Handler class');
    const rate = field(row, 'Rate limit', '60/1m');
    const mapping = node('div');
    box.append(mapping);
    let inputs;
    const preview = node('pre');
    const responseKey = field(box, 'Returned ID key', 'id');
    const responsePreview = node('pre');
    const getMap = () =>
        Object.fromEntries(inputs.filter((x) => x.include.checked).map((x) => [x.name, x.alias.value]));
    const refresh = () => {
        const example = Object.fromEntries(
            Object.entries(getMap()).map(([key, name]) => [name, key === 'id' ? 1 : 'Example ' + key])
        );
        preview.textContent = JSON.stringify(verb.value === 'GET' ? [example] : example, null, 2);
        const read = verb.value === 'GET';
        responseKey.parentElement.hidden = responsePreview.hidden = read;
        responsePreview.textContent =
            'Success response\n' + JSON.stringify({ [responseKey.value]: 1 }, null, 2);
    };
    const render = () => {
        const src = sources[module.value];
        handler.value = { GET: 'List', POST: 'Receive', PUT: 'Update' }[verb.value] + 'RecordsApi';
        path.value = '/api/' + src.table;
        inputs = Object.keys(src.columns).map((name) => ({ name }));
        if (verb.value === 'GET') inputs.unshift({ name: 'id' });
        mapping.replaceChildren();
        inputs.forEach((x) => {
            const line = bar(mapping);
            x.include = field(line, x.name, true, null, 'checkbox');
            x.alias = field(line, 'JSON key for ' + x.name, x.name);
        });
        refresh();
    };
    module.onchange = verb.onchange = render;
    responseKey.oninput = mapping.oninput = refresh;
    render();
    box.append(
        node('h3', 'Example JSON'),
        preview,
        responsePreview,
        button('Review endpoint', () =>
            generate({
                module: module.value,
                kind: 'mappedApi',
                method: verb.value,
                path: path.value,
                rate: rate.value,
                handler: handler.value,
                mapping: getMap(),
                responseKey: responseKey.value,
            })
        ),
        button('Test in API client', () =>
            tool('API client', {
                path: path.value + (verb.value === 'PUT' ? '?id=1' : ''),
                method: verb.value,
                body: verb.value === 'GET' ? '{}' : preview.textContent,
            })
        )
    );
}

function reportBuilder(sources) {
    const box = article('Scheduled record report');
    const names = Object.keys(sources);
    const row = bar(box);
    const module = field(row, 'Report source', names[0], names);
    const job = field(row, 'Report class', 'DailyReport');
    const column = field(row, 'Match column', '', ['']);
    const value = field(row, 'Match value');
    const describe = node('p');
    module.onchange = () => {
        const src = sources[module.value];
        column.replaceChildren(
            new Option('All records', ''),
            ...Object.keys(src.columns).map((k) => new Option(k, k))
        );
        job.value = src.id + 'Report';
        job.oninput();
    };
    job.oninput = () =>
        (describe.textContent =
            'Counts matching records and publishes studio.' +
            sources[module.value].table +
            '.' +
            job.value +
            '. Configure the LPHP scheduler and queue to run the job.');
    module.onchange();
    const line = bar(box);
    const preset = field(line, 'Frequency', 'Daily', ['Hourly', 'Daily', 'Weekly', 'Custom']);
    const cron = field(line, 'Cron expression', '0 9 * * *');
    preset.onchange = () => {
        cron.value =
            { Hourly: '0 * * * *', Daily: '0 9 * * *', Weekly: '0 9 * * 1' }[preset.value] || cron.value;
    };
    cron.oninput = () => (preset.value = 'Custom');
    const zone = field(line, 'Time zone', Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC');
    const email = field(line, 'Report email (optional)');
    box.append(
        describe,
        button('Review scheduled job', () =>
            generate({
                kind: 'scheduleReport',
                module: module.value,
                job: job.value,
                cron: cron.value,
                zone: zone.value,
                email: email.value,
                column: column.value,
                value: value.value,
            })
        )
    );
}
