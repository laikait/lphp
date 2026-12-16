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
    box.append(
        button('Save current settings', () => {
            const title = name.value.trim();
            if (!title || title.length > 64) throw new Error('Enter a template name up to 64 characters.');
            if (items.some((item) => item.title === title) && !confirm('Replace this saved template?'))
                return;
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
        })
    );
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
    $('preferences').showModal();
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
};
function designBlock(type) {
    return {
        type,
        text: defaultBlocks[type],
        right: 'Due date\n{{due}}',
        url: type === 'Image' ? '/images/logo.png' : '/invoices',
        align: 'left',
    };
}
async function viewDesigner(option) {
    const header = article('Template builder');
    if (!project.modules.length) {
        header.append(
            node('p', 'Create a module to hold your PHP views.'),
            button('New module', () => build(true))
        );
        return;
    }
    const barTop = bar(header),
        module = chooseModule(barTop);
    const open = field(barTop, 'Design', 'New', ['New']);
    const name = field(barTop, 'View name', 'summary');
    const reviewButton = button('Review PHP view', () =>
        generate({
            kind: 'design',
            module: module.value,
            name: name.value.trim(),
            design,
            revision,
            page: route.value.trim(),
        })
    );
    reviewButton.className = 'primary';
    barTop.append(reviewButton);
    const route = field(header, 'Optional new GET page · requires sign-in');
    route.placeholder = '/billing/summary';
    const description = node('p');
    header.append(description);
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
            design.blocks.splice(selected + 1, 0, designBlock(pick.value));
            selected++;
            draw();
        })
    );
    const list = node('div');
    list.className = 'blockList';
    rail.append(list);
    const controls = bar(sheet);
    const size = field(controls, 'Preview', 'Desktop', ['Desktop', 'Mobile']);
    const density = field(controls, 'Spacing', 'Comfortable', ['Comfortable', 'Compact']);
    const color = field(controls, 'Accent', '#3455cf', null, 'color');
    const canvas = node('div');
    canvas.className = 'viewCanvas';
    sheet.append(canvas);
    const feedback = node('p');
    sheet.append(feedback);
    const sample = node('textarea');
    sample.setAttribute('aria-label', 'Sample data');
    sample.rows = 11;
    sample.value = JSON.stringify(
        {
            number: 'INV-204',
            customer: { name: 'Northwind Studio' },
            due: '15 Jan',
            total: '$480',
            rows: [
                { description: 'Design', quantity: 2, amount: '$360' },
                { description: 'Hosting', quantity: 1, amount: '$120' },
            ],
        },
        null,
        2
    );
    const details = node('details');
    details.append(node('summary', 'Sample data · preview only'), sample);
    sheet.append(details);
    let design,
        selected = 0,
        revision = '',
        drag = -1,
        seq = 0,
        timer;
    const history = [],
        future = [];
    function snapshot() {
        return structuredClone({ design, selected });
    }
    function remember() {
        history.push(snapshot());
        if (history.length > 60) history.shift();
        future.length = 0;
    }
    function travel(stack, other) {
        if (!stack.length) return;
        other.push(snapshot());
        ({ design, selected } = stack.pop());
        draw();
    }
    bar(
        rail,
        button('Undo', () => travel(history, future)),
        button('Redo', () => travel(future, history))
    );
    function move(from, to) {
        if (from < 0 || to < 0 || to >= design.blocks.length || from === to) return;
        remember();
        design.blocks.splice(to, 0, design.blocks.splice(from, 1)[0]);
        selected = to;
        draw();
    }
    function guide() {
        description.textContent =
            'Templates/' +
            name.value +
            ".php · Render with $view->render('@" +
            project.ids[module.value] +
            '/' +
            name.value +
            "', $data). Provide rows for tables.";
    }
    function preview() {
        const ticket = ++seq;
        canvas.style.maxWidth = size.value === 'Mobile' ? '360px' : '100%';
        clearTimeout(timer);
        timer = setTimeout(async () => {
            try {
                const { html } = await api('renderDesign', { design, sample: JSON.parse(sample.value) });
                if (ticket !== seq) return;
                const root = canvas.shadowRoot || canvas.attachShadow({ mode: 'open' });
                root.innerHTML =
                    '<style>[data-block]{cursor:pointer;position:relative;outline-offset:4px}[data-block]:hover{outline:1px dashed #426ce3}[data-block].chosen{outline:2px solid #426ce3}</style>' +
                    html;
                for (const [i, el] of [...root.querySelectorAll('[data-block]')].entries()) {
                    el.classList.toggle('chosen', selected === i);
                    el.onclick = (e) => {
                        e.preventDefault();
                        selected = i;
                        draw();
                    };
                    el.draggable = true;
                    el.ondragstart = () => (drag = i);
                    el.ondragover = (e) => e.preventDefault();
                    el.ondrop = (e) => {
                        e.preventDefault();
                        move(drag, i);
                        drag = -1;
                    };
                }
                feedback.textContent = design.blocks.length
                    ? 'Drag blocks to reorder, or use the arrow buttons.'
                    : 'Insert a block to begin.';
            } catch (error) {
                if (ticket === seq) feedback.textContent = error.message;
            }
        }, 100);
    }
    function draw() {
        density.value = design.density;
        color.value = design.accent;
        list.replaceChildren();
        design.blocks.forEach((b, i) => {
            const row = button(i + 1 + ' · ' + b.type, () => {
                selected = i;
                draw();
            });
            row.classList.toggle('selected', i === selected);
            row.draggable = true;
            row.ondragstart = () => (drag = i);
            row.ondragover = (e) => e.preventDefault();
            row.ondrop = (e) => {
                e.preventDefault();
                move(drag, i);
                drag = -1;
            };
            list.append(row);
        });
        const b = design.blocks[selected];
        inspector.replaceChildren(node('h2', b?.type || 'Properties'));
        if (b) {
            bar(
                inspector,
                button('↑', () => move(selected, selected - 1)),
                button('↓', () => move(selected, selected + 1)),
                button('Copy', () => {
                    remember();
                    design.blocks.splice(selected + 1, 0, structuredClone(b));
                    selected++;
                    draw();
                }),
                button('Delete', () => {
                    remember();
                    design.blocks.splice(selected, 1);
                    selected = Math.min(selected, design.blocks.length - 1);
                    draw();
                })
            );
            function bind(key, label, options) {
                const el = options ? field(inspector, label, b[key], options) : node('textarea');
                if (!options) {
                    const wrap = node('label', label);
                    el.value = b[key];
                    el.rows = key === 'url' ? 2 : 4;
                    wrap.append(el);
                    inspector.append(wrap);
                }
                el.onfocus = remember;
                el.oninput = () => {
                    b[key] = el.value;
                    preview();
                };
            }
            if (b.type !== 'Divider')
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
            bind('align', 'Align', ['left', 'center', 'right']);
            inspector.append(
                node(
                    'p',
                    'Use {{title}} or {{customer.name}} for escaped view data. Images use a placeholder in preview.'
                )
            );
        }
        guide();
        preview();
    }
    function reset(types) {
        design = { accent: '#3455cf', density: 'Comfortable', blocks: types.map(designBlock) };
        selected = types.length ? 0 : -1;
        revision = '';
        history.length = future.length = 0;
        draw();
    }
    async function load() {
        route.value = '';
        const path = open.value;
        if (path === 'New') {
            name.value = 'summary';
            reset(['Title', 'Text', 'Link']);
            return;
        }
        const data = await api('read', { module: module.value, file: path });
        design = JSON.parse(data.content).design;
        revision = data.hash;
        selected = design.blocks.length ? 0 : -1;
        name.value = path.slice(10, -12);
        history.length = future.length = 0;
        draw();
    }
    async function choices(preselect) {
        const { files } = await api('files', { module: module.value });
        const layouts = files.filter((f) => /^Templates\/[^/]+\.studio\.json$/.test(f));
        open.replaceChildren(
            new Option('New', 'New'),
            ...layouts.map((p) => new Option(p.slice(10, -12), p))
        );
        if (layouts.includes(preselect)) open.value = preselect;
        await load();
    }
    const presets = bar(header);
    for (const [title, types] of Object.entries({
        'Invoice layout': ['Title', 'Columns', 'Divider', 'Table', 'Callout', 'Link'],
        'Simple page': ['Title', 'Text', 'Link'],
        'Blank page': [],
    })) {
        presets.append(
            button(title, () => {
                remember();
                design.blocks = types.map(designBlock);
                selected = types.length ? 0 : -1;
                draw();
            })
        );
    }
    presets.append(
        button('Copy to module', () => {
            const box = $('settings');
            box.replaceChildren(node('h2', 'Copy design'));
            const target = chooseModule(box),
                dest = field(box, 'New view name', name.value + '_copy');
            box.append(
                button('Review copy', () => {
                    $('preferences').close();
                    return generate({
                        kind: 'design',
                        module: target.value,
                        name: dest.value.trim(),
                        design,
                    });
                })
            );
            $('preferences').showModal();
        })
    );
    name.oninput = guide;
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
}
