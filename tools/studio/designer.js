'use strict';
const libraryKey = 'lphp.moduleTemplates.v1';
function templates() {
    return JSON.parse(localStorage.getItem(libraryKey) || '[]');
}
function updateLibrary(items = templates()) {
    localStorage.setItem(libraryKey, JSON.stringify(items));
    for (const opt of [...$('preset').options]) if (opt.value.startsWith('saved:')) opt.remove();
    for (const item of items) $('preset').add(new Option('Saved · ' + item.title, 'saved:' + item.title));
}
function moduleTemplate() {
    const items = templates();
    const box = $('settings');
    box.replaceChildren(
        node('h2', 'Reusable module templates'),
        node(
            'p',
            'Saved in this browser. New modules start with an empty name and table. Export the blueprint to share it.'
        )
    );
    const name = field(box, 'Template name');
    const save = button('Save current settings', () => {
        const title = name.value.trim();
        if (!title || title.length > 64) throw new Error('Enter a template name up to 64 characters.');
        if (items.some((item) => item.title === title) && !confirm('Replace this saved template?')) return;
        const data = {
            ...draft(),
            module: '',
            table: '',
            slug: '',
            existing: false,
            from: '',
            kind: 'module',
            crud: regeneration || $('crud').checked,
        };
        updateLibrary([...items.filter((item) => item.title !== title), { title, data }]);
        $('preferences').close();
        message('Template saved. Select it under Start from.');
    });
    for (const item of items)
        bar(
            box,
            node('strong', item.title),
            button('Export', () =>
                download(item.title + '.json', new Blob([JSON.stringify(item.data, null, 2)]))
            ),
            button('Remove', () => {
                if (!confirm('Remove ' + item.title + '?')) return;
                updateLibrary(items.filter((other) => other !== item));
                $('preferences').close();
            })
        );
    showSettings(save);
}
function useModuleTemplate(value) {
    const item = templates().find((item) => 'saved:' + item.title === value);
    if (!item) throw new Error('Template unavailable.');
    blueprint(item.data);
    $('preset').value = value;
    $('crud').checked = !!item.data.crud;
    sync();
}
const defaultBlocks = {
    Title: 'Invoice {{number}}',
    Heading: 'Summary',
    Text: 'Prepared for {{customer.name}}',
    Columns: 'Bill to\n{{customer.name}}',
    Divider: '',
    Table: 'description, quantity, amount',
    Callout: 'Total due · {{total}}',
    Link: 'View invoices',
    Image: 'Company logo',
    Badge: 'Featured',
    Quote: 'Customer feedback',
    List: '{{item.description}} · {{item.amount}}',
    Menu: '',
    Container: '',
    Chart: '',
    Metric: '{{count}} records',
    Component: '',
    Require: '',
    Block: '',
};
function designBlock(type) {
    return {
        type,
        text: defaultBlocks[type],
        ...(type === 'Menu' ? { links: [{ label: 'Home', url: '/' }] } : {}),
        ...(type === 'Container'
            ? { children: [], flow: 'Grid', space: '16' }
            : type === 'Chart'
              ? { labelKey: 'description', valueKey: 'amount', max: '1000', source: 'rows' }
              : {}),
        right: 'Due date\n{{due}}',
        url: type === 'Image' ? '/images/logo.png' : '/invoices',
        align: 'left',
    };
}
async function viewDesigner(option) {
    const header = article('Template builder');
    header.className = 'designHeader';
    const library = await api('viewLibrary');
    if (!header.isConnected) return;
    const projectRoot = '@templates';
    function destination(parent, selected) {
        const input = field(parent, 'Destination', selected, [projectRoot, ...project.modules]);
        input.options[0].textContent = 'Project · templates/';
        for (const opt of [...input.options].slice(1)) opt.textContent = 'Module · ' + opt.value;
        return input;
    }
    const barTop = bar(header),
        module = destination(barTop, option?.module || projectRoot);
    const open = field(barTop, 'Design', '', []);
    const folder = field(barTop, 'Folder', '');
    folder.placeholder = 'admin/dark';
    const folders = node('datalist');
    folders.id = 'viewFolders';
    folder.setAttribute('list', folders.id);
    header.append(folders);
    const name = field(barTop, 'View name', 'summary');
    const engine = engineField(barTop, 'View engine');
    let originalEngine = '';
    const fullName = () => (folder.value.trim() ? folder.value.trim() + '/' : '') + name.value.trim();
    const reference = () =>
        (module.value === projectRoot ? '' : '@' + project.ids[module.value] + '/') + fullName();
    const reviewButton = button('Review PHP view', () =>
        generate({
            kind: 'design',
            module: module.value,
            name: fullName(),
            engine: engine.value,
            design,
            revision: open.value === fullName() ? revision : '',
            page: module.value === projectRoot ? '' : route.value.trim(),
        })
    );
    reviewButton.className = 'primary';
    barTop.append(reviewButton);
    const route = field(header, 'Optional new GET page · requires sign-in');
    route.placeholder = '/billing/summary';
    const description = node('p');
    header.append(description);
    const structure = bar(header);
    const kind = field(structure, 'Template type', 'Page', ['Page', 'Layout', 'Header', 'Footer', 'Partial']);
    const parentLayout = field(structure, 'Extend layout', '', []);
    const topView = field(structure, 'Header view', '', []);
    const bottomView = field(structure, 'Footer view', '', []);
    const hint = node('p');
    header.append(hint);
    function namedBlock() {
        const names = design.blocks.filter((b) => b.type === 'Block').map((b) => b.name);
        let name = 'content';
        for (let i = 1; names.includes(name); i++) name = 'section' + i;
        return { type: 'Block', name, text: '' };
    }
    kind.onchange = run(() => {
        if (kind.value !== 'Layout' && design.blocks.some((b) => b.type === 'Block')) {
            kind.value = 'Layout';
            throw new Error('Remove the named layout blocks before changing template type.');
        }
        remember();
        trail = [];
        selected = design.blocks.length ? 0 : -1;
        design.kind = kind.value;
        delete design.extends;
        delete design.header;
        delete design.footer;
        if (kind.value === 'Layout') {
            design.blocks.push(namedBlock());
            selected = design.blocks.length - 1;
        }
        design.partial = ['Header', 'Footer', 'Partial'].includes(kind.value);
        draw();
    });
    for (const [key, el] of [
        ['extends', parentLayout],
        ['header', topView],
        ['footer', bottomView],
    ]) {
        el.onchange = () => {
            remember();
            design[key] = el.value;
            draw();
        };
    }
    function showStructure() {
        kind.value = design.kind || 'Page';
        const layout = !trail.length && kind.value === 'Layout';
        for (const [key, el, role] of [
            ['extends', parentLayout, 'Layout'],
            ['header', topView, 'Header'],
            ['footer', bottomView, 'Footer'],
        ]) {
            el.parentElement.hidden = key === 'extends' ? !['Page', 'Layout'].includes(kind.value) : !layout;
            if (el.parentElement.hidden) continue;
            const refs = library.views
                .filter(
                    (v) =>
                        v.ref !== reference() &&
                        (v.kind === role || (role !== 'Layout' && v.kind !== 'Layout'))
                )
                .sort((a, b) => Number(b.kind === role) - Number(a.kind === role))
                .map((v) => v.ref);
            if (design[key] && !refs.includes(design[key])) refs.unshift(design[key]);
            el.replaceChildren(
                new Option(key === 'extends' ? 'No parent layout' : 'None', ''),
                ...refs.map((ref) => new Option(ref, ref))
            );
            el.value = design[key] || '';
        }
        const option = pick.querySelector('option[value="Block"]');
        option.hidden = option.disabled = !layout;
        if (!layout && pick.value === 'Block') pick.value = 'Text';
        hint.textContent = layout
            ? 'Place a Block where page content belongs. Keep content and add named blocks such as sidebar or banner.'
            : design.extends
              ? 'Choose a layout block in Properties for each item. The preview includes the shared header and footer.'
              : kind.value === 'Page'
                ? 'Save a Layout to reuse it across pages, or create a complete set with New template set.'
                : 'Save this view, then select it in a layout or insert it with Require.';
    }
    const connections = node('details');
    connections.append(node('summary', 'Use a saved view in a module'));
    header.append(connections);
    if (project.modules.length && library.views.length) {
        const row = bar(connections);
        const owner = chooseModule(row);
        const saved = field(
            row,
            'Saved view',
            library.views[0].ref,
            library.views.map((v) => v.ref)
        );
        const pageName = field(row, 'Page name', '');
        const path = field(row, 'New signed-in GET path');
        path.placeholder = '/dashboard';
        row.append(
            button('Review page', () =>
                generate({
                    kind: 'viewPage',
                    module: owner.value,
                    reference: saved.value,
                    name: pageName.value.trim(),
                    page: path.value.trim(),
                })
            )
        );
        const snippet = node('pre');
        connections.append(snippet);
        saved.onchange = () => {
            pageName.value = saved.value.replace(/^@[^/]+\//, '');
            snippet.textContent = "$view->render('" + saved.value + "', $data)";
        };
        saved.onchange();
    } else connections.hidden = true;
    templatePackages(header, module, open, projectRoot);
    const board = node('div');
    board.className = 'viewStudio';
    panel.append(board);
    const rail = article('Blocks', board),
        sheet = article('', board),
        inspector = article('Properties', board);
    const pick = field(rail, 'Insert block', 'Text', Object.keys(defaultBlocks));
    rail.append(
        button('＋ Add block', () => {
            remember();
            const block = pick.value === 'Block' ? namedBlock() : designBlock(pick.value);
            if (['Component', 'Require'].includes(block.type))
                block.reference = library.views.find((v) => v.ref !== reference())?.ref || '';
            items().splice(selected + 1, 0, block);
            selected++;
            draw();
        })
    );
    const list = node('div');
    list.className = 'blockList';
    rail.append(list);
    const controls = bar(sheet);
    const size = field(controls, 'Preview', 'Desktop', ['Desktop', 'Tablet', 'Mobile']);
    const pixels = field(controls, 'Custom width (px)', '', null, 'number');
    pixels.min = 240;
    pixels.max = 2560;
    pixels.onchange = preview;
    const snap = field(controls, 'Resize grid', 'Free', ['Free', '4 columns', '8 columns', '12 columns']);
    const guides = field(controls, 'Alignment guides', false, null, 'checkbox');
    const density = field(controls, 'Spacing', 'Comfortable', ['Comfortable', 'Compact']);
    const color = field(controls, 'Accent', '#3455cf', null, 'color');
    const themePanel = node('details');
    themePanel.append(node('summary', 'Page styles'));
    sheet.append(themePanel);
    const linkPalette = field(themePanel, 'Link project palette', false, null, 'checkbox');
    linkPalette.onchange = () => {
        remember();
        design.projectPalette = linkPalette.checked;
        preview();
    };
    const styles = bar(themePanel);
    const width = field(styles, 'Max width', 960, [640, 960, 1200, 1600]);
    const background = field(styles, 'Background', '#ffffff', null, 'color');
    const ink = field(styles, 'Text color', '#182b45', null, 'color');
    const partial = field(themePanel, 'Component without page padding', false, null, 'checkbox');
    for (const [key, input] of Object.entries({
        width,
        background,
        ink,
        partial,
    }))
        input.onchange = () => {
            remember();
            design[key] =
                input === partial ? input.checked : input === width ? Number(input.value) : input.value;
            preview();
        };
    const canvas = node('div');
    canvas.className = 'viewCanvas';
    const ruler = node('div');
    ruler.className = 'studioRuler';
    ruler.hidden = true;
    sheet.append(ruler, canvas);
    const updateGuides = () => {
        ruler.hidden = !guides.checked;
        const count = parseInt(snap.value) || 10;
        ruler.replaceChildren(
            ...Array.from({ length: count }, (_, i) => node('span', Math.round((i * 100) / count) + '%'))
        );
        ruler.style.maxWidth = canvas.style.maxWidth;
        canvas.style.setProperty('--guide-size', 100 / count + '%');
        canvas.classList.toggle('guided', guides.checked);
    };
    guides.onchange = snap.onchange = updateGuides;
    const feedback = node('p');
    sheet.append(feedback);
    const sample = node('textarea');
    sample.setAttribute('aria-label', 'Sample data');
    sample.rows = 11;
    sample.value = JSON.stringify(
        {
            count: 2,
            number: 'INV-204',
            customer: { name: 'Northwind Studio' },
            due: '15 Jan',
            total: '$480',
            rows: [
                { description: 'Design', quantity: 2, amount: 360 },
                { description: 'Hosting', quantity: 1, amount: 120 },
            ],
        },
        null,
        2
    );
    const details = node('details');
    details.append(node('summary', 'Sample data · preview only'), sample);
    sheet.append(details);
    const modelPanel = node('details');
    modelPanel.append(node('summary', 'Model fields'));
    sheet.append(modelPanel);
    const models = Object.keys(library.models);
    const model = field(modelPanel, 'Source model', '', ['', ...models]);
    model.options[0].textContent = 'Choose a model';
    const attributes = node('div'),
        mapping = node('pre');
    modelPanel.append(attributes, mapping);
    function modelFields() {
        model.value = design.model || '';
        attributes.replaceChildren();
        const fields = library.models[model.value] || [];
        const used = design.fields || [];
        for (const key of fields) {
            const input = field(attributes, key, used.includes(key), null, 'checkbox');
            input.onchange = () => {
                remember();
                design.fields = input.checked ? [...used, key] : used.filter((k) => k !== key);
                modelFields();
            };
        }
        mapping.textContent = used.length
            ? "$data['record'] = [\n" +
              used.map((key) => "    '" + key + "' => $model->attribute('" + key + "'),").join('\n') +
              "\n];\nreturn $templates->render('" +
              reference() +
              "', $data);"
            : 'Select fields to generate a handler mapping. Use only fields the viewer may see.';
        if (used.length)
            attributes.append(
                button('Insert selected fields', () => {
                    const data = JSON.parse(sample.value);
                    data.record ||= {};
                    for (const key of used) data.record[key] ??= 'Sample ' + key;
                    sample.value = JSON.stringify(data, null, 2);
                    remember();
                    items().splice(++selected, 0, {
                        ...designBlock('Text'),
                        text: used.map((key) => key + ' · {{record.' + key + '}}').join('\n'),
                    });
                    draw();
                })
            );
    }
    model.onchange = () => {
        remember();
        design.model = model.value;
        design.fields = [];
        modelFields();
    };
    if (!models.length)
        modelPanel.append(
            node('p', 'Add a module Model class to discover its fields. You can still use sample data.')
        );
    let design,
        initialDesign,
        selected = 0,
        revision = '',
        drag = -1,
        seq = 0,
        timer;
    const history = [],
        future = [];
    let trail = [];
    const items = (path = trail) => path.reduce((rows, i) => rows[i].children, design.blocks);
    const journal = builderJournal(
        header,
        library.workspace,
        'template',
        () => module.value + '/' + open.value + '/' + revision,
        () => ({ design, engine: engine.value, folder: folder.value, name: name.value }),
        (data) => {
            remember();
            design = data.design;
            engine.value = data.engine;
            if (!open.value) {
                folder.value = data.folder;
                name.value = data.name;
            }
            trail = [];
            selected = design.blocks.length ? 0 : -1;
            draw();
        },
        () => ({ page: 'Templates', option: { module: module.value, view: open.value } })
    );
    for (const root of [header, board]) {
        for (const event of ['input', 'change', 'drop', 'click'])
            root.addEventListener(event, journal.schedule);
    }
    const locationBar = bar(rail);
    function enter(path, index) {
        trail = path;
        selected = index;
        draw();
    }
    function dropLayer(from, target, inside = false) {
        if (!Array.isArray(from)) return;
        const source = items(from.slice(0, -1)),
            index = from.at(-1),
            layer = source[index];
        if (!layer || layer.locked || target.slice(0, from.length).join('.') === from.join('.')) return;
        const path = inside ? target : target.slice(0, -1);
        if (layer.type === 'Block' && path.length) return;
        const destination = items(path);
        remember();
        source.splice(index, 1);
        const pos = inside ? destination.length : Math.min(target.at(-1), destination.length);
        destination.splice(pos, 0, layer);
        if (
            path.length >= from.length &&
            items(path.slice(0, from.length - 1)) === source &&
            path[from.length - 1] > index
        )
            path[from.length - 1]--;
        enter(path, pos);
    }
    function interactive(el, path, inside) {
        el.draggable = true;
        el.onclick = (e) => {
            e.stopPropagation();
            e.preventDefault();
            if (el.classList.contains('chosen')) return;
            enter(path.slice(0, -1), path.at(-1));
        };
        el.ondragstart = (e) => {
            e.stopPropagation();
            drag = path;
            e.dataTransfer.setData('text/plain', path.join('.'));
        };
        el.ondragover = (e) => e.preventDefault();
        el.ondrop = (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropLayer(drag, path, inside);
            drag = null;
        };
        el.ondragend = () => (drag = null);
    }
    const dataPanel = node('details');
    dataPanel.append(node('summary', 'Record data and dependencies'));
    sheet.append(dataPanel);
    const source = field(dataPanel, 'Record source', '', ['', ...Object.keys(library.sources)]);
    const deps = node('p');
    dataPanel.append(
        button('Generate sample rows', () => {
            const columns = library.sources[source.value]?.columns;
            if (!columns) throw new Error('Choose a record source.');
            const rows = builderSamples(columns);
            sample.value = JSON.stringify(
                { ...JSON.parse(sample.value), rows, record: rows[0], count: rows.length, page: 1 },
                null,
                2
            );
            preview();
        }),
        deps
    );
    source.onchange = () => {
        remember();
        design.sourceModule = source.value;
        draw();
    };
    const audit = node('details');
    sheet.append(audit);
    const joined = field(dataPanel, 'Preview other open drafts', false, null, 'checkbox');
    const routePreview = field(dataPanel, 'Preview path');
    routePreview.placeholder = '/invoices';
    routePreview.onchange = () => {
        remember();
        design.previewPath = routePreview.value.trim();
        preview();
    };
    const persona = field(dataPanel, 'Sample role', 'Default', ['Default', 'Reader', 'Editor', 'Guest']);
    joined.onchange = persona.onchange = () => preview();
    const live = button('Load local records', async () => {
        const current = source.value;
        const config = library.sources[current];
        if (!config) throw new Error('Choose a record source first.');
        const data = await api('database', { table: config.table, page: 0 });
        if (source.value !== current) return;
        const rows = data.rows.map((row) =>
            Object.fromEntries(
                Object.entries(row).filter(([key]) => Object.hasOwn(config.columns, key) || key === 'id')
            )
        );
        sample.value = JSON.stringify({ rows, count: rows.length, page: 1, record: rows[0] || {} }, null, 2);
        state.value = 'Current';
        preview();
    });
    dataPanel.append(
        live,
        node(
            'p',
            'Reads up to 25 rows from the local development database. The selected sample role changes preview data only. Sample records stay out of saved designs.'
        )
    );
    const code = node('details'),
        codeText = node('pre');
    const blueprint = node('textarea');
    blueprint.rows = 14;
    blueprint.setAttribute('aria-label', 'Design JSON');
    const edit = button('Edit design JSON', () => {
        blueprint.value = JSON.stringify(design, null, 2);
        blueprint.hidden = applyDesign.hidden = false;
    });
    const applyDesign = button('Update canvas', async () => {
        const next = JSON.parse(blueprint.value);
        if (!Array.isArray(next?.blocks)) throw new Error('Design JSON must have a blocks array.');
        await api('designSource', { design: next, engine: engine.value });
        remember();
        design = next;
        trail = [];
        selected = design.blocks.length ? 0 : -1;
        blueprint.hidden = applyDesign.hidden = true;
        draw();
        journal.schedule();
    });
    blueprint.hidden = applyDesign.hidden = true;
    code.append(node('summary', 'Generated source'), codeText, edit, blueprint, applyDesign);
    code.append(
        node(
            'p',
            'Edit the structured design to update the canvas. Generated PHP and Twig remain read-only here.'
        )
    );
    const duo = node('div');
    canvas.before(duo);
    const viewport = node('div');
    viewport.style.overflow = 'auto';
    viewport.append(canvas);
    duo.append(viewport, code);
    controls.append(button('Split source', () => {
        code.open = duo.classList.toggle('studioSplit');
        preview();
    }));
    code.ontoggle = () => {
        if (code.open) preview();
    };
    const state = field(controls, 'Sample state', 'Current', ['Current', 'Empty', 'Loading', 'Error']);
    state.onchange = () => preview();
    function sampleData() {
        const data = JSON.parse(sample.value);
        if (persona.value !== 'Default')
            Object.assign(data, {
                role: persona.value,
                canEdit: persona.value === 'Editor',
                signedIn: persona.value !== 'Guest',
            });
        if (state.value === 'Current') return data;
        return {
            ...data,
            rows: [],
            record: {},
            count: 0,
            empty: state.value === 'Empty',
            loading: state.value === 'Loading',
            error: state.value === 'Error' ? 'Unable to load records' : '',
        };
    }
    function dependencies() {
        const refs = new Set([design.header, design.footer, design.extends].filter(Boolean));
        function visit(rows) {
            for (const b of rows) {
                if (b.reference) refs.add(b.reference);
                Object.values(b.slots || {}).forEach((r) => refs.add(r));
                if (b.children) visit(b.children);
            }
        }
        visit(design.blocks);
        const used = library.views.filter((v) => v.uses.includes(reference())).map((v) => v.ref);
        deps.textContent =
            'Includes · ' + ([...refs].join(', ') || 'None') + ' / Used by · ' + (used.join(', ') || 'None');
    }
    function snapshot() {
        return structuredClone({ design, selected, trail });
    }
    function remember() {
        history.push(snapshot());
        if (history.length > 60) history.shift();
        future.length = 0;
    }
    function travel(stack, other) {
        if (!stack.length) return;
        other.push(snapshot());
        ({ design, selected, trail } = stack.pop());
        draw();
    }
    const undo = button('Undo', () => travel(history, future)),
        redo = button('Redo', () => travel(future, history));
    bar(rail, undo, redo);
    header.append(contextualHelp());
    builderKeys = { review: reviewButton, undo, redo };
    function move(from, to) {
        if (items()[from]?.locked || from < 0 || to < 0 || to >= items().length || from === to) return;
        remember();
        items().splice(to, 0, items().splice(from, 1)[0]);
        selected = to;
        draw();
    }
    function guide() {
        const base = module.value === projectRoot ? 'templates/' : 'modules/' + module.value + '/Templates/';
        const converting = originalEngine && originalEngine !== engine.value && open.value === fullName();
        const label = engine.value === 'twig' ? 'Twig' : 'PHP';
        reviewButton.textContent = converting ? 'Convert to ' + label : 'Review ' + label + ' view';
        description.textContent =
            base +
            fullName() +
            '.' +
            engine.value +
            " · $view->render('" +
            reference() +
            "', $data)" +
            (converting
                ? ' · Applying removes the previous .' + originalEngine + ' file and keeps a backup.'
                : '');
        modelFields();
    }
    const renderPreview = (page = design) =>
        api('renderDesign', {
            design: page,
            sample: sampleData(),
            drafts: joined.checked ? [...linkedDesigns.values()].filter((d) => d.ref !== reference()) : [],
        });
    header.tabIndex = board.tabIndex = -1;
    for (const area of [header, board])
        area.addEventListener('keydown', (e) => {
            if (!(e.ctrlKey || e.metaKey) || e.altKey) return;
            const key = e.key.toLowerCase();
            if (key === 's') {
                e.preventDefault();
                reviewButton.click();
                return;
            }
            if (e.target.matches('input,textarea,select') || e.target.isContentEditable) return;
            if (key === 'z' || key === 'y') {
                e.preventDefault();
                if (key === 'y' || e.shiftKey) travel(future, history);
                else travel(history, future);
                journal.schedule();
            }
        });
    structure.append(
        button('Full preview', async () => {
            const { html } = await renderPreview();
            const dialog = node('dialog');
            dialog.className = 'designPreview';
            dialog.setAttribute('aria-label', 'Full preview');
            const toolbar = bar(dialog);
            const device = field(toolbar, 'Viewport', size.value, ['Desktop', 'Tablet', 'Mobile']);
            toolbar.append(button('Close preview', () => dialog.close()));
            const surface = node('div');
            surface.className = 'viewCanvas';
            const root = surface.attachShadow({ mode: 'open' });
            root.innerHTML = html;
            const back = button('Back to design', () => {
                root.innerHTML = html;
                showMedia(root);
                back.disabled = true;
                notice.textContent = '';
            });
            back.disabled = true;
            const notice = node('p');
            toolbar.append(back);
            dialog.append(notice);
            root.addEventListener(
                'click',
                run(async (e) => {
                    e.preventDefault();
                    const href = e.target.closest('a')?.getAttribute('href');
                    if (!href) return;
                    const matches = library.views.filter((v) => v.path === href);
                    if (matches.length !== 1) {
                        notice.textContent = 'Set a unique Preview path for ' + href + ' on a saved design.';
                        return;
                    }
                    const result = await renderPreview({
                        partial: true,
                        blocks: [{ type: 'Component', reference: matches[0].ref }],
                    });
                    notice.textContent = href;
                    root.innerHTML = result.html;
                    showMedia(root);
                    back.disabled = false;
                })
            );
            device.onchange = () => {
                surface.dataset.device = device.value;
                surface.style.maxWidth =
                    device.value === 'Mobile' ? '360px' : device.value === 'Tablet' ? '768px' : '100%';
            };
            device.onchange();
            dialog.append(surface);
            header.append(dialog);
            dialog.onclose = () => dialog.remove();
            dialog.showModal();
            showMedia(root);
        })
    );
    const thumbnails = new Map();
    function mediaBrowser(block) {
        const dialog = node('dialog');
        dialog.setAttribute('aria-label', 'Browse images');
        const tools = bar(dialog);
        const query = field(tools, 'Find images');
        const favorites = field(tools, 'Favorites only', false, null, 'checkbox');
        const key = 'studio.media.' + library.workspace;
        const saved = new Set(JSON.parse(localStorage.getItem(key) || '[]'));
        const gallery = node('div');
        gallery.className = 'mediaGrid';
        let offset = 0;
        const prev = button('Previous', () => {
            offset -= 12;
            refresh();
        });
        const next = button('Next', () => {
            offset += 12;
            refresh();
        });
        tools.append(
            prev,
            next,
            button('Close library', () => dialog.close())
        );
        function refresh() {
            const urls = library.media.filter(
                (url) =>
                    (!favorites.checked || saved.has(url)) &&
                    url.toLowerCase().includes(query.value.toLowerCase())
            );
            gallery.replaceChildren();
            if (!urls.length)
                gallery.append(node('p', 'No matching images. Add images to a local assets folder.'));
            offset = Math.min(offset, Math.max(0, Math.floor((urls.length - 1) / 12) * 12));
            prev.disabled = offset === 0;
            next.disabled = offset + 12 >= urls.length;
            for (const url of urls.slice(offset, offset + 12)) {
                const card = node('div');
                const image = node('div', 'Preview unavailable');
                image.dataset.media = url;
                const pick = button(url, () => {
                    remember();
                    block.url = url;
                    dialog.close();
                    draw();
                    journal.schedule();
                });
                const star = button(saved.has(url) ? '★ Favorite' : '☆ Favorite', () => {
                    if (saved.has(url)) saved.delete(url);
                    else saved.add(url);
                    localStorage.setItem(key, JSON.stringify([...saved]));
                    refresh();
                });
                card.append(image, pick, star);
                gallery.append(card);
            }
            showMedia(gallery);
        }
        query.oninput = favorites.onchange = () => {
            offset = 0;
            refresh();
        };
        dialog.append(gallery);
        header.append(dialog);
        dialog.onclose = () => dialog.remove();
        dialog.showModal();
        refresh();
    }
    async function showMedia(root) {
        for (const el of root.querySelectorAll('[data-media]')) {
            const url = el.dataset.media;
            if (!library.media.includes(url) || url.endsWith('.svg')) continue;
            if (!el.isConnected) return;
            if (thumbnails.size >= 24) thumbnails.delete(thumbnails.keys().next().value);
            if (!thumbnails.has(url))
                thumbnails.set(
                    url,
                    api('mediaPreview', { url }).catch(() => null)
                );
            const data = await thumbnails.get(url);
            if (data) {
                const img = node('img');
                img.src = data.src;
                img.alt = el.textContent;
                img.style.maxWidth = '100%';
                el.replaceWith(img);
            }
        }
    }
    function preview() {
        dependencies();
        if (revision && open.value && fullName() === open.value) {
            if (initialDesign === JSON.stringify(design)) linkedDesigns.delete(reference());
            else
                linkedDesigns.set(reference(), {
                    ref: reference(),
                    design: structuredClone(design),
                    revision,
                });
        }
        designAudit(audit, design);
        const custom = pixels.value && Math.min(2560, Math.max(240, Number(pixels.value)));
        canvas.dataset.device = custom ? (custom <= (design.mobile || 540) ? 'Mobile' : custom <= (design.tablet || 900) ? 'Tablet' : 'Desktop') : size.value;
        canvas.style.width = custom ? custom + 'px' : '';

        const ticket = ++seq;
        canvas.style.maxWidth =
            custom ? custom + 'px' : size.value === 'Mobile' ? '360px' : size.value === 'Tablet' ? '768px' : '100%';
        updateGuides();
        clearTimeout(timer);
        timer = setTimeout(async () => {
            try {
                if (code.open) {
                    const result = await api('designSource', { design, engine: engine.value });
                    if (ticket !== seq) return;
                    codeText.textContent = result.source;
                }
                const { html } = await renderPreview();
                if (ticket !== seq) return;
                const root = canvas.shadowRoot || canvas.attachShadow({ mode: 'open' });
                root.innerHTML =
                    '<style>:host(.guided)::after{content:"";position:absolute;inset:0;pointer-events:none;background:linear-gradient(90deg,#3262eb66 1px,transparent 1px);background-size:var(--guide-size) 100%;z-index:5}.layerResize::before{content:"↔"}[data-block]{cursor:pointer;position:relative;outline-offset:4px}[data-block]:hover{outline:1px dashed #426ce3}[data-block].chosen{outline:2px solid #426ce3}</style>' +
                    html;
                root.onclick = (e) => e.preventDefault();
                for (const el of root.querySelectorAll('[data-block]')) {
                    const path = el.dataset.block.split('.').map(Number);
                    el.classList.toggle('chosen', path.join('.') === [...trail, selected].join('.'));
                    const layer = items(path.slice(0, -1))[path.at(-1)];
                    interactive(el, path, layer.type === 'Container');
                    const parent = path.length > 1 ? items(path.slice(0, -2))[path.at(-2)] : null;
                    el.oncontextmenu = (e) => {
                        e.stopPropagation();
                        e.preventDefault();
                        enter(path.slice(0, -1), path.at(-1));
                        const menu = node('dialog');
                        const act = (name, fn) =>
                            button(name, () => {
                                menu.close();
                                fn();
                            });
                        bar(
                            menu,
                            act('Copy layer', () => (layerClipboard = structuredClone(layer))),
                            act('Paste after', pasteLayer),
                            act(layer.locked ? 'Unlock' : 'Lock', () => {
                                remember();
                                layer.locked = !layer.locked;
                                draw();
                                journal.schedule();
                            }),
                            act('Close', () => {})
                        );
                        menu.onclose = () => menu.remove();
                        header.append(menu);
                        menu.showModal();
                    };
                    if (layer.locked) {
                        el.draggable = false;
                        continue;
                    }
                    if (parent?.flow === 'Free')
                        layerPosition(el, layer, remember, () => {
                            draw();
                            journal.schedule();
                        });
                    canvasEditing(
                        el,
                        layer,
                        el.classList.contains('chosen'),
                        remember,
                        () => {
                            draw();
                            journal.schedule();
                        },
                        size,
                        () => parseInt(snap.value) || 0
                    );
                }
                await showMedia(root);
                if (ticket !== seq) return;
                feedback.textContent = design.blocks.length
                    ? 'Drag blocks to reorder, or use the arrow buttons.'
                    : 'Insert a block to begin.';
            } catch (error) {
                if (ticket === seq) {
                    canvas.shadowRoot?.replaceChildren();
                    codeText.textContent = error.message;
                    feedback.textContent = error.message;
                }
            }
        }, 100);
    }
    const refreshTheme = designSettings(header, () => design, remember, preview);
    function pasteLayer() {
        if (!layerClipboard) throw new Error('Copy a layer first.');
        if (layerClipboard.type === 'Block' && trail.length) throw new Error('Paste a block into a layout.');
        remember();
        const next = structuredClone(layerClipboard);
        if (next.type === 'Block') next.name = namedBlock().name;
        items().splice(++selected, 0, next);
        draw();
        journal.schedule();
    }
    function draw() {
        refreshTheme();
        routePreview.value = design.previewPath || '';
        showStructure();
        width.value = design.width || 960;
        background.value = design.background || '#ffffff';
        ink.value = design.ink || '#182b45';
        partial.checked = !!design.partial;
        linkPalette.checked = !!design.projectPalette;
        density.value = design.density;
        color.value = design.accent;
        list.replaceChildren();
        source.value = design.sourceModule || '';
        locationBar.replaceChildren(
            node('strong', trail.length ? 'Layers / ' + trail.map((i) => i + 1).join('.') : 'Layers')
        );
        locationBar.append(button('Paste layer', pasteLayer));
        if (trail.length)
            locationBar.append(
                button('Up one level', () => enter(trail.slice(0, -1), trail.at(-1))),
                button('Move out', () => {
                    if (selected < 0 || items()[selected]?.locked) return;
                    remember();
                    const [item] = items().splice(selected, 1);
                    const pos = trail.pop() + 1;
                    items().splice(pos, 0, item);
                    selected = pos;
                    draw();
                })
            );
        items().forEach((b, i) => {
            const row = node(
                'button',
                i +
                    1 +
                    ' · ' +
                    b.type +
                    (b.type === 'Block'
                        ? ' · ' + b.name
                        : b.type === 'Container'
                          ? ' (' + b.children.length + ')'
                          : '')
            );
            row.classList.toggle('selected', i === selected);
            interactive(row, [...trail, i], b.type === 'Container');
            list.append(row);
        });
        const b = items()[selected];
        inspector.replaceChildren(node('h2', b?.type || 'Properties'));
        if (b) {
            const extra = bar(
                inspector,
                button('Copy layer', () => {
                    layerClipboard = structuredClone(b);
                    message('Layer copied');
                })
            );
            for (const [key, label] of [
                ['locked', 'Lock position'],
                ['invisible', 'Hide layer'],
                ['accentText', 'Theme accent text'],
            ]) {
                const check = field(extra, label, b[key], null, 'checkbox');
                check.onchange = () => {
                    remember();
                    b[key] = check.checked;
                    draw();
                    journal.schedule();
                };
            }
            bar(
                inspector,
                button('↑', () => move(selected, selected - 1)),
                button('↓', () => move(selected, selected + 1)),
                button('Copy', () => {
                    remember();
                    const copy = structuredClone(b);
                    if (copy.type === 'Block') copy.name = namedBlock().name;
                    items().splice(selected + 1, 0, copy);
                    selected++;
                    draw();
                }),
                button('Delete', () => {
                    remember();
                    items().splice(selected, 1);
                    selected = Math.min(selected, items().length - 1);
                    draw();
                })
            );
            function bind(key, label, options) {
                const el = options ? field(inspector, label, b[key], options) : node('textarea');
                if (!options) {
                    const wrap = node('label', label);
                    el.value = b[key] || '';
                    el.rows = key === 'text' || key === 'right' ? 4 : 1;
                    wrap.append(el);
                    inspector.append(wrap);
                }
                if (options && !b[key]) el.selectedIndex = 0;
                el.onfocus = remember;
                el.oninput = () => {
                    b[key] = el.value;
                    if (key === 'reference') {
                        delete b.slots;
                        draw();
                        return;
                    }
                    if (key === 'name')
                        list.children[selected].textContent = selected + 1 + ' · Block · ' + b.name;
                    preview();
                };
            }
            if (design.extends && kind.value === 'Page' && !trail.length) {
                const names = library.views.find((v) => v.ref === design.extends)?.regions || [];
                bind('region', 'Layout block', [...new Set(['content', ...names, b.region || 'content'])]);
            }
            if (b.type === 'Block') {
                bind('name', 'Block name');
                bind('text', 'Fallback content');
            }
            if (['Component', 'Require'].includes(b.type)) {
                const refs = library.views.map((v) => v.ref).filter((ref) => ref !== reference());
                bind('reference', 'Template or component', [...new Set([b.reference || '', ...refs])]);
                bind('props', 'Property mapping');
                const component = library.views.find((v) => v.ref === b.reference);
                if (component?.kind === 'Layout')
                    for (const slot of component.regions) {
                        const target = field(inspector, 'Slot · ' + slot, b.slots?.[slot] || '', [
                            '',
                            ...refs.filter((ref) => ref !== b.reference),
                        ]);
                        target.options[0].textContent = 'Use fallback';
                        target.onchange = () => {
                            remember();
                            b.slots ??= {};
                            if (target.value) b.slots[slot] = target.value;
                            else delete b.slots[slot];
                            preview();
                        };
                    }
                inspector.append(
                    node(
                        'p',
                        'Example · title=customer.name, rows=rows. Leave blank to pass all view data. Handwritten views render at runtime.'
                    )
                );
            }
            if (b.type === 'Container') {
                bind('repeat', 'Repeat collection');
                bind('flow', 'Container layout', ['Grid', 'Row', 'Stack', 'Free']);
                bind('columns', 'Fixed grid columns', ['', '1', '2', '3', '4', '5', '6', '8', '12']);
                if (b.flow === 'Row') {
                    bind('direction', 'Flex direction', ['', 'row', 'row-reverse', 'column', 'column-reverse']);
                    bind('wrap', 'Flex wrapping', ['', 'wrap', 'nowrap', 'wrap-reverse']);
                }
                bind('justify', 'Justify content', ['', 'start', 'center', 'end', 'space-between']);
                bind('cross', 'Align items', ['', 'stretch', 'start', 'center', 'end']);
                bind('height', 'Free canvas height', ['400', '200', '600', '800', '1000']);
                bind('space', 'Gap in pixels', ['16', '0', '8', '24', '32', '48']);
                inspector.append(
                    button('Edit children', () => enter([...trail, selected], b.children.length ? 0 : -1))
                );
            }
            if (b.type === 'Chart') {
                bind('labelKey', 'Chart label field');
                bind('valueKey', 'Chart value field');
                bind('max', 'Chart maximum');
            }
            if (b.type === 'Image') {
                const asset = field(inspector, 'Media library', library.media.includes(b.url) ? b.url : '', [
                    '',
                    ...library.media,
                ]);
                inspector.append(button('Browse images', () => mediaBrowser(b)));
                asset.options[0].textContent = 'Choose a local asset';
                asset.onchange = () => {
                    if (asset.value) {
                        remember();
                        b.url = asset.value;
                        draw();
                    }
                };
            }
            const bindingKeys = Object.keys(library.sources[design.sourceModule]?.columns || {});
            if (
                bindingKeys.length &&
                !['Menu', 'Block', 'Container', 'Require', 'Component', 'Divider', 'Image'].includes(b.type)
            ) {
                const key = field(inspector, 'Bind field', '', ['', ...bindingKeys]);
                key.onchange = () => {
                    if (!key.value) return;
                    remember();
                    if (b.type === 'Table') b.text = b.text ? b.text + ', ' + key.value : key.value;
                    else if (b.type === 'Chart') b.valueKey = key.value;
                    else
                        b.text =
                            '{{' +
                            (b.type === 'List' ||
                            trail.some((index, i) => items(trail.slice(0, i))[index].repeat)
                                ? 'item'
                                : 'record') +
                            '.' +
                            key.value +
                            '}}';
                    draw();
                };
            }
            if (b.type === 'Menu') menuInspector(inspector, b, remember, draw, preview);
            layerInspector(inspector, b, remember, preview, size);
            if (['List', 'Chart'].includes(b.type)) {
                b.source ??= 'rows';
                bind('source', 'Collection key');
            }
            if (!['Menu', 'Divider', 'Component', 'Require', 'Block', 'Container', 'Chart'].includes(b.type))
                bind(
                    'text',
                    b.type === 'Table'
                        ? 'Columns, comma separated'
                        : b.type === 'Image'
                          ? 'Image description'
                          : 'Content'
                );
            if (b.type === 'Columns') bind('right', 'Right column');
            if (['Link', 'Image'].includes(b.type)) bind('url', 'Local URL');
            bind('style', 'Block style', ['Plain', 'Card', 'Tint']);
            bind('when', 'Show when data key is truthy');
            bind('align', 'Align', ['left', 'center', 'right']);
            inspector.append(
                node(
                    'p',
                    'Use {{title}} or {{customer.name}} for escaped view data. Small raster images from the media library appear in preview.'
                )
            );
        }
        guide();
        preview();
    }
    function reset(types) {
        design = {
            accent: project.defaults?.accent || '#3455cf',
            density: 'Comfortable',
            blocks: types.map(designBlock),
        };
        selected = types.length ? 0 : -1;
        revision = '';
        trail = [];
        journal.refresh();
        history.length = future.length = 0;
        draw();
    }
    let loading = 0;
    async function load() {
        const ticket = ++loading;
        blueprint.hidden = applyDesign.hidden = true;
        route.value = '';
        route.parentElement.hidden = module.value === projectRoot;
        const path = open.value;
        if (!path) {
            originalEngine = '';
            engine.value = defaultEngine();
            folder.value = module.value === projectRoot ? project.defaults?.folder || '' : '';
            name.value = 'summary';
            reset(['Title', 'Text', 'Link']);
            return;
        }
        const filePath = (module.value === projectRoot ? '' : 'Templates/') + path + '.studio.json';
        const data = await api('read', {
            module: module.value,
            file: filePath,
        });
        if (ticket !== loading) return;
        const metadata = builderSchema(JSON.parse(data.content));
        design = metadata.design;
        initialDesign = JSON.stringify(design);
        engine.value = originalEngine = metadata.engine || 'php';
        revision = data.hash;
        selected = design.blocks.length ? 0 : -1;
        const parts = path.split('/');
        name.value = parts.pop();
        folder.value = parts.join('/');
        trail = [];
        journal.refresh();
        history.length = future.length = 0;
        draw();
    }
    async function choices(preselect) {
        const views = library.views.filter((v) => v.module === module.value);
        const layouts = views.filter((v) => v.editable).map((v) => v.name);
        folders.replaceChildren(
            ...[
                ...new Set([
                    'admin',
                    'client',
                    'components',
                    ...views.map((v) => v.name.split('/').slice(0, -1).join('/')).filter(Boolean),
                ]),
            ].map((p) => new Option(p, p))
        );
        open.replaceChildren(new Option('New', ''), ...layouts.map((p) => new Option(p, p)));
        if (layouts.includes(preselect)) open.value = preselect;
        await load();
    }
    const presets = bar(header);
    presets.classList.add('designPresets');
    for (const [title, types] of Object.entries({
        'Invoice layout': ['Title', 'Columns', 'Divider', 'Table', 'Callout', 'Link'],
        'Simple page': ['Title', 'Text', 'Link'],
        Dashboard: ['Title', 'Metric', 'Columns', 'Table', 'Callout', 'Chart'],
        'Landing page': ['Badge', 'Title', 'Text', 'Link', 'Divider', 'Quote'],
        'Blank page': [],
    })) {
        presets.append(
            button(title, () => {
                remember();
                trail = [];
                design.blocks = types.map(designBlock);
                if (title === 'Dashboard') {
                    design.blocks[0].text = 'Account overview';
                    design.blocks[1].text = '{{count}} records';
                    design.blocks[2].text = 'Account\n{{customer.name}}';
                    design.blocks[2].right = 'Balance\n{{total}}';
                    design.blocks[4].text = 'Next payment · {{due}}';
                }
                if (title === 'Landing page') {
                    design.blocks[1].text = 'Welcome to {{customer.name}}';
                    design.blocks[2].text = 'Discover our latest work.';
                    design.blocks[3].text = 'Get started';
                    design.blocks[3].url = '/';
                }
                if (design.kind === 'Layout') design.blocks.push(namedBlock());
                selected = design.blocks.length ? 0 : -1;
                draw();
            })
        );
    }
    presets.append(
        button('New template set', () => {
            const box = $('settings');
            box.replaceChildren(
                node('h2', 'New project template set'),
                node(
                    'p',
                    'Create a home page extending a reusable layout with a shared header and footer. Each component can be edited separately. Theme activation stays in your application configuration.'
                )
            );
            const target = field(box, 'Folder under templates/', folder.value || 'admin/dark');
            const title = field(box, 'Site title', 'My workspace');
            showSettings(
                button('Review template set', () => {
                    $('preferences').close();
                    return generate({
                        module: projectRoot,
                        kind: 'templateSet',
                        engine: engine.value,
                        folder: target.value.trim(),
                        name: target.value.trim() + '/home',
                        title: title.value,
                        design,
                    });
                })
            );
        }),
        button('Copy design', () => {
            const box = $('settings');
            box.replaceChildren(node('h2', 'Copy design'));
            const target = destination(box, module.value),
                dest = field(box, 'New view name', fullName() + '_copy');
            showSettings(
                button('Review copy', () => {
                    $('preferences').close();
                    return generate({
                        kind: 'design',
                        module: target.value,
                        engine: engine.value,
                        name: dest.value.trim(),
                        design,
                    });
                })
            );
        })
    );
    engine.onchange = () => {
        guide();
        preview();
    };
    folder.oninput = name.oninput = guide;
    for (const el of [module, open]) el.addEventListener('focus', journal.save);
    module.onchange = run(() => choices());
    open.onchange = run(load);
    sample.oninput = size.onchange = preview;
    density.onchange = () => {
        remember();
        design.density = density.value;
        preview();
    };
    color.onchange = () => {
        remember();
        design.accent = color.value;
        preview();
    };
    await choices(option?.view);
    await designShelf(
        rail,
        () => design,
        () => items()[selected],
        (block) => {
            remember();
            items().splice(++selected, 0, block);
            draw();
            journal.schedule();
        },
        (style) => {
            remember();
            Object.assign(design, style);
            draw();
            journal.schedule();
        },
        library
    );
    if (option?.definition) {
        const entry = option.definition;
        if (entry.theme) design.theme = structuredClone(entry.theme);
        if (entry.items) design.blocks = registryBlocks(entry.items);
        if (entry.type === 'component') {
            design.partial = true;
            design.kind = 'Partial';
        }
        name.value = screenKey(entry.title) || 'new_view';
        selected = 0;
        draw();
        journal.schedule();
    }
    const registry = await api('registry');
    extensionPalette(rail, registry.entries, (entry) => {
        remember();
        if (entry.type === 'theme') design.theme = structuredClone(entry.theme);
        else {
            const group = designBlock('Container');
            group.children = registryBlocks(entry.items);
            group.flow = 'Stack';
            items().splice(++selected, 0, group);
        }
        draw();
        journal.schedule();
    });
}
