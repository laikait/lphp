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
    Event: 'Open',
};
function designBlock(type) {
    return {
        type,
        text: defaultBlocks[type],
        ...(type === 'Event' ? { event: 'component.open' } : {}),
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
    const prepareDesign = (editSource = false) =>
        reviewDesign(
            {
                editSource,
                kind: 'design',
                module: module.value,
                name: fullName(),
                engine: engine.value,
                design: structuredClone(design),
                revision: open.value === fullName() ? revision : '',
                page: module.value === projectRoot ? '' : route.value.trim(),
            },
            (next) => {
                remember();
                design = next;
                draw();
                journal.schedule();
            }
        );
    const reviewButton = button('Review PHP view', () => prepareDesign());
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
        pageBuilder(connections, row, owner, library);
    } else connections.hidden = true;
    templatePackages(header, module, open, projectRoot);
    const board = node('div');
    board.className = 'viewStudio';
    panel.append(board);
    const rail = article('Blocks', board),
        sheet = article('', board),
        inspector = article('Properties', board);
    const pick = field(rail, 'Insert block', 'Text', [
        ...Object.keys(defaultBlocks),
        ...Object.keys(sectionLayouts),
    ]);
    function insertBlock(path = trail, index = selected + 1) {
        if (pick.value === 'Block' && path.length) throw Error('Layout blocks belong at the top level.');
        const section = Object.hasOwn(sectionLayouts, pick.value);
        const block = section
            ? pageSection(pick.value)
            : pick.value === 'Block'
              ? namedBlock()
              : designBlock(pick.value);
        if (section && path.length + (sectionLayouts[pick.value][1] > 1 ? 2 : 1) > 5)
            throw Error('Insert this section higher in the layer tree.');
        remember();
        if (['Component', 'Require'].includes(block.type))
            block.reference = library.views.find((v) => v.ref !== reference())?.ref || '';
        items(path).splice(index, 0, block);
        trail = path;
        selected = index;
        draw();
        journal.schedule();
    }
    const add = button('＋ Add block', () => insertBlock());
    rail.append(add);
    const list = node('div');
    list.className = 'blockList';
    rail.append(list);
    const controls = bar(sheet);
    const size = field(controls, 'Preview', 'Desktop', ['Desktop', 'Tablet', 'Mobile']);
    const devices = node('div');
    devices.className = 'designDevices';
    devices.setAttribute('role', 'group');
    devices.setAttribute('aria-label', 'Preview device');
    for (const option of size.options) {
        const type = option.value;
        const device = button(type, () => {
            size.value = type;
            size.dispatchEvent(new Event('change', { bubbles: true }));
        });
        devices.append(designIcon(device, type, 'Preview ' + type.toLowerCase()));
    }
    const pixels = field(controls, 'Custom width (px)', '', null, 'number');
    pixels.min = 240;
    pixels.max = 2560;
    pixels.onchange = () => {
        syncDevice();
        closeStyle?.();
        followDevice?.();
        preview();
    };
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
        drag = null,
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
    // A drop is an insertion boundary in the original tree, before removing the source.
    let marked;
    function clearDrop() {
        if (marked) delete marked.dataset.drop;
        marked = null;
    }
    function finishDrag() {
        clearDrop();
        drag = null;
    }
    function destinationAt(el, path, container, event) {
        if (drag == null) return;
        const rect = el.getBoundingClientRect();
        const horizontal =
            el.parentElement &&
            getComputedStyle(el.parentElement).display === 'flex' &&
            getComputedStyle(el.parentElement).flexDirection === 'row' &&
            !list.contains(el);
        const position = horizontal
            ? (event.clientX - rect.left) / rect.width
            : (event.clientY - rect.top) / rect.height;
        const inside = container && position >= 0.22 && position <= 0.78;
        const parent = inside ? path : path.slice(0, -1);
        const after = position > 0.5;
        const index = inside ? items(path).length : path.at(-1) + Number(after);
        const marker = inside
            ? 'inside'
            : horizontal
              ? after
                  ? 'right'
                  : 'left'
              : after
                ? 'after'
                : 'before';
        if (Array.isArray(drag) && drag.every((n, i) => parent[i] === n)) return;
        const layer =
            typeof drag === 'string'
                ? Object.hasOwn(sectionLayouts, drag)
                    ? pageSection(drag)
                    : { type: drag }
                : items(drag.slice(0, -1))[drag.at(-1)];
        const depth = (b) => (b.type === 'Container' ? 1 + Math.max(0, ...(b.children || []).map(depth)) : 0);
        if (
            !layer ||
            layer.locked ||
            (layer.type === 'Block' && parent.length) ||
            parent.length + depth(layer) > 5
        )
            return;
        return { parent, index, marker };
    }
    function dropLayer(from, { parent, index }, copy = false) {
        if (typeof from === 'string') {
            pick.value = from;
            insertBlock(parent, index);
            return;
        }
        const source = items(from.slice(0, -1)),
            start = from.at(-1);
        const target = items(parent);
        if (copy) {
            const clone = structuredClone(source[start]);
            if (clone.type === 'Block') clone.name = namedBlock().name;
            remember();
            target.splice(index, 0, clone);
            enter(parent, index);
            journal.schedule();
            return;
        }
        if (target === source && start < index) index--;
        if (target === source && start === index) return;
        const next = [...parent];
        if (
            parent.length >= from.length &&
            items(parent.slice(0, from.length - 1)) === source &&
            next[from.length - 1] > start
        )
            next[from.length - 1]--;
        remember();
        target.splice(index, 0, source.splice(start, 1)[0]);
        enter(next, index);
        journal.schedule();
    }
    const collapsed = new WeakSet();
    let rangeEnd = null;
    function range() {
        const last = items().indexOf(rangeEnd);
        return last === -1 ? [selected, selected] : [Math.min(selected, last), Math.max(selected, last)];
    }
    function groupRange() {
        const [start, end] = range();
        const rows = items(),
            children = rows.slice(start, end + 1);
        if (children.some((b) => b.locked || b.type === 'Block'))
            throw Error('Select unlocked layers without layout blocks.');
        const depth = (b) => (b.type === 'Container' ? 1 + Math.max(0, ...b.children.map(depth)) : 0);
        if (trail.length + 1 + Math.max(...children.map(depth)) > 5)
            throw Error('Nesting is limited to five containers.');
        remember();
        rows.splice(start, children.length, { ...designBlock('Container'), flow: 'Stack', children });
        selected = start;
        draw();
        journal.schedule();
    }
    function ungroup() {
        const group = items()[selected];
        if (group.locked || group.children.some((b) => b.locked))
            throw Error('Unlock this group and its children first.');
        if (group.repeat || group.flow === 'Free' || group.when)
            throw Error('Remove repetition, conditions or free positioning before ungrouping.');
        remember();
        items().splice(selected, 1, ...group.children);
        selected = Math.min(selected, items().length - 1);
        draw();
        journal.schedule();
    }
    function insertLinked(ref) {
        remember();
        items().splice(++selected, 0, { ...designBlock('Component'), reference: ref });
        draw();
        journal.schedule();
    }
    function openRelated(view) {
        pinBuilder();
        activePin.tool = 'Templates';
        activePin.title = 'Templates · ' + reference();
        updatePins();
        return tool('Templates', { module: view.module, view: view.name });
    }
    function interactive(el, path, inside) {
        el.draggable = !items(path.slice(0, -1))[path.at(-1)].locked;
        el.onclick = (e) => {
            e.stopPropagation();
            e.preventDefault();
            if (e.shiftKey && selected >= 0 && path.slice(0, -1).join('.') === trail.join('.')) {
                rangeEnd = items()[path.at(-1)];
                draw(true);
                return;
            }
            if (el.classList.contains('chosen') && !rangeEnd) return;
            enter(path.slice(0, -1), path.at(-1));
        };
        el.ondragstart = (e) => {
            e.stopPropagation();
            if (!el.draggable) return e.preventDefault();
            drag = path;
            e.dataTransfer.setData('text/plain', path.join('.'));
            e.dataTransfer.effectAllowed = 'copyMove';
        };
        el.ondragover = (e) => {
            e.stopPropagation();
            const slot = destinationAt(el, path, inside, e);
            clearDrop();
            if (!slot) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = typeof drag === 'string' || e.altKey ? 'copy' : 'move';
            marked = el;
            el.dataset.drop = slot.marker;
        };
        el.ondragleave = (e) => {
            if (marked === el && !el.contains(e.relatedTarget)) clearDrop();
        };
        el.ondrop = (e) => {
            e.preventDefault();
            e.stopPropagation();
            const slot = destinationAt(el, path, inside, e),
                from = drag;
            finishDrag();
            if (slot) dropLayer(from, slot, e.altKey);
        };
        el.ondragend = finishDrag;
    }
    const dataPanel = node('details');
    dataPanel.append(node('summary', 'Record data and dependencies'));
    sheet.append(dataPanel);
    const sourceRow = bar(dataPanel);
    const source = field(sourceRow, 'Record source', '', ['', ...Object.keys(library.sources)]);
    const deps = node('p');
    sourceRow.append(
        button('Generate sample rows', () => {
            const columns = library.sources[source.value]?.columns;
            if (!columns) throw new Error('Choose a record source.');
            const rows = builderSamples(columns);
            sample.value = JSON.stringify(
                { ...JSON.parse(sample.value), rows, record: rows[0], count: rows.length, page: 1 },
                null,
                2
            );
            refreshRecords();
            state.value = 'Current';
            preview();
        })
    );
    dataPanel.append(deps);
    const bindingFields = () => [
        ...new Set([
            ...Object.keys(library.sources[design.sourceModule]?.columns || {}),
            ...(design.fields || []),
            ...templateFields,
        ]),
    ];
    const gridSource = field(dataPanel, 'Grid fields', 'Mapped fields', [
        'Mapped fields',
        'Model',
        'Record source',
    ]);
    const gridColumns = field(dataPanel, 'Columns per record', '2', ['1', '2', '3', '4']);
    const component = field(dataPanel, 'Shared card component', '', [
        '',
        ...library.views.filter((v) => v.kind !== 'Layout').map((v) => v.ref),
    ]);
    component.options[0].textContent = 'Generate field labels';
    dataPanel.append(
        button('Insert bound grid', () => {
            const keys =
                gridSource.value === 'Model'
                    ? design.fields || []
                    : gridSource.value === 'Record source'
                      ? Object.keys(library.sources[design.sourceModule]?.columns || {})
                      : templateFields;
            if (!keys.length || keys.length > 12)
                throw Error(
                    'Choose 1–12 model fields, a record source or mapped fields from Query builder or API client.'
                );
            if (component.value === reference()) throw Error('Choose a different component.');
            if (trail.length > 3) throw Error('Insert this grid higher in the layer tree.');
            const card = {
                ...designBlock('Container'),
                columns: gridColumns.value,
                variant: 'Panel',
                layerName: 'Record card',
                children: keys.map((key, i) => ({
                    ...designBlock(i ? 'Text' : 'Heading'),
                    text: key + ' · {{item.' + key + '}}',
                    variant: i ? 'Body' : 'Display',
                })),
            };
            if (component.value)
                card.children.unshift({ ...designBlock('Component'), reference: component.value });
            const section = {
                ...designBlock('Container'),
                flow: 'Stack',
                repeat: 'rows',
                layerName: 'Records',
                children: [card],
            };
            const data = JSON.parse(sample.value || '{}');
            if (!data || typeof data !== 'object' || Array.isArray(data))
                throw Error('Sample data must be an object.');
            remember();
            items().splice(++selected, 0, section);
            if (
                !Array.isArray(data.rows) ||
                !data.rows.length ||
                !keys.every((k) => Object.hasOwn(data.rows[0] || {}, k))
            ) {
                data.rows = Array.from({ length: 3 }, (_, i) =>
                    Object.fromEntries(keys.map((k) => [k, k + ' ' + (i + 1)]))
                );
                data.record = data.rows[0];
                data.count = data.rows.length;
                sample.value = JSON.stringify(data, null, 2);
                refreshRecords();
            }
            draw();
            journal.schedule();
        })
    );
    const mapped = node('div');
    dataPanel.append(mapped);
    dataPanel.ontoggle = () => {
        mapped.replaceChildren();
        if (templateFields.length)
            mapped.append(
                node('small', 'Mapped · ' + templateFields.join(', ')),
                button('Clear field mapping', () => {
                    templateFields = [];
                    mapped.replaceChildren();
                    draw();
                })
            );
    };

    source.onchange = () => {
        remember();
        design.sourceModule = source.value;
        draw();
    };
    const recordChoice = field(dataPanel, 'Preview record', '', []);
    function refreshRecords() {
        recordChoice.replaceChildren(new Option('Use sample record', ''));
        let data;
        try {
            data = JSON.parse(sample.value);
        } catch {}
        const rows = Array.isArray(data?.rows) ? data.rows : [];
        rows.slice(0, 100).forEach((row, index) => {
            if (!row || typeof row !== 'object' || Array.isArray(row)) return;
            const id = ['number', 'id', 'name']
                .map((key) => row[key])
                .find((value) => ['string', 'number'].includes(typeof value));
            const option = new Option(
                'Row ' + (index + 1) + (id == null ? '' : ' · ' + String(id).slice(0, 48)),
                String(index)
            );
            recordChoice.add(option);
            if (JSON.stringify(row) === JSON.stringify(data.record)) option.selected = true;
        });
        recordChoice.parentElement.hidden = recordChoice.length === 1;
        recordChoice.options[0].disabled = true;
    }
    recordChoice.onchange = () => {
        if (recordChoice.value === '') return;
        const data = JSON.parse(sample.value);
        data.record = data.rows[Number(recordChoice.value)];
        sample.value = JSON.stringify(data, null, 2);
        state.value = 'Current';
        preview();
    };
    refreshRecords();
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
    const sampleRow = bar(dataPanel);
    const persona = field(sampleRow, 'Sample role', 'Default', ['Default', 'Reader', 'Editor', 'Guest']);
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
        refreshRecords();
        state.value = 'Current';
        preview();
    });
    sampleRow.append(live);
    dataPanel.append(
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
    const editSource = button('Edit saved source', () => prepareDesign(true));
    code.append(node('summary', 'Generated source'), codeText, editSource, edit, blueprint, applyDesign);
    code.append(
        node(
            'p',
            'Edit the structured design to update the canvas. Save a design first to edit the PHP or Twig alongside the generated version.'
        )
    );
    const duo = node('div');
    canvas.before(duo);
    const viewport = node('div');
    viewport.style.overflow = 'auto';
    viewport.append(canvas);
    const stage = node('div'),
        selection = node('div');
    stage.className = 'canvasStage';
    selection.className = 'selectionStrip';
    selection.setAttribute('role', 'group');
    selection.setAttribute('aria-label', 'Selected layer');
    stage.append(viewport, selection);
    const follow = field(controls, 'Follow selected layer', false, null, 'checkbox');
    function positionTools() {
        const active = canvas.shadowRoot?.querySelector('.chosen');
        if (!follow.checked || !active || !stage.clientHeight) {
            selection.style.top = '';
            selection.style.bottom = '';
            return;
        }
        const bounds = stage.getBoundingClientRect();
        const target = active.getBoundingClientRect();
        const y = target.top - bounds.top - selection.offsetHeight - 8;
        selection.style.bottom = 'auto';
        selection.style.top =
            Math.max(
                5,
                Math.min(
                    bounds.height - selection.offsetHeight - 5,
                    y >= 5 ? y : target.bottom - bounds.top + 8
                )
            ) + 'px';
    }
    follow.onchange = positionTools;
    viewport.addEventListener('scroll', positionTools);
    new ResizeObserver(positionTools).observe(stage);
    duo.append(stage, code);
    controls.append(
        button('Split source', () => {
            code.open = duo.classList.toggle('studioSplit');
            split.setAttribute('aria-pressed', String(code.open));
            preview();
        })
    );
    code.ontoggle = () => {
        if (code.open) preview();
        else {
            duo.classList.remove('studioSplit');
            split.setAttribute('aria-pressed', 'false');
        }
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
        undo.disabled = false;
        redo.disabled = true;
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

    header.append(contextualHelp());
    builderKeys = { review: reviewButton, undo, redo, resume: preview };
    function move(from, to) {
        if (items()[from]?.locked || from < 0 || to < 0 || to >= items().length || from === to) return;
        remember();
        items().splice(to, 0, items().splice(from, 1)[0]);
        selected = to;
        draw();
    }
    const fileLabel = node('span');
    fileLabel.className = 'designFilename';
    function guide() {
        editSource.hidden = !revision || fullName() !== open.value || originalEngine !== engine.value;
        fileLabel.textContent = fullName() + '.' + engine.value;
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
    const fullPreview = button('Full preview', async () => {
        const { html } = await renderPreview();
        const dialog = node('dialog');
        dialog.className = 'designPreview';
        dialog.setAttribute('aria-label', 'Full preview');
        const toolbar = bar(dialog);
        const device = field(
            toolbar,
            'Viewport',
            size.value,
            [...size.options].map((o) => o.value)
        );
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
        const width = field(toolbar, 'Preview width (px)', pixels.value, null, 'number');
        width.min = 240;
        width.max = 2560;
        width.placeholder = 'Auto';
        toolbar.append(toolbar.querySelector('button'));
        function resizePreview() {
            const w = width.value ? Math.min(2560, Math.max(240, Number(width.value))) : 0;
            if (w)
                device.value =
                    Object.entries(points())
                        .sort((a, b) => a[1] - b[1])
                        .find(([, max]) => w <= max)?.[0] || 'Desktop';
            surface.dataset.device = device.value;
            surface.style.width = w ? w + 'px' : '100%';
            surface.style.maxWidth = w ? w + 'px' : deviceWidth(device.value);
        }
        width.oninput = resizePreview;
        device.onchange = () => {
            width.value = '';
            resizePreview();
        };
        resizePreview();
        dialog.append(surface);
        header.append(dialog);
        dialog.onclose = () => dialog.remove();
        dialog.showModal();
        showMedia(root);
    });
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
    const clearReport = layoutRegression(
        sheet,
        () => ['studio.layout', library.workspace, reference(), engine.value].join(':'),
        renderPreview,
        showMedia,
        () => [
            ['Desktop', Math.max(1280, Math.max(...Object.values(points())) + 1)],
            ...Object.keys(points()).map((name) => [name, parseInt(deviceWidth(name))]),
        ]
    );
    const zoom = field(controls, 'Zoom', localStorage.getItem('studio.zoom') || '100%', [
        '50%',
        '75%',
        '90%',
        '100%',
        '125%',
        '150%',
    ]);
    function magnify() {
        canvas.style.zoom = parseInt(zoom.value) / 100;
        ruler.style.zoom = canvas.style.zoom;
        localStorage.setItem('studio.zoom', zoom.value);
    }
    zoom.onchange = magnify;
    const points = () => ({
        Tablet: Number(design.tablet || 900),
        Mobile: Number(design.mobile || 540),
        ...design.breakpoints,
    });
    function deviceWidth(name) {
        if (name === 'Desktop') return '100%';
        const max = points()[name],
            min = Math.max(239, ...Object.values(points()).filter((w) => w < max)) + 1;
        return Math.min(max, Math.max(min, { Mobile: 360, Tablet: 768 }[name] || max)) + 'px';
    }
    function syncDevice() {
        if (pixels.value) {
            const w = Math.max(240, Math.min(2560, Number(pixels.value)));
            size.value =
                Object.entries(points())
                    .sort((a, b) => a[1] - b[1])
                    .find(([, max]) => w <= max)?.[0] || 'Desktop';
        }
    }
    magnify();
    function preview() {
        clearReport();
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
        designAudit(
            audit,
            design,
            (path) => {
                enter(path.slice(0, -1), path.at(-1));
                if (inspector.classList.contains('paneCollapsed') && matchMedia('(min-width:981px)').matches)
                    header.querySelector('[aria-label="Toggle inspector panel"]')?.click();
                inspector.scrollIntoView({ block: 'nearest' });
                inspector.focus({ preventScroll: true });
            },
            () => {
                remember();
            },
            () => {
                draw();
                journal.schedule();
            }
        );
        syncDevice();
        const custom = pixels.value && Math.min(2560, Math.max(240, Number(pixels.value)));
        for (const [i, device] of [...devices.children].entries())
            device.setAttribute('aria-pressed', String(i === size.selectedIndex));
        canvas.dataset.device = size.value;
        canvas.style.width = custom ? custom + 'px' : '';

        const ticket = ++seq;
        canvas.setAttribute('aria-busy', 'true');
        canvas.style.maxWidth = custom ? custom + 'px' : deviceWidth(size.value);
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
                // Finishing an inline edit schedules a new preview with the committed value.
                if (canvas.shadowRoot?.querySelector('[contenteditable]')) return;
                const root = canvas.shadowRoot || canvas.attachShadow({ mode: 'open' });
                root.innerHTML =
                    '<style>[data-block][data-drop=inside]{outline:3px solid #2563eb;background:#2563eb20}[data-drop=before]{box-shadow:0 -4px #2563eb!important}[data-drop=after]{box-shadow:0 4px #2563eb!important}[data-drop=left]{box-shadow:-4px 0 #2563eb!important}[data-drop=right]{box-shadow:4px 0 #2563eb!important}:host(.guided)::after{content:"";position:absolute;inset:0;pointer-events:none;background:linear-gradient(90deg,#3262eb66 1px,transparent 1px);background-size:var(--guide-size) 100%;z-index:5}.layerResize::before{content:"↔"}[data-block]{cursor:pointer;position:relative;outline-offset:4px}[data-block]:hover{outline:1px dashed #426ce3}[data-block].chosen{outline:2px solid #426ce3}</style>' +
                    html;
                root.onclick = (e) => e.preventDefault();
                for (const el of root.querySelectorAll('[data-block]')) {
                    const path = el.dataset.block.split('.').map(Number);
                    el.classList.toggle('chosen', path.join('.') === [...trail, selected].join('.'));
                    if (el.classList.contains('chosen')) {
                        const scope = inspector.querySelector('[aria-label="Style scope"]')?.value;
                        if (['Hover', 'Focus', 'Active'].includes(scope)) el.dataset.state = scope;
                    }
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
                            act('Select siblings', () => {
                                selected = 0;
                                rangeEnd = items().at(-1);
                                draw(true);
                            }),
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
                        menu.className = 'layerMenu';
                        menu.onclose = () => menu.remove();
                        header.append(menu);
                        menu.showModal();
                        menu.style.left =
                            Math.max(4, Math.min(e.clientX, innerWidth - menu.offsetWidth - 8)) + 'px';
                        menu.style.top =
                            Math.max(4, Math.min(e.clientY, innerHeight - menu.offsetHeight - 8)) + 'px';
                    };
                    if (layer.locked) {
                        el.draggable = false;
                        continue;
                    }
                    if (parent?.flow === 'Free')
                        layerPosition(
                            el,
                            layer,
                            remember,
                            () => {
                                draw();
                                journal.schedule();
                            },
                            () => parseInt(snap.value) || 0
                        );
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
                        () => parseInt(snap.value) || 0,
                        points
                    );
                }
                await showMedia(root);
                if (ticket !== seq) return;
                positionTools();
                feedback.textContent = design.blocks.length
                    ? 'Drag blocks to reorder, or use the arrow buttons.'
                    : 'Insert a block to begin.';
            } catch (error) {
                if (ticket === seq) {
                    canvas.shadowRoot?.replaceChildren();
                    codeText.textContent = error.message;
                    feedback.textContent = error.message;
                }
            } finally {
                if (ticket === seq) canvas.setAttribute('aria-busy', 'false');
            }
        }, 100);
    }
    const refreshTokens = tokenControls(themePanel, () => design, remember, preview);
    const refreshTheme = designSettings(header, () => design, remember, preview);
    const pointsPanel = node('details');
    pointsPanel.append(node('summary', 'Custom widths'));
    themePanel.append(pointsPanel);
    const breakpointRow = bar(pointsPanel);
    const customName = field(breakpointRow, 'Breakpoint name'),
        customMax = field(breakpointRow, 'Maximum pixels', 1200, null, 'number');
    const entries = node('div');
    breakpointRow.append(
        button('Set breakpoint', () => {
            const key = customName.value.trim(),
                max = Number(customMax.value);
            if (
                !/^[A-Z][a-zA-Z0-9]{0,19}$/.test(key) ||
                ['Tablet', 'Mobile', 'Desktop', 'Base', 'Hover', 'Focus', 'Active'].includes(key)
            )
                throw Error('Use a unique capitalized name such as Laptop.');
            if (
                !Number.isInteger(max) ||
                max < 240 ||
                max > 2560 ||
                Object.entries(points()).some(([k, v]) => k !== key && Number(v) === max) ||
                (!Object.hasOwn(points(), key) && Object.keys(points()).length >= 8)
            )
                throw Error('Use up to six unique extra widths from 240 to 2560 px.');
            remember();
            (design.breakpoints ??= {})[key] = max;
            pixels.value = '';
            draw();
            size.value = key;
            size.dispatchEvent(new Event('change'));
            journal.schedule();
        })
    );
    pointsPanel.append(entries);
    function refreshPoints() {
        const before = size.value;
        while (size.options.length > 3) size.remove(3);
        entries.replaceChildren();
        for (const [key, max] of Object.entries(design.breakpoints || {})) {
            size.add(new Option(key, key));
            bar(
                entries,
                button(key + ' · ' + max + 'px', () => {
                    customName.value = key;
                    customMax.value = max;
                    size.value = key;
                    size.dispatchEvent(new Event('change'));
                }),
                button('Remove ' + key, () => {
                    remember();
                    delete design.breakpoints[key];
                    draw();
                    journal.schedule();
                })
            );
        }
        size.value = Object.hasOwn(points(), before) ? before : 'Desktop';
        syncDevice();
    }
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
    let followDevice, closeStyle;
    function draw(keepRange = false) {
        if (keepRange !== true) rangeEnd = null;
        for (let i = 0; i < trail.length; i++) collapsed.delete(items(trail.slice(0, i))[trail[i]]);
        const [first, last] = range();
        followDevice = closeStyle = null;
        inspector.scrollTop = 0;
        refreshTheme();
        refreshPoints();
        refreshTokens();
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
        ['paste', 'parent', 'out'].forEach((icon, index) => {
            const action = locationBar.children[index + 1];
            if (action) designIcon(action, icon);
        });
        function branch(parent) {
            items(parent).forEach((b, i) => {
                const path = [...parent, i];
                const active = path.join('.') === [...trail, selected].join('.');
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
                const included = parent.join('.') === trail.join('.') && i >= first && i <= last;
                row.classList.toggle('selected', active);
                row.classList.toggle('inRange', included && !active);
                row.style.paddingInlineStart = 8 + parent.length * 13 + 'px';
                row.dataset.path = path.join('.');
                row.setAttribute('aria-pressed', String(included));
                row.title = b.text || b.reference || b.type;
                row.dataset.caption = (b.layerName || b.text || b.reference || '').split('\n')[0];
                row.dataset.state = b.invisible ? 'Hidden' : b.locked ? 'Locked' : '';
                interactive(row, path, b.type === 'Container');
                if (b.type === 'Container') {
                    const wrap = node('div');
                    wrap.className = 'containerRow';
                    const fold = button(collapsed.has(b) ? '▸' : '▾', () => {
                        if (collapsed.has(b)) collapsed.delete(b);
                        else {
                            collapsed.add(b);
                            if (path.every((n, k) => trail[k] === n)) {
                                trail = parent;
                                selected = i;
                            }
                        }
                        draw();
                    });
                    fold.setAttribute('aria-expanded', String(!collapsed.has(b)));
                    fold.setAttribute(
                        'aria-label',
                        'Toggle children of ' + (b.layerName || path.map((n) => n + 1).join('.'))
                    );
                    wrap.append(row, fold);
                    list.append(wrap);
                    if (!collapsed.has(b)) branch(path);
                } else list.append(row);
            });
        }
        branch([]);
        const activeRow = list.querySelector('.selected');
        if (activeRow) {
            const offset = activeRow.getBoundingClientRect().top - list.getBoundingClientRect().top;
            if (offset < 0 || offset + activeRow.offsetHeight > list.clientHeight)
                list.scrollTop += offset - list.clientHeight / 2;
        }
        selection.replaceChildren();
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
                    if (['text', 'right'].includes(key) && !['Table', 'Image', 'List'].includes(b.type))
                        sampleBindings(el, sample);
                }
                if (options && !b[key]) el.selectedIndex = 0;
                if (key === 'url') el.dataset.styleKey = key;
                el.onfocus = remember;
                el.oninput = () => {
                    b[key] = el.value;
                    if (key === 'text' && !b.layerName) activeRow.dataset.caption = el.value.split('\n')[0];
                    if (key === 'reference') {
                        delete b.slots;
                        draw();
                        return;
                    }
                    if (key === 'name') activeRow.textContent = selected + 1 + ' · Block · ' + b.name;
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
                componentProperties(inspector, inspector.lastElementChild.querySelector('textarea'), sample);
                componentVariants(inspector, b, remember, preview, draw);
                const instances = [];
                function collect(blocks, locked = false) {
                    for (const layer of blocks) {
                        if (locked || layer.locked) continue;
                        if (layer !== b && layer.type === b.type && layer.reference === b.reference)
                            instances.push(layer);
                        if (layer.children) collect(layer.children);
                    }
                }
                collect(design.blocks);
                if (b.reference && instances.length)
                    inspector.append(
                        button(
                            'Sync ' +
                                instances.length +
                                (instances.length === 1 ? ' other instance' : ' other instances'),
                            () => {
                                if (
                                    !confirm(
                                        'Replace properties, slots and variants on all other unlocked instances in this design?'
                                    )
                                )
                                    return;
                                remember();
                                for (const target of instances)
                                    for (const key of ['constants', 'slots', 'props', 'variant', 'style']) {
                                        if (Object.hasOwn(b, key)) target[key] = structuredClone(b[key]);
                                        else delete target[key];
                                    }
                                draw();
                                journal.schedule();
                            }
                        )
                    );
                if (b.reference) {
                    const scope = field(inspector, 'Sync saved designs in', module.value, [
                        projectRoot,
                        ...Object.keys(project.ids),
                    ]);
                    inspector.append(
                        designIcon(
                            button('Review linked designs', () => {
                                if (
                                    !revision ||
                                    open.value !== fullName() ||
                                    initialDesign !== JSON.stringify(design) ||
                                    engine.value !== originalEngine
                                )
                                    throw Error('Save this template before synchronizing linked designs.');
                                return generate(
                                    {
                                        module: scope.value,
                                        kind: 'syncInstances',
                                        instance: structuredClone(b),
                                    },
                                    () => tool('Templates', { module: module.value, view: open.value })
                                );
                            }),
                            'Component',
                            'Review linked designs',
                            true
                        ),
                        node(
                            'small',
                            'Copies properties, slots and styling to unlocked instances. Save your draft first.'
                        )
                    );
                }
                const component = library.views.find((v) => v.ref === b.reference);
                if (component?.editable && component.ref !== reference())
                    inspector.append(button('Edit linked original', () => openRelated(component)));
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
                    bind('direction', 'Flex direction', [
                        '',
                        'row',
                        'row-reverse',
                        'column',
                        'column-reverse',
                    ]);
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
            const bindingKeys = bindingFields();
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
            if (b.type === 'Event') bind('event', 'Event name');
            if (b.type === 'Menu') menuInspector(inspector, b, remember, draw, preview);
            followDevice = layerInspector(inspector, b, remember, preview, size);
            inspector.onchange = () => closeStyle?.();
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
            const appearance = node('div');
            appearance.className = 'appearancePair';
            bind('variant', 'Design variant', [
                '',
                'Surface',
                'Panel',
                'Display',
                'Body',
                'Brand',
                'Outline',
            ]);
            inspector.lastElementChild.querySelector('select').options[0].textContent = 'No variant';
            bind('style', 'Block style', ['Plain', 'Card', 'Tint']);
            const styleLabel = inspector.lastElementChild;
            const logic = node('details');
            logic.append(node('summary', 'Visibility and data'));
            inspector.append(logic);
            function option(target, ...args) {
                bind(...args);
                target.append(inspector.lastElementChild);
            }
            option(logic, 'when', 'Visibility data key');
            option(logic, 'whenOp', 'Show when', ['truthy', 'empty', 'equals', 'differs', 'above', 'below']);
            option(logic, 'whenValue', 'Compare with');
            option(logic, 'compareKey', 'Or compare with data key');
            option(logic, 'transform', 'Transform text bindings', ['', 'upper', 'lower', 'trim']);
            const effects = node('details');
            effects.append(node('summary', 'Layer effects'));
            inspector.append(effects);
            option(effects, 'opacity', 'Opacity (%)', ['', '100', '90', '75', '50', '25']);
            option(effects, 'overflow', 'Overflow', ['', 'visible', 'hidden', 'auto']);
            option(effects, 'borderStyle', 'Border pattern', ['', 'solid', 'dashed', 'dotted', 'double']);
            layerLibrary(inspector, b, remember, draw);
            bind('align', 'Align', ['left', 'center', 'right']);
            styleLabel.before(appearance);
            appearance.append(styleLabel, inspector.lastElementChild);
            inspector.append(
                node(
                    'p',
                    'Use {{title}} or {{customer.name}} for escaped view data. Small raster images from the media library appear in preview.'
                )
            );
        }
        if (b) {
            const [flags, actions] = inspector.querySelectorAll(':scope > .bar');
            flags.classList.add('layerFlags');
            actions.classList.add('layerActions');
            designIcon(actions.children[0], 'up', 'Move layer up');
            designIcon(actions.children[1], 'down', 'Move layer down');
            designIcon(actions.children[2], 'duplicate', 'Duplicate');
            designIcon(actions.children[3], 'trash');
            designIcon(flags.firstElementChild, 'copy');
            actions.children[0].disabled = !!b.locked || selected === 0;
            actions.children[1].disabled = !!b.locked || selected === items().length - 1;
            const path = node('div');
            path.className = 'selectionPath';
            trail.forEach((index, level) => {
                const ancestor = button('Group ' + (index + 1), () => enter(trail.slice(0, level), index));
                ancestor.title = 'Select enclosing container';
                path.append(ancestor, node('span', '/'));
            });
            path.append(node('strong', b.type));
            actions.children[3].disabled = !!b.locked;
            const groupButton = designIcon(button('Group selected layers', groupRange), 'group');
            groupButton.title = 'Shift-click a sibling to select a range';
            if (last !== first) {
                path.replaceChildren(node('strong', last - first + 1 + ' layers'));
                actions.replaceChildren(groupButton);
            } else if (b.type === 'Container')
                actions.insertBefore(designIcon(button('Ungroup', ungroup), 'ungroup'), actions.lastChild);
            else actions.insertBefore(groupButton, actions.lastChild);
            const heading = inspector.querySelector('h2');
            const rename = button('Rename layer', () => {
                const label = prompt('Layer name', b.layerName || '');
                if (label === null) return;
                remember();
                if (label.trim()) b.layerName = label.trim().slice(0, 80);
                else delete b.layerName;
                draw();
                journal.schedule();
            });
            heading.append(designIcon(rename, 'rename'));
            heading.append(flags.firstElementChild);
            if (first === last && ['Component', 'Require'].includes(b.type)) {
                const source = library.views.find((v) => v.ref === b.reference);
                if (source?.editable && source.ref !== reference()) {
                    path.append(
                        designIcon(
                            button('Open linked template', () => openRelated(source)),
                            'navigator'
                        )
                    );
                }
            }
            selection.append(path, actions);
            if (first === last) closeStyle = quickStyle(actions, inspector);
            inspector.append(flags);
        } else inspector.append(node('p', 'Choose a block from Insert to start designing.'));
        undo.disabled = !history.length;
        redo.disabled = !future.length;
        guide();
        preview();
    }
    function statement() {
        const block = (type, text, options = {}) => ({ ...designBlock(type), text, ...options });
        const metric = (label, value) =>
            block('Container', '', {
                flow: 'Stack',
                space: '8',
                style: 'Card',
                children: [
                    block('Text', label, { weight: '600', fontSize: '13' }),
                    block('Metric', value, { fontSize: '14', variants: { Mobile: { fontSize: '12' } } }),
                ],
            });
        return [
            block('Title', 'Invoice {{number}}', {
                fontSize: '15',
                variants: { Mobile: { fontSize: '12' } },
            }),
            block('Text', 'Prepared for {{customer.name}}'),
            block('Container', '', {
                children: [metric('Balance due', '{{total}}'), metric('Due date', '{{due}}')],
            }),
            block('Container', '', {
                style: 'Tint',
                flow: 'Row',
                justify: 'space-between',
                children: [
                    block('Text', '{{count}} items', { weight: '600' }),
                    block('Link', 'View invoices', { fontSize: '14' }),
                ],
            }),
        ];
    }
    function reset() {
        design = {
            accent: project.defaults?.accent || '#3455cf',
            density: 'Comfortable',
            blocks: statement(),
        };
        selected = 0;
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
            reset();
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
        'Account statement': [],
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
                design.blocks = title === 'Account statement' ? statement() : types.map(designBlock);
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
    sample.oninput = () => {
        refreshRecords();
        preview();
    };
    size.onchange = () => {
        pixels.value = '';
        closeStyle?.();
        followDevice?.();
        preview();
    };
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
        if (entry.type === 'layout') design.kind = 'Layout';
        if (entry.type === 'component') {
            design.partial = true;
            design.kind = 'Partial';
        }
        name.value = screenKey(entry.title) || 'new_view';
        selected = 0;
        draw();
        journal.schedule();
    }
    const { search, themeTools } = designShortcuts(rail, pick, () => design, remember, draw);
    const dock = node('div');

    dock.className = 'designDock';
    dock.append(
        designIcon(undo, 'undo'),
        designIcon(redo, 'redo'),
        designIcon(fullPreview, 'preview'),
        reviewButton
    );
    barTop.append(dock);
    const layoutBar = node('details');
    layoutBar.append(
        node('summary', 'Layout & routing'),
        structure,
        route.parentElement,
        description,
        hint,
        connections
    );
    const more = node('div');
    more.className = 'designTools';
    more.append(layoutBar, ...header.querySelectorAll(':scope > details'));
    importLayers(more, async (layers, replace) => {
        if (!layers.length) throw Error('Select a layer to import.');
        if (replace && (!items()[selected] || items()[selected].locked))
            throw Error('Choose an unlocked layer.');
        const start = replace ? selected : selected + 1;
        const next = structuredClone(design),
            position = snapshot();
        const target = trail.reduce((rows, i) => rows[i].children, next.blocks);
        target.splice(start, replace, ...structuredClone(layers));
        await api('designSource', { design: next, engine: engine.value });
        if (JSON.stringify(position) !== JSON.stringify(snapshot()))
            throw Error('Selection or design changed. Retry the import.');
        remember();
        design = next;
        selected = start;
        draw();
        journal.schedule();
    });
    for (const summary of more.querySelectorAll(':scope > details > summary')) {
        const name = summary.textContent;
        if (Object.hasOwn(designIcons, name)) {
            designIcon(summary, name);
            summary.append(node('span', name));
        }
    }
    header.append(more);
    designTooltips(header, board);
    const tip = header.querySelector('.studioHint');
    if (tip) layoutBar.append(tip);
    const title = rail.querySelector('h2');
    search.placeholder = 'Search and press Enter';
    title.textContent = 'Insert';
    rail.prepend(locationBar, list);
    rail.append(node('strong', 'Page starters'), presets);
    const insertRow = node('div');
    insertRow.className = 'designInsert';
    pick.parentElement.before(insertRow);
    insertRow.append(pick.parentElement, designIcon(add, 'add', 'Add block'));
    const tiles = node('div');
    tiles.className = 'blockTiles';
    insertRow.after(tiles);
    const layouts = node('details');
    const recipes = node('div');
    recipes.className = 'blockTiles';
    layouts.append(node('summary', 'Page sections'), recipes);
    insertRow.after(layouts);
    const linked = node('details');
    linked.append(node('summary', 'Linked components'));
    const findComponent = field(linked, 'Search templates and modules');
    const sourceScope = field(linked, 'Component source', 'All', ['All', 'Project', 'Modules']);
    const results = node('div');
    results.className = 'linkedResults';
    linked.append(results);
    layouts.after(linked);
    function listComponents() {
        if (!linked.open) return;
        const query = findComponent.value.trim().toLowerCase();
        results.replaceChildren();
        for (const view of library.views) {
            if (view.ref === reference() || view.kind === 'Layout') continue;
            const source = view.ref.startsWith('@') ? 'Modules' : 'Project';
            if (sourceScope.value !== 'All' && sourceScope.value !== source) continue;
            if (!(view.ref + ' ' + view.kind + ' ' + view.module).toLowerCase().includes(query)) continue;
            const insert = button(view.ref, () => {
                if (view.ref !== reference()) insertLinked(view.ref);
            });
            insert.title = 'Insert linked component · ' + view.ref;
            insert.prepend(studioIcon(tools.Templates));
            results.append(insert);
        }
        if (!results.children.length) results.append(node('p', 'No matching components.'));
    }
    linked.ontoggle = findComponent.oninput = sourceScope.onchange = listComponents;
    for (const input of [module, folder, name, open]) input.addEventListener('change', listComponents);
    const quickTypes = ['Title', 'Text', 'Image', 'Link', 'Container', 'Columns', 'Table', 'Component'];
    function showTiles() {
        tiles.replaceChildren();
        recipes.replaceChildren();
        layouts.hidden = !!search.value;
        for (const type of [
            ...(search.value ? Object.keys(defaultBlocks) : quickTypes),
            ...Object.keys(sectionLayouts),
        ]) {
            const section = Object.hasOwn(sectionLayouts, type);
            const option = [...pick.options].find((o) => o.value === type);
            if (option.disabled || !type.toLowerCase().includes(search.value.trim().toLowerCase())) continue;
            const tile = button(type, () => {
                pick.value = type;
                insertBlock();
            });
            designIcon(
                tile,
                section ? (sectionLayouts[type][1] === 1 ? 'Container' : 'Columns') : type,
                'Insert ' + type,
                true
            );
            tile.draggable = true;
            tile.setAttribute('aria-description', 'Drag onto a layer or click to insert after selection');
            tile.ondragstart = (e) => {
                drag = type;
                e.dataTransfer.setData('text/plain', type);
                e.dataTransfer.effectAllowed = 'copy';
            };
            tile.ondragend = finishDrag;
            (section && !search.value ? recipes : tiles).append(tile);
        }
    }
    kind.addEventListener('change', showTiles);
    search.addEventListener('input', showTiles);
    search.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            tiles.firstElementChild?.click();
        }
    });
    showTiles();
    viewport.ondragover = (e) => {
        clearDrop();
        if (typeof drag === 'string') e.preventDefault();
    };
    viewport.ondrop = (e) => {
        if (typeof drag !== 'string') return;
        e.preventDefault();
        pick.value = drag;
        drag = null;
        insertBlock([], design.blocks.length);
    };
    const toolbar = node('div');
    toolbar.className = 'designToolbar';
    const gridOptions = node('details');
    gridOptions.append(
        node('summary', 'Canvas settings'),
        pixels.parentElement,
        snap.parentElement,
        guides.parentElement,
        follow.parentElement,
        state.parentElement
    );
    styles.append(density.parentElement, color.parentElement);
    const split = designIcon(controls.querySelector('button'), 'split');
    split.setAttribute('aria-pressed', 'false');
    toolbar.append(
        devices,
        zoom.parentElement,
        fileLabel,
        split,
        button('Center canvas', () => {
            viewport.scrollTo({ left: (viewport.scrollWidth - viewport.clientWidth) / 2, top: 0 });
        })
    );
    designIcon(toolbar.lastElementChild, 'center');
    const responsive = builderPanel(
        gridOptions,
        'Responsive preview',
        'Templates',
        'Drag the width slider to preview a breakpoint. Hold Alt while dropping a layer to copy it.'
    );
    const slide = field(responsive, 'Viewport width', 390, null, 'range');
    slide.min = '240';
    slide.max = '2560';
    slide.step = '1';
    const quick = bar(responsive);
    const resizeTo = (value) => {
        pixels.value = value;
        pixels.dispatchEvent(new Event('change', { bubbles: true }));
    };
    for (const w of [320, 390, 768, 1024, 1440]) quick.append(button(w + ' px', () => resizeTo(w)));
    quick.append(
        button('Fit workspace', () => {
            size.value = 'Desktop';
            size.dispatchEvent(new Event('change', { bubbles: true }));
        })
    );
    const reportSize = builderNotice(responsive);
    slide.oninput = () => resizeTo(slide.value);
    const reportWidth = () => {
        slide.value = pixels.value || canvas.offsetWidth;
        reportSize.textContent = slide.value + ' px · ' + size.value;
    };
    responsive.ontoggle = reportWidth;
    pixels.addEventListener('change', reportWidth);
    size.addEventListener('change', reportWidth);
    const dimensions = node('small');
    dimensions.className = 'previewDimensions';
    dimensions.title = 'Canvas width before zoom';
    toolbar.append(dimensions);
    new ResizeObserver(() => {
        dimensions.textContent = canvas.offsetWidth + ' px';
        if (responsive.open) reportWidth();
    }).observe(canvas);
    size.parentElement.hidden = true;
    toolbar.append(size.parentElement);
    controls.remove();
    viewport.className = 'artboard';
    duo.className = 'designSurface';
    sheet.prepend(toolbar, ruler, duo);
    sheet.append(gridOptions);
    sheet.append(themeTools);

    const panes = node('div');
    panes.className = 'designPanes';
    const key = 'studio.design.panes';
    const pref = JSON.parse(localStorage.getItem(key) || '{}');
    for (const [label, container] of [
        ['Layers', rail],
        ['Inspector', inspector],
    ]) {
        const toggle = button(label, () => {
            if (matchMedia('(max-width:980px)').matches) {
                container.scrollIntoView({ block: 'start' });
                container.focus({ preventScroll: true });
                return;
            }
            pref[label] = !pref[label];
            localStorage.setItem(key, JSON.stringify(pref));
            sync();
        });
        const sync = () => {
            container.classList.toggle('paneCollapsed', !!pref[label]);
            toggle.setAttribute('aria-pressed', String(!pref[label]));
        };
        container.tabIndex = -1;
        designIcon(toggle, label, 'Toggle ' + label.toLowerCase() + ' panel');
        sync();
        panes.append(toggle);
    }
    const navigatorButton = designIcon(
        button('Template navigator', () =>
            templateNavigator(library, reference(), insertLinked, openRelated)
        ),
        'navigator'
    );
    const workspace = designIcon(
        button('Full-screen workspace', () => focusStudio(!document.body.classList.contains('studioFocus'))),
        'workspace'
    );
    panes.prepend(navigatorButton, workspace);
    more.prepend(panes);
    designerDivider(board, rail, 'Layers');
    designerDivider(board, inspector, 'Inspector');
    board.classList.add('designerReady');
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

// Import a limited markup subset into a draft without executing the source.
function importLayers(parent, merge) {
    const box = node('details');
    box.append(
        node('summary', 'Import layers'),
        node(
            'p',
            'Choose a PHP, Twig or HTML fragment. Simple variable output becomes data bindings. Styling, inline markup and scripts are omitted. Split conditional templates into static sections first.'
        )
    );
    parent.append(box);
    const fileInput = field(box, 'Local view file', '', null, 'file');
    fileInput.accept = '.php,.twig,.html,.phtml';
    const source = node('textarea'),
        preview = node('div');
    source.setAttribute('aria-label', 'Markup to import');
    source.rows = 6;
    source.style.width = '100%';
    source.oninput = () => preview.replaceChildren();
    fileInput.onchange = run(async () => {
        const file = fileInput.files[0];
        if (!file) return;
        if (file.size > 100000) throw Error('Choose a fragment up to 100 KB.');
        source.value = await file.text();
        preview.replaceChildren();
    });
    box.append(
        source,
        button('Inspect layers', () => {
            preview.replaceChildren();
            const markup = source.value.replace(
                /<\?=\s*\$([a-zA-Z_]\w*)((?:\[['"]\w+['"]\])*)\s*;?\s*\?>/g,
                (_, name, path) => '{{' + name + path.replace(/\[['"](\w+)['"]\]/g, '.$1') + '}}'
            );
            if (/<\?|\{%|\{#|\{\{/.test(markup.replace(/\{\{\s*[a-zA-Z_]\w*(?:\.\w+)*\s*\}\}/g, '')))
                throw Error(
                    'Only simple variable expressions can be imported. Remove control flow, filters and other code.'
                );
            const layers = registryBlocks(parsePageHTML(markup));
            const select = layers.map((layer, i) =>
                field(
                    preview,
                    i + 1 + ' · ' + layer.type + ' · ' + (layer.text || layer.children?.length + ' children'),
                    true,
                    null,
                    'checkbox'
                )
            );
            const selected = () => layers.filter((_, i) => select[i].checked);
            bar(
                preview,
                ...['Insert after selection', 'Replace selected layer'].map((label, index) =>
                    button(label, async () => {
                        await merge(selected(), index);
                        box.open = false;
                    })
                )
            );
        }),
        preview
    );
}

async function reviewDesign(request, sync) {
    if (!request.revision) return generate(request);
    const data = await api('compareDesign', request);
    if (!data.custom && !request.editSource) return generate(request);
    const box = $('settings'),
        dialog = $('preferences');
    const editor = node('div');
    const explanation = node('p');
    const headings = bar(box, node('strong', 'Generated from canvas'), node('strong', 'Editable result'));
    headings.className = 'mergeHeadings';
    box.replaceChildren(node('h2', 'Merge custom template · ' + data.path), explanation, headings, editor);
    const merge = mergeDesignCode(editor, data);
    explanation.textContent =
        (merge.combined
            ? data.custom
                ? 'Studio combined separate edits.'
                : 'Edit the result to change the saved template.'
            : 'Changes overlap or the previous generated version is unavailable. The result starts with the file on disk.') +
        ' Compare both sides, then use the arrows or edit the result. Canvas previews use the visual design. A layout with custom code cannot serve as a visual parent.';
    dialog.classList.add('mergeTemplate');
    dialog.addEventListener(
        'close',
        () => {
            dialog.classList.remove('mergeTemplate');
            merge.destroy();
        },
        { once: true }
    );
    const keepDisk =
        !merge.combined && data.generated !== data.disk
            ? field(
                  box,
                  'Keep the disk file unchanged and update only the visual design',
                  false,
                  null,
                  'checkbox'
              )
            : null;
    const problem = node('p');
    problem.setAttribute('role', 'alert');
    box.append(problem);
    const update = button('Sync text to canvas', async () => {
        update.disabled = true;
        try {
            const text = merge.read();
            const { design } = await api('syncDesignText', { ...request, text });
            if (!dialog.open || !editor.isConnected || text !== merge.read()) return;
            sync(design);
            dialog.close();
            message('Text synced to the canvas. Review the design to save the file.');
        } catch (error) {
            problem.textContent = error.message;
        } finally {
            update.disabled = false;
        }
    });
    const confirm = button('Review merged template', async () => {
        confirm.disabled = true;
        try {
            const text = merge.read();
            if (keepDisk && !keepDisk.checked && text === data.disk) {
                problem.textContent =
                    'Resolve the conflicting edits or select the option to keep the disk file.';
                return;
            }
            const input = { ...request, merge: { diskHash: data.diskHash, text } };
            await generate(input);
        } catch (error) {
            problem.textContent = error.message;
        } finally {
            confirm.disabled = false;
        }
    });
    showSettings(
        button('Reset to disk', merge.reset),
        button('Use canvas version', merge.useCanvas),
        update,
        confirm
    );
}

function pageBuilder(links, row, owner, library) {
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
                ...options(),
                module: owner.value,
                reference: saved.value,
                name: pageName.value.trim(),
                page: path.value.trim(),
            })
        )
    );
    const options = pageProvider(links, owner);
    const snippet = node('pre');
    links.append(snippet);
    saved.onchange = () => {
        pageName.value = saved.value.replace(/^@[^/]+\//, '');
        snippet.textContent = "$view->render('" + saved.value + "', $data)";
    };
    saved.onchange();
}
function pageProvider(host, owner) {
    const panel = builderPanel(
        host,
        'Controller and access',
        'Routes',
        'Requires sign-in. Load this module’s record API or a generated GET mapping. The page uses its record permission and passes q, id and page to the handler.'
    );
    const row = bar(panel);
    const capability = field(row, 'Page capability');
    const rate = field(row, 'Page rate limit');
    rate.placeholder = '60/1m';
    const model = field(row, 'Provider model', '', []),
        table = field(row, 'Provider table', '', []);
    let models = {},
        tables = {};
    model.onchange = table.onchange = present;
    const source = field(row, 'Runtime provider', '', ['']);
    source.options[0].textContent = 'Template only';
    const columns = node('div');
    const summary = builderNotice(panel);
    let catalog = {},
        selected = [],
        ticket = 0;
    function present() {
        columns.replaceChildren();
        const bound = source.value === '@model';
        model.parentElement.hidden = table.parentElement.hidden = !bound;
        const provider = catalog[source.value];
        capability.disabled = !!provider;
        rate.disabled = !!provider?.rate;
        summary.textContent = provider
            ? 'GET → ' +
              provider.permission +
              ' → ' +
              source.value +
              ' → rows, record, count' +
              (provider.rate ? ' · ' + provider.rate : '')
            : 'GET → signed-in template';
        if (bound)
            summary.textContent =
                'Choose a capability. This page lists all rows from the selected table. Select matching model fields. Use Application pages for owner or tenant filters.';
        selected = (
            bound
                ? (models[model.value] || []).filter((f) => tables[table.value]?.includes(f))
                : provider?.fields || []
        ).map((k) => [k, field(columns, k, false, null, 'checkbox')]);
    }
    function reset() {
        ticket++;
        catalog = {};
        source.replaceChildren(new Option('Template only', ''));
        present();
    }
    owner.addEventListener('change', reset);
    source.onchange = present;
    row.append(
        button('Load providers', async () => {
            reset();
            const n = ticket;
            const data = await api('pageProviders', { module: owner.value });
            if (ticket !== n) return;
            catalog = data.sources;
            models = data.models;
            tables = data.tables;
            model.replaceChildren(...Object.keys(models).map((k) => new Option(k, k)));
            table.replaceChildren(...Object.keys(tables).map((k) => new Option(k, k)));
            for (const name of Object.keys(catalog)) source.add(new Option(name, name));
            if (model.length && table.length) source.add(new Option('Model columns', '@model'));
            if (source.length === 1)
                summary.textContent = data.offline
                    ? 'Connect the database to load model columns.'
                    : 'Choose a module with a GET records screen or a model with matching columns.';
            else {
                source.selectedIndex = 1;
                present();
            }
        })
    );
    columns.className = 'providerChoices';
    panel.append(columns);
    present();
    return () => ({
        provider: source.value,
        model: model.value,
        providerTable: table.value,
        permission: capability.value.trim(),
        rate: rate.value.trim(),
        providerFields: selected.filter(([, el]) => el.checked).map(([key]) => key),
    });
}
