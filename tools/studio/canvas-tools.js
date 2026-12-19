'use strict';

const linkedDesigns = new Map();
function templatePackages(parent, owner, open, projectRoot) {
    const box = node('details');
    box.append(node('summary', 'Template packages'));
    parent.append(box);
    box.append(
        node(
            'p',
            'Export the saved project design with its shared project views. Install required modules and image assets separately. Imports create new views after review.'
        )
    );
    const row = bar(box);
    const input = field(row, 'Import package', '', null, 'file');
    input.accept = '.json';
    actionGroup(
        row,
        button('Review import', async () => {
            const file = input.files[0];
            if (!file || file.size > 8000000) throw new Error('Choose a Studio package up to 8 MB.');
            const bundle = JSON.parse(await file.text());
            await generate({ kind: 'installViews', module: projectRoot, name: bundle.root, bundle });
        }),
        button('Export saved design', async () => {
            if (owner.value !== projectRoot || !open.value)
                throw new Error('Open a saved project design first.');
            const bundle = await api('exportViews', { name: open.value });
            download(
                open.value.replaceAll('/', '-') + '.studio.json',
                new Blob([JSON.stringify(bundle, null, 2)], { type: 'application/json' })
            );
        })
    );
}

function layerInspector(parent, b, remember, preview, device) {
    const panel = node('details');
    panel.append(node('summary', 'Layer styling'));
    parent.append(panel);
    const scope = field(panel, 'Style scope', 'Base', [
        'Base',
        ...[...device.options].slice(1).map((o) => o.value),
        'Hover',
        'Focus',
        'Active',
    ]);
    const props = node('div');
    props.className = 'styleGrid';
    panel.append(props);
    function followDevice() {
        scope.value = device.value === 'Desktop' ? 'Base' : device.value;
        refresh();
    }
    const settings = () => (scope.value === 'Base' ? b : ((b.variants ??= {})[scope.value] ??= {}));
    const keys = [
        'padding',
        'radius',
        'fontSize',
        'span',
        'zoom',
        'animation',
        'motionTrigger',
        'motionSpeed',
        'duration',
        'margin',
        'border',
        'tracking',
        'fill',
        'foreground',
        'weight',
        'leading',
        'shadow',
        'hidden',
    ];
    function refresh() {
        props.replaceChildren();
        const current = scope.value === 'Base' ? b : b.variants?.[scope.value] || {};
        for (const [key, label, values] of [
            ['span', 'Width %'],
            ['zoom', 'Scale %'],
            ...(scope.value === 'Base'
                ? [
                      ['duration', 'Transition ms'],
                      ['animation', 'Entrance animation', ['', 'Fade', 'Rise', 'Slide']],
                      ['motionTrigger', 'Motion trigger', ['Load', 'Hover', 'Focus', 'Press']],
                      ['motionSpeed', 'Motion speed', ['Normal', 'Fast', 'Slow']],
                  ]
                : []),
            ['padding', 'Padding'],
            ['margin', 'Margin'],
            ['radius', 'Corner radius'],
            ['border', 'Border width'],
            ['fontSize', 'Font size'],
            ['weight', 'Font weight', ['', '400', '500', '600', '700', '800']],
            ['leading', 'Line height', ['', '1', '1.25', '1.5', '1.75', '2']],
            ['tracking', 'Letter spacing'],
            ['fill', 'Layer background', 'color'],
            ['foreground', 'Layer text', 'color'],
            ['shadow', 'Shadow', ['', 'none', '0 4px 12px #0002', '0 10px 30px #0003']],
            ...([...device.options].some((o) => o.value === scope.value)
                ? [['hidden', 'Hide at this width', 'checkbox']]
                : []),
        ]) {
            const input = field(
                props,
                label,
                current[key] ?? (values === 'color' ? (key === 'fill' ? '#ffffff' : '#182b45') : ''),
                Array.isArray(values) ? values : null,
                typeof values === 'string' ? values : 'number'
            );
            if (input.type === 'number') {
                input.min = key === 'zoom' ? 50 : key === 'fontSize' ? 10 : 0;
                input.max = key === 'duration' ? 3000 : key === 'zoom' ? 150 : key === 'fontSize' ? 96 : 100;
            }
            input.dataset.styleKey = key;
            input.onfocus = remember;
            input.oninput = () => {
                settings()[key] = input.type === 'checkbox' ? input.checked : input.value;
                preview();
            };
        }
        spacingEditor(props, current, settings, remember, preview);
        props.append(
            button('Reset styling', () => {
                remember();
                const target = settings();
                for (const key of keys) delete target[key];
                for (const name of ['margin', 'padding'])
                    for (const side of ['Top', 'Right', 'Bottom', 'Left']) delete target[name + side];
                refresh();
                preview();
            })
        );
    }
    const transfer = builderPanel(
        panel,
        'Copy responsive styling',
        'Templates',
        'Copy explicit styling from the selected scope. Existing settings outside the copied properties stay in place.'
    );
    const to = field(
        transfer,
        'Copy styles to',
        'Mobile',
        [...device.options].slice(1).map((o) => o.value)
    );
    const feedback = builderNotice(transfer);
    transfer.append(
        button('Copy to breakpoint', () => {
            if (to.value === scope.value || !to.value) throw Error('Choose a different target breakpoint.');
            const source = scope.value === 'Base' ? b : b.variants?.[scope.value] || {};
            const shared = keys.filter(
                (k) => !['duration', 'animation', 'motionTrigger', 'motionSpeed'].includes(k)
            );
            for (const edge of ['Top', 'Right', 'Bottom', 'Left'])
                shared.push('margin' + edge, 'padding' + edge);
            const changes = shared.filter((k) => source[k] !== undefined && source[k] !== '');
            if (!changes.length) throw Error('Set styling on this scope first.');
            remember();
            const dest = ((b.variants ??= {})[to.value] ??= {});
            for (const k of changes) dest[k] = source[k];
            feedback.textContent = 'Copied ' + changes.length + ' properties to ' + to.value + '.';
            preview();
        })
    );
    scope.onchange = () => {
        if (scope.value === 'Base' || [...device.options].some((o) => o.value === scope.value)) {
            device.value = scope.value === 'Base' ? 'Desktop' : scope.value;
            device.dispatchEvent(new Event('change'));
        }
        refresh();
        preview();
    };
    followDevice();
    return followDevice;
}

function canvasEditing(el, b, selected, remember, commit, device, columns, points) {
    const style = () => (device.value === 'Desktop' ? b : ((b.variants ??= {})[device.value] ??= {}));
    const current = () => {
        const widths = points(),
            limit = widths[device.value] ?? Infinity;
        const inherited = Object.entries(widths)
            .filter(([, w]) => w >= limit)
            .sort((a, b) => a[1] - b[1])
            .map(([key]) => b.variants?.[key]?.span)
            .find(Boolean);
        return Number(inherited || b.span || 100);
    };
    function setWidth(value) {
        const n = columns();
        const width = Math.min(
            100,
            Math.max(5, Math.round(n ? (100 * Math.max(1, Math.round((value * n) / 100))) / n : value))
        );
        style().span = String(width);
        el.style.setProperty('width', width + '%', 'important');
        resize.title = width + '%';
    }
    if (!selected) return;
    const resize = node('button');
    resize.className = 'layerResize';
    resize.type = 'button';
    resize.setAttribute('aria-label', 'Resize selected layer');
    resize.style.cssText =
        'position:absolute;right:-5px;top:50%;transform:translateY(-50%);background:#3158cd;color:white;border:0;border-radius:6px;cursor:ew-resize;touch-action:none;z-index:2;padding:5px';
    resize.onclick = (e) => e.stopPropagation();
    resize.onpointerdown = (e) => {
        e.stopPropagation();
        e.preventDefault();
        remember();
        const start = e.clientX,
            w = el.getBoundingClientRect().width,
            base = w / (current() / 100);
        resize.setPointerCapture(e.pointerId);
        resize.onpointermove = (move) => {
            setWidth((100 * (w + move.clientX - start)) / base);
        };
        resize.onpointerup = resize.onpointercancel = () => {
            resize.onpointermove = null;
            commit();
        };
    };
    resize.onkeydown = (e) => {
        if (['ArrowLeft', 'ArrowRight'].includes(e.key)) {
            e.preventDefault();
            remember();
            setWidth(current() + (e.key === 'ArrowLeft' ? -1 : 1) * (columns() ? 100 / columns() : 5));
            commit();
        }
    };
    el.append(resize);
    spacingHandles(el, style, remember, commit);
    if (!['Heading', 'Title', 'Text', 'Link', 'Callout', 'Badge', 'Quote', 'Metric'].includes(b.type)) return;
    el.title = 'Double-click to edit text';
    el.ondblclick = (e) => {
        e.stopPropagation();
        e.preventDefault();
        const text = el.firstElementChild;
        if (text.isContentEditable) return;
        el.draggable = false;
        text.contentEditable = 'plaintext-only';
        text.textContent = b.text || '';
        text.focus();
        const original = b.text;
        function finish() {
            if (!text.onblur) return;
            text.onblur = null;
            const value = text.innerText;
            text.removeAttribute('contenteditable');
            if (value !== original) {
                remember();
                b.text = value;
            }
            commit();
        }
        text.onblur = finish;
        text.onkeydown = (key) => {
            key.stopPropagation();
            if (key.key === 'Escape') {
                text.textContent = original;
                finish();
            }
            if (key.key === 'Enter' && !key.shiftKey) {
                key.preventDefault();
                finish();
            }
        };
    };
}

function menuInspector(inspector, b, remember, draw, preview) {
    const variant = field(inspector, 'Navigation layout', b.navigation || 'Menu', [
        'Menu',
        'Sidebar',
        'Breadcrumbs',
    ]);
    variant.onchange = () => {
        remember();
        b.navigation = variant.value;
        preview();
    };
    inspector.append(
        node(
            'p',
            'Optional capability names use the permissions map supplied by the controller. Keep authorization on the route.'
        )
    );
    for (const [i, link] of b.links.entries()) {
        const row = bar(inspector);
        for (const [key, label] of [
            ['label', 'Link label'],
            ['url', 'Link path'],
            ['permission', 'Visible with permission'],
        ]) {
            const input = field(row, label, link[key]);
            input.onfocus = remember;
            input.oninput = () => {
                link[key] = input.value;
                preview();
            };
        }
        if (b.links.length > 1)
            row.append(
                button('Remove link', () => {
                    remember();
                    b.links.splice(i, 1);
                    draw();
                })
            );
    }
    inspector.append(
        button('Add link', () => {
            remember();
            b.links.push({ label: 'New link', url: '/' });
            draw();
        })
    );
}

function designAudit(panel, design, select, remember, commit) {
    const issues = [];
    let headings = 0;
    const fixes = [];
    const propose = (label, apply) =>
        fixes.push(
            button(label, () => {
                remember();
                apply();
                commit();
            })
        );
    function visit(blocks, path = '') {
        blocks.forEach((b, i) => {
            const id = path + (i + 1);
            const issue = (message) =>
                issues.push(button(message, () => select(id.split('.').map((n) => Number(n) - 1))));
            if (b.type === 'Title') headings++;
            if (b.type === 'Image' && !b.text?.trim()) issue('Image ' + id + ' has no description.');
            if (b.type === 'Link' && !b.text?.trim()) issue('Link ' + id + ' needs a label.');
            if (b.fontSize && Number(b.fontSize) < 12) issue('Layer ' + id + ' uses small text.');
            if (b.type === 'Event' && !b.text?.trim()) issue('Event ' + id + ' needs a button label.');
            if (b.fill && b.foreground && contrast(b.fill, b.foreground) < 4.5)
                issue('Layer ' + id + ' has low text contrast.');
            if (b.type === 'Link' && /^(click here|more|here|read more)$/i.test(b.text?.trim()))
                issue('Link ' + id + ' needs a descriptive destination.');
            if (b.type === 'Heading' && !headings && design.kind === 'Page' && !design.extends)
                issue('Heading ' + id + ' precedes the main title.');
            if (b.fontSize && +b.fontSize < 12)
                propose('Increase layer ' + id + ' to 16 px', () => (b.fontSize = '16'));
            if (b.fill && b.foreground && contrast(b.fill, b.foreground) < 4.5)
                propose(
                    'Improve contrast on ' + id,
                    () =>
                        (b.foreground =
                            contrast(b.fill, '#ffffff') > contrast(b.fill, '#000000') ? '#ffffff' : '#000000')
                );
            if (b.type === 'Container' && b.flow === 'Grid' && Number(b.columns) > 2) {
                issue('Grid ' + id + ' has fixed columns at narrow widths.');
                propose('Let grid ' + id + ' wrap automatically', () => delete b.columns);
            }
            for (const [scope, style] of Object.entries(b.variants || {})) {
                if (style.fontSize && +style.fontSize < 12)
                    issue(id + ' · ' + scope + ' text is below 12 px.');
                if (contrast(style.fill || b.fill, style.foreground || b.foreground) < 4.5)
                    issue(id + ' · ' + scope + ' has low contrast.');
            }
            if (b.type === 'Container') visit(b.children, id + '.');
        });
    }

    const luminance = (color) => {
        const rgb = color
            .slice(1)
            .match(/../g)
            .map((part) => parseInt(part, 16) / 255)
            .map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
        return 0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2];
    };
    function contrast(first, second) {
        if (![first, second].every((color) => /^#[0-9a-f]{6}$/i.test(color))) return Infinity;
        const a = luminance(first),
            b = luminance(second);
        return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    }
    visit(design.blocks);
    if (headings > 1) issues.push(node('p', 'Use one main page heading.'));
    if (contrast(design.background || '#ffffff', design.ink || '#182b45') < 4.5)
        issues.push(node('p', 'Page text contrast is below 4.5 to 1.'));
    const expanded = panel.open;
    panel.replaceChildren(
        node('summary', 'Design checks · ' + issues.length),
        ...issues,
        ...fixes,
        node('p', 'Check keyboard focus and final colors at each width.')
    );
    panel.open = expanded;
}
// Keep the center usable even when a saved width comes from a larger screen.
function designerDivider(board, panel, side) {
    const left = side === 'Layers';
    const key = 'studio.' + (left ? 'rail' : 'inspector');
    const variable = left ? '--rail' : '--inspector';
    const min = left ? 175 : 222,
        max = left ? 340 : 440,
        initial = left ? 215 : 270;
    const grip = node('div');
    grip.className = 'panelDivider ' + (left ? 'start' : 'end');
    grip.tabIndex = 0;
    grip.setAttribute('role', 'separator');
    grip.setAttribute('aria-orientation', 'vertical');
    grip.setAttribute('aria-label', 'Resize ' + side.toLowerCase() + ' panel');
    grip.setAttribute('aria-valuemin', min);
    grip.setAttribute('aria-valuemax', max);
    grip.title = 'Drag to resize or double-click to reset';
    let value;
    function resize(n) {
        value = Math.round(Math.max(min, Math.min(max, n)));
        grip.setAttribute('aria-valuenow', value);
        board.style.setProperty(variable, value + 'px');
    }
    const save = () => localStorage.setItem(key, String(value));
    resize(Number(localStorage.getItem(key)) || initial);
    grip.ondblclick = () => {
        resize(initial);
        save();
    };
    grip.onkeydown = (e) => {
        const step = e.shiftKey ? 32 : 8;
        const next = {
            ArrowLeft: value + (left ? -step : step),
            ArrowRight: value + (left ? step : -step),
            Home: min,
            End: max,
        }[e.key];
        if (next === undefined) return;
        e.preventDefault();
        resize(next);
        save();
    };
    grip.onpointerdown = (e) => {
        if (e.button !== 0) return;
        const start = e.clientX,
            width = panel.getBoundingClientRect().width;
        grip.setPointerCapture(e.pointerId);
        grip.onpointermove = (move) => resize(width + (move.clientX - start) * (left ? 1 : -1));
        grip.onlostpointercapture = () => {
            grip.onpointermove = null;
            save();
        };
    };
    board.insertBefore(grip, board.lastElementChild);
}

// Only insert binding paths into the blueprint. Sample values belong to the preview.
function sampleBindings(input, sample) {
    const picker = node('select');
    picker.className = 'bindingPicker';
    picker.setAttribute('aria-label', 'Insert binding into ' + input.parentElement.firstChild.textContent);
    input.parentElement.after(picker);
    const populate = () => {
        picker.replaceChildren(new Option('＋ Insert data binding', ''));
        let data;
        try {
            data = JSON.parse(sample.value);
        } catch {
            picker.options[0].textContent = 'Check sample JSON';
            return;
        }
        function visit(obj, prefix = '') {
            if (!obj || typeof obj !== 'object' || Array.isArray(obj) || prefix.split('.').length > 6) return;
            for (const [key, value] of Object.entries(obj)) {
                if (!/^[a-z][a-zA-Z0-9_]*$/.test(key)) continue;
                const path = prefix + key;
                if (value !== null && typeof value === 'object') visit(value, path + '.');
                else picker.add(new Option(path, path));
                if (picker.length >= 200) break;
            }
        }
        visit(data);
    };
    populate();
    picker.onfocus = populate;
    picker.onchange = () => {
        if (!picker.value) return;
        const binding = '{{' + picker.value + '}}';
        if (input.dataset.property) input.select();
        input.focus();
        input.setRangeText(binding, input.selectionStart, input.selectionEnd, 'end');
        input.dispatchEvent(new Event('input', { bubbles: true }));
        picker.value = '';
    };
}

// Shared 24px line icons. No font files, remote assets or template markup.
const designIcons = {
    workspace: 'M3 9V3h6m6 0h6v6M3 15v6h6m6 0h6v-6',
    navigator: 'M3 4h7l3 3h8v13H3zM3 10h18',
    group: 'M3 3h7v7H3zM14 14h7v7h-7zM14 4h6v6M4 14v6h6',
    ungroup: 'M3 3h7v7H3zM14 14h7v7h-7zM15 9l6-6m-5 0h5v5M9 15l-6 6m0-5v5h5',
    rename: 'M4 15 16 3l5 5L9 20l-6 1zM13 6l5 5',
    undo: 'M9 4 3 10l6 6M3 10h11a6 6 0 0 1 0 12h-3',
    redo: 'M15 4l6 6-6 6m6-6H10a6 6 0 0 0 0 12h3',
    preview: 'M2 12Q12-3 22 12 12 27 2 12ZM15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
    split: 'M3 4h18v16H3zM12 4v16m-4-11-2 3 2 3m8-6 2 3-2 3',
    center: 'M3 8V3h5m8 0h5v5m0 8v5h-5m-8 0H3v-5M9 9h6v6H9z',
    Desktop: 'M2 4h20v13H2zM12 17v4m-5 0h10',
    Tablet: 'M5 2h14v20H5zM11 19h2',
    Mobile: 'M7 2h10v20H7zM11 5h2m-1 14h.1',
    Layers: 'M3 4h18v16H3zM10 4v16M6 8h1m-1 4h1',
    Inspector: 'M3 4h18v16H3zM14 4v16m3-12h1m-1 4h1',
    add: 'M5 12h14M12 5v14',
    up: 'M5 12l7-7 7 7m-7-7v15',
    down: 'M5 12l7 7 7-7m-7 7V4',
    parent: 'M20 19v-6a4 4 0 0 0-4-4H4m5-5L4 9l5 5',
    out: 'M11 5h9v14h-9m4-7H3m5-5-5 5 5 5',
    children: 'M4 5v6a4 4 0 0 0 4 4h12m-5-5 5 5-5 5',
    copy: 'M9 9h12v12H9zM5 15H3V3h12v2',
    paste: 'M8 5H5v16h14V5h-3M8 3h8v5H8zm1 10h6m-6 4h4',
    duplicate: 'M8 8h13v13H8zM5 16H3V3h13v2m-5 9.5h7m-3.5-3.5v7',
    trash: 'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7',
    'Layout & routing': 'M3 3h18v18H3zM3 9h18M9 9v12',
    'Template packages': 'M3 7l9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5M12 12v10M7.5 4.5l9 5',
    'Drafts and presets': 'M3 11a9 9 0 1 1 2 7M3 5v6h6M12 7v6l4 2',
    'Theme and breakpoints':
        'M12 3a9 9 0 1 0 0 18c5 0-2-7 5-7 7 0 4-11-5-11ZM7 12h.2M10 8h.2m4 0h.2M17 11h.2',
    'Import layers': 'M12 2v13m-5-5 5 5 5-5M4 15v6h16v-6',
    Title: 'M4 8V4h16v4M12 4v16m-4 0h8',
    Heading: 'M5 4v16M19 4v16M5 12h14',
    Text: 'M3 5h18M3 10h13M3 15h18M3 20h10',
    Image: 'M3 4h18v16H3zM3 17l6-6 5 5 3-3 4 4M16 8h.2',
    Link: 'M10 14l4-4M8 11l-3 3a4 4 0 0 0 6 6l3-3m2-4 3-3a4 4 0 0 0-6-6l-3 3',
    Container: 'M3 9V3h6m6 0h6v6m0 6v6h-6m-6 0H3v-6M3 12h.2M21 12h.2M12 3h.2M12 21h.2',
    Columns: 'M3 4h7v16H3zM14 4h7v16h-7z',
    Table: 'M3 4h18v16H3zM3 9h18M3 14h18M9 9v11m6-11v11',
    Component: 'M12 2l4 4-4 4-4-4zM6 8l4 4-4 4-4-4zm12 0 4 4-4 4-4-4zm-6 6 4 4-4 4-4-4z',
    Divider: 'M2 12h20',
    Callout: 'M3 4h18v14h-9l-5 4v-4H3zM12 8v3m0 3h.1',
    Badge: 'M2 5h10l9 9-8 8L2 11zM7 9h.1',
    Quote: 'M4 7h6v6l-4 5m-2-5h6M14 7h6v6l-4 5m-2-5h6',
    List: 'M3 6h.2M3 12h.2M3 18h.2M8 6h13M8 12h13M8 18h13',
    Menu: 'M4 6h16M4 12h16M4 18h16',
    Chart: 'M3 3v18h18M8 16v-4m5 4V5m5 11V9',
    Metric: 'M2 17l7-7 4 4 8-9m-7 0h7v7',
    Require: 'M8 6l-6 6 6 6M16 6l6 6-6 6M14 3l-4 18',
    Block: 'M3 3h18v18H3zM3 9h18M3 15h18',
    Event: 'M14 2 4 14h7l-1 8 10-12h-7z',
};

function designIcon(control, key, label = control.textContent, caption = false) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const line = document.createElementNS(svg.namespaceURI, 'path');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    line.setAttribute('d', designIcons[key]);
    svg.append(line);
    control.classList.add('designIcon');
    control.setAttribute('aria-label', label);
    if (caption) control.prepend(svg);
    else control.replaceChildren(svg);
    return control;
}

// One tooltip per workspace, outside the scrolling rails.
function designTooltips(header, board) {
    const tip = node('div');
    tip.className = 'designTooltip';
    tip.hidden = true;
    tip.setAttribute('aria-hidden', 'true');
    header.append(tip);
    let current;
    function hide(event) {
        if (event?.type === 'scroll' && !event.target.contains(current)) return;
        if (event?.type === 'pointerout' && (event.target !== current || document.activeElement === current))
            return;
        current = null;
        tip.hidden = true;
    }
    function show(event) {
        const control = event.target.closest('.designIcon');
        if (!control || control === current || event.pointerType === 'touch') return;
        if (
            event.type === 'pointerover' &&
            current === document.activeElement &&
            current?.matches(':focus-visible')
        )
            return;
        current = control;
        tip.textContent = control.getAttribute('aria-label');
        tip.hidden = false;
        const rect = control.getBoundingClientRect();
        tip.style.left =
            Math.max(
                6,
                Math.min(innerWidth - tip.offsetWidth - 6, rect.left + (rect.width - tip.offsetWidth) / 2)
            ) + 'px';
        tip.style.top =
            (rect.bottom + tip.offsetHeight + 10 > innerHeight
                ? rect.top - tip.offsetHeight - 6
                : rect.bottom + 6) + 'px';
    }
    for (const root of [header, board]) {
        for (const type of ['focusin', 'pointerover']) root.addEventListener(type, show);
        for (const type of ['focusout', 'pointerout', 'pointerdown', 'dragstart', 'scroll', 'click'])
            root.addEventListener(type, hide, true);
        root.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') hide();
        });
    }
}

function templateNavigator(library, current, insert, openView) {
    const dialog = node('dialog');
    dialog.className = 'templateNavigator';
    dialog.setAttribute('aria-label', 'Template navigator');
    bar(
        dialog,
        node('h2', 'Template navigator'),
        button('Close', () => dialog.close())
    );
    const filters = bar(dialog);
    const search = field(filters, 'Filter templates');
    const views = library.views.filter((view) => view.editable);
    const kind = field(filters, 'Template kind', 'All', ['All', ...new Set(views.map((view) => view.kind))]);
    const scope = field(filters, 'Show', 'All views', [
        'All views',
        'Uses this template',
        'Used by this template',
    ]);
    const links = views.find((view) => view.ref === current)?.uses || [];
    const results = node('div');
    dialog.append(
        node(
            'p',
            'Opening another template pins the current draft. Insert a linked instance to inherit changes from the saved original.'
        ),
        results
    );
    function refresh() {
        results.replaceChildren();
        const query = search.value.trim().toLowerCase();
        for (const view of views) {
            if (!view.ref.toLowerCase().includes(query) || (kind.value !== 'All' && kind.value !== view.kind))
                continue;
            if (
                (scope.selectedIndex === 1 && !view.uses.includes(current)) ||
                (scope.selectedIndex === 2 && !links.includes(view.ref))
            )
                continue;
            const row = bar(results, node('strong', view.ref), node('small', view.kind));
            if (view.ref === current) row.append(node('span', 'Current'));
            else {
                row.append(
                    button('Open', () => {
                        dialog.close();
                        return openView(view);
                    })
                );
                if (view.kind !== 'Layout' && !view.uses.includes(current))
                    row.append(
                        button('Insert linked', () => {
                            insert(view.ref);
                            dialog.close();
                        })
                    );
            }
        }
        if (!results.childElementCount) results.append(node('p', 'No saved designs match these filters.'));
    }
    filters.oninput = refresh;
    refresh();
    document.body.append(dialog);
    dialog.onclose = () => dialog.remove();
    dialog.showModal();
    search.focus();
}

// Per-edge values override the uniform control in the same style scope.
function spacingEditor(parent, current, settings, remember, preview) {
    const box = node('details');
    box.className = 'spacingEditor';
    box.append(node('summary', 'Edge spacing'));
    parent.append(box);
    let region = box;
    for (const property of ['margin', 'padding']) {
        const area = node('div');
        area.className = 'spacingRegion';
        region.append(area);
        area.append(node('small', property));
        for (const side of ['top', 'right', 'bottom', 'left']) {
            const key = property + side[0].toUpperCase() + side.slice(1);
            const input = field(area, property + ' ' + side, current[key] ?? '', null, 'number');
            input.parentElement.className = 'edge-' + side;
            input.setAttribute('aria-label', property + ' ' + side);
            input.title = property + ' ' + side + ' (px)';
            input.placeholder = current[property] || '—';
            input.min = 0;
            input.max = 100;
            input.onfocus = remember;
            input.oninput = () => {
                if (input.value === '') delete settings()[key];
                else settings()[key] = input.value;
                preview();
            };
        }
        region = area;
    }
    region.append(node('span', 'Content'));
}

// Compare rendered geometry and appearance without storing HTML, sample records or images.
function layoutRegression(sheet, key, render, media, widths) {
    const panel = node('details'),
        report = node('div');
    panel.append(
        node('summary', 'Responsive regression checks'),
        node(
            'p',
            'Compare layer dimensions, positions and computed styles at all configured widths. Use the same browser, fonts and sample data. Baselines stay in this browser.'
        )
    );
    sheet.append(panel);
    let busy = false;
    async function check(save) {
        if (busy) return;
        busy = true;
        const storage = key();
        const host = node('div');
        host.className = 'viewCanvas layoutProbe';
        host.inert = true;
        document.body.append(host);
        try {
            const baseline = JSON.parse(localStorage.getItem(storage) || 'null');
            if (save && baseline && !confirm('Replace the saved layout baseline for this template?')) return;
            const root = host.attachShadow({ mode: 'open' });
            const { html } = await render();
            root.innerHTML = '<style>*{animation:none!important;transition:none!important}</style>' + html;
            await media(root);
            await Promise.all([...root.querySelectorAll('img')].map((img) => img.decode().catch(() => {})));
            await document.fonts.ready;
            const samples = {},
                issues = [];
            for (const [device, width] of widths()) {
                host.dataset.device = device;
                host.style.width = width + 'px';
                const bounds = host.getBoundingClientRect();
                if (host.scrollWidth > host.clientWidth + 1)
                    issues.push(device + ' has horizontal overflow.');
                const counts = new Map();
                for (const el of root.querySelectorAll('[data-block]')) {
                    const path = el.dataset.block;
                    const n = counts.get(path) || 0;
                    counts.set(path, n + 1);
                    const id = device + ' / ' + path + ' / ' + (n + 1);
                    const r = el.getBoundingClientRect(),
                        style = getComputedStyle(el);
                    const content = getComputedStyle(el.firstElementChild || el);
                    samples[id] = [r.x - bounds.x, r.y - bounds.y, r.width, r.height]
                        .map(Math.round)
                        .concat(
                            style.backgroundColor,
                            style.borderRadius,
                            style.padding,
                            content.color,
                            content.fontSize,
                            content.fontWeight,
                            content.textAlign
                        );
                    if (r.width && (r.left < bounds.left - 1 || r.right > bounds.right + 1))
                        issues.push(id + ' extends outside the canvas.');
                }
            }
            if (storage !== key()) throw Error('The active view changed. Run the checks again.');
            if (save) localStorage.setItem(storage, JSON.stringify(samples));
            const changes = [];
            if (!save && baseline)
                for (const name of new Set([...Object.keys(samples), ...Object.keys(baseline)])) {
                    if (JSON.stringify(samples[name]) !== JSON.stringify(baseline[name]))
                        changes.push({
                            layer: name,
                            change: !baseline[name] ? 'Added' : !samples[name] ? 'Removed' : 'Changed',
                            before: baseline[name]?.join(' · '),
                            after: samples[name]?.join(' · '),
                        });
                }
            report.replaceChildren(
                node(
                    'strong',
                    save
                        ? 'Layout baseline saved'
                        : !baseline
                          ? 'No baseline saved'
                          : changes.length + ' changed layer measurements'
                ),
                node(
                    'p',
                    issues.length ? issues.join(' ') : 'No horizontal overflow detected at the tested widths.'
                )
            );
            if (changes.length) grid(report, changes, false);
            report.append(
                button('Download comparison', () => downloadData('layout-checks.json', { issues, changes }))
            );
        } finally {
            host.remove();
            busy = false;
        }
    }
    bar(
        panel,
        button('Save layout baseline', () => check(true)),
        button('Check responsive layout', () => check(false))
    );
    panel.append(report);
    return () => report.replaceChildren();
}

// Forward edits to the inspector so scope, history and preview stay in sync.
function quickStyle(actions, inspector) {
    const popup = node('div');
    popup.className = 'quickStyle';
    popup.hidden = true;
    const toggle = designIcon(
        button('Quick styling', () => {
            popup.hidden = !popup.hidden;
            toggle.setAttribute('aria-expanded', String(!popup.hidden));
            if (popup.hidden) return;
            popup.replaceChildren();
            const scope = inspector.querySelector('[aria-label="Style scope"]');
            popup.append(node('strong', 'Quick styling · ' + scope.value));
            for (const [selector, label] of [
                ['fontSize', 'Size'],
                ['weight', 'Weight'],
                ['foreground', 'Text'],
                ['fill', 'Fill'],
                ['padding', 'Padding'],
                ['radius', 'Radius'],
                ['url', 'Local URL'],
            ]) {
                const source = inspector.querySelector('[data-style-key="' + selector + '"]');
                if (!source) continue;
                const input = source.cloneNode(true);
                input.value = source.value;
                input.removeAttribute('data-style-key');
                input.setAttribute('aria-label', 'Quick ' + label);
                const wrap = node('label', label);
                wrap.append(input);
                popup.append(wrap);
                input.onfocus = () => source.onfocus();
                input.oninput = () => {
                    source.value = input.value;
                    source.dispatchEvent(new Event('input', { bubbles: true }));
                };
            }
            popup.querySelector('input')?.focus();
        }),
        'Theme and breakpoints'
    );
    toggle.setAttribute('aria-expanded', 'false');
    popup.onkeydown = (e) => {
        if (e.key === 'Escape') {
            e.stopPropagation();
            toggle.click();
            toggle.focus();
        }
    };
    actions.prepend(toggle);
    actions.parentElement.append(popup);
    return () => {
        popup.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
    };
}

// Sections expand to ordinary editable containers, including after export and restore.
const sectionLayouts = {
    Section: ['Stack', 1],
    Row: ['Row', 2],
    'Two columns': ['Grid', 2],
    'Three columns': ['Grid', 3],
    Hero: ['Stack', 1],
    'Feature cards': ['Grid', 3],
};
function pageSection(name) {
    const [flow, count] = sectionLayouts[name];
    const content = (type, text) => ({ ...designBlock(type), text });
    const section = { ...designBlock('Container'), flow, layerName: name };
    if (name === 'Hero') {
        section.variant = 'Surface';
        section.children = [
            content('Title', 'A new page'),
            content('Text', 'Introduce your project here.'),
            content('Link', 'Get started'),
        ];
    } else if (count === 1) section.children = [content('Heading', 'Section heading')];
    else
        for (let i = 1; i <= count; i++) {
            const column = { ...designBlock('Container'), layerName: 'Column ' + i, flow: 'Stack' };
            if (name === 'Feature cards') {
                column.variant = 'Panel';
                column.children = [
                    content('Heading', 'Feature ' + i),
                    content('Text', 'Describe this feature.'),
                ];
            } else column.children = [content('Text', 'Column ' + i)];
            section.children.push(column);
        }
    return section;
}

function tokenControls(host, get, remember, preview) {
    const panel = node('details');
    panel.append(node('summary', 'Design tokens'));
    const controls = node('div');
    controls.className = 'styleGrid';
    panel.append(
        controls,
        node(
            'p',
            'Use a layer variant to apply these tokens. Publish with Review project palette to update linked designs.'
        )
    );
    host.append(panel);
    const inputs = [];
    for (const [key, label, initial, min, max] of [
        ['surface', 'Surface', '#eef2ff'],
        ['contrast', 'On surface', '#1e3154'],
        ['brand', 'Brand color', '#3152cc'],
        ['onBrand', 'Brand text', '#ffffff'],
        ['spacing', 'Inset', 20, 0, 100],
        ['radius', 'Corners', 12, 0, 100],
        ['display', 'Display size', 24, 10, 96],
        ['body', 'Body size', 16, 10, 48],
    ]) {
        const input = field(controls, label, initial, null, min == null ? 'color' : 'number');
        if (min != null) {
            input.min = min;
            input.max = max;
        }
        input.onfocus = remember;
        input.oninput = () => {
            const tokens = (get().tokens ??= {});
            if (input.value === '') delete tokens[key];
            else tokens[key] = input.value;
            preview();
        };
        inputs.push(() => (input.value = get().tokens?.[key] ?? initial));
    }
    const ratio = node('output');
    ratio.setAttribute('aria-live', 'polite');
    const report = () => {
        const light = (color) => {
            const rgb = color
                .slice(1)
                .match(/../g)
                .map((v) => parseInt(v, 16) / 255)
                .map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
            return rgb[0] * 0.2126 + rgb[1] * 0.7152 + rgb[2] * 0.0722;
        };
        const [surface, text, brand, ink] = [...controls.querySelectorAll('input[type=color]')].map((el) =>
            light(el.value)
        );
        const check = (a, b) => {
            const value = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
            return value.toFixed(2) + ':1' + (value < 4.5 ? ' · check small text' : '');
        };
        ratio.textContent = 'Surface ' + check(surface, text) + ' · Brand ' + check(brand, ink);
    };
    panel.append(ratio);
    controls.addEventListener('input', report);
    const refresh = () => {
        inputs.forEach((update) => update());
        report();
    };
    const presets = bar(panel),
        title = field(presets, 'Token set name'),
        version = field(presets, 'Project token sets', '', []);
    async function list(data = {}) {
        const { items } = await api('sharedDrafts', { scope: 'template.tokens', ...data });
        version.replaceChildren(...items.map((i) => new Option(i.label + ' · ' + i.id.slice(0, 15), i.id)));
    }
    presets.append(
        designIcon(
            button('Save token set', () => {
                if (!title.value.trim()) throw Error('Name the token set first.');
                return list({ label: title.value.trim(), data: { tokens: get().tokens || {} } });
            }),
            'copy'
        ),
        designIcon(
            button('Load token sets', () => list()),
            'paste'
        ),
        designIcon(
            button('Apply token set', async () => {
                if (!version.value) throw Error('Load and select a token set first.');
                const { data } = await api('sharedDrafts', { scope: 'template.tokens', id: version.value });
                if (!data?.tokens || typeof data.tokens !== 'object' || Array.isArray(data.tokens))
                    throw Error('Invalid token set');
                const proposal = { ...get(), tokens: data.tokens };
                await api('renderDesign', { design: proposal, sample: {} });
                remember();
                get().tokens = data.tokens;
                refresh();
                preview();
                panel.dispatchEvent(new Event('input', { bubbles: true }));
            }),
            'Component'
        )
    );
    return refresh;
}

function spacingHandles(el, style, remember, commit) {
    for (const edge of ['Top', 'Right', 'Bottom', 'Left']) {
        const handle = node('button'),
            vertical = ['Top', 'Bottom'].includes(edge);
        const sign = ['Top', 'Left'].includes(edge) ? 1 : -1;
        handle.type = 'button';
        handle.setAttribute('aria-label', 'Adjust ' + edge.toLowerCase() + ' spacing');
        handle.title = 'Drag for padding. Shift adjusts margin.';
        handle.style.cssText =
            'position:absolute;z-index:3;background:#0b9585;border:1px solid white;border-radius:4px;padding:0;touch-action:none;' +
            edge.toLowerCase() +
            ':0;' +
            (vertical
                ? 'left:35%;width:22px;height:6px;cursor:ns-resize'
                : 'top:35%;width:6px;height:22px;cursor:ew-resize');
        handle.onclick = (e) => e.stopPropagation();
        function start(e) {
            const property = e.shiftKey ? 'margin' : 'padding',
                key = property + edge;
            const initial = parseFloat(getComputedStyle(el)[key]) || 0;
            const scale = el.getBoundingClientRect().width / (el.offsetWidth || 1) || 1;
            remember();
            return (delta) => {
                const px = Math.max(
                    0,
                    Math.min(
                        100,
                        Math.round(initial + (delta * (property === 'margin' ? -sign : sign)) / scale)
                    )
                );
                style()[key] = String(px);
                el.style.setProperty(property + '-' + edge.toLowerCase(), px + 'px', 'important');
                handle.title = key + ' ' + px + 'px';
            };
        }
        handle.onpointerdown = (e) => {
            e.preventDefault();
            e.stopPropagation();
            const move = start(e),
                axis = vertical ? 'clientY' : 'clientX';
            handle.setPointerCapture(e.pointerId);
            handle.onpointermove = (m) => move(m[axis] - e[axis]);
            handle.onlostpointercapture = () => {
                handle.onpointermove = null;
                commit();
            };
        };
        handle.onkeydown = (e) => {
            const index = (vertical ? ['ArrowUp', 'ArrowDown'] : ['ArrowLeft', 'ArrowRight']).indexOf(e.key);
            if (index === -1) return;
            e.preventDefault();
            e.stopPropagation();
            start(e)(index ? 1 : -1);
            commit();
        };
        el.append(handle);
    }
}

function componentProperties(host, input, sample) {
    const rows = node('div'),
        panel = node('details');
    panel.append(node('summary', 'Component properties'), rows);
    host.append(panel);
    const render = () => {
        rows.replaceChildren();
        const pairs = input.value.trim()
            ? input.value.split(',').map((pair) => pair.split('=').map((x) => x.trim()))
            : [];
        const complete = ([key, path]) =>
            /^[a-zA-Z][a-zA-Z0-9_]*$/.test(key) &&
            !!path &&
            /^[a-z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_]+)*$/.test(path);
        const sync = () => {
            // Keep the last valid mapping in the preview while a row is being typed.
            const filled = pairs.filter(([key, path]) => key || path);
            if (!filled.every(complete)) return;
            input.value = filled.map(([key, path]) => key + '=' + path).join(', ');
            input.dispatchEvent(new Event('input', { bubbles: true }));
        };
        function row(pair) {
            const line = bar(rows);
            const key = field(line, 'Property name', pair[0]),
                path = field(line, 'Source binding', pair[1] || '');
            const hint = node(
                'small',
                'Enter a name and a source such as customer.name to update the preview.'
            );
            hint.hidden = true;
            hint.setAttribute('role', 'status');
            line.append(hint);
            path.dataset.property = 'true';
            sampleBindings(path, sample);
            for (const control of [key, path]) {
                control.onfocus = () => input.onfocus();
                control.oninput = () => {
                    pair[0] = key.value.trim();
                    pair[1] = path.value.replace(/[{}]/g, '').trim();
                    path.value = pair[1];
                    hint.hidden = complete(pair) || !pair.some(Boolean);
                    sync();
                };
            }
            line.append(
                button('Remove property', () => {
                    input.onfocus();
                    pairs.splice(pairs.indexOf(pair), 1);
                    sync();
                    render();
                })
            );
        }
        pairs.forEach(row);
        rows.append(
            button('Add property', () => {
                const pair = ['', ''];
                pairs.push(pair);
                row(pair);
            })
        );
    };
    panel.ontoggle = render;
    input.addEventListener('change', render);
}

function componentVariants(host, block, remember, preview, draw) {
    const box = node('details'),
        rows = node('div');
    box.append(
        node('summary', 'Fixed properties and variants'),
        node('p', 'Fixed values and mapped properties replace the default view data.'),
        rows
    );
    host.append(box);
    const render = () => {
        rows.replaceChildren();
        (block.constants || []).forEach((item, i) => {
            const line = bar(rows),
                key = field(line, 'Fixed property', item.name),
                type = field(line, 'Property type', item.type, ['Text', 'Integer', 'Number', 'Boolean']);
            const value = field(
                line,
                'Fixed value',
                item.value,
                item.type === 'Boolean' ? ['true', 'false'] : null
            );
            for (const el of [key, type, value]) el.onfocus = remember;
            type.onchange = () => {
                item.type = type.value;
                item.value = type.value === 'Boolean' ? 'true' : type.value === 'Text' ? '' : '0';
                render();
                preview();
            };
            key.oninput = value.oninput = () => {
                item.name = key.value.trim();
                item.value = value.value;
                preview();
            };
            line.append(
                button('Remove fixed value', () => {
                    remember();
                    block.constants.splice(i, 1);
                    render();
                    preview();
                })
            );
        });
    };
    render();
    box.append(
        button('Add fixed value', () => {
            remember();
            (block.constants ??= []).push({ name: '', type: 'Text', value: '' });
            render();
        })
    );
    const name = field(box, 'Component variant name'),
        pick = field(box, 'Saved component variant', '', []);
    const scope = 'variants.' + block.reference;
    const refresh = async () => {
        const { items } = await api('sharedDrafts', { scope });
        pick.replaceChildren(...items.map((i) => new Option(i.label, i.id)));
    };
    box.ontoggle = run(async () => {
        if (box.open) await refresh();
    });
    bar(
        box,
        button('Save variant', async () => {
            if (!name.value.trim()) throw Error('Name the component variant.');
            const { constants = [], slots = {}, props = '', variant = '', style = 'Plain' } = block;
            await api('sharedDrafts', {
                scope,
                label: name.value.trim(),
                data: { constants, slots, props, variant, style },
            });
            await refresh();
        }),
        button('Apply variant', async () => {
            if (!pick.value) throw Error('Select a saved variant.');
            const { data } = await api('sharedDrafts', { scope, id: pick.value });
            remember();
            Object.assign(block, data);
            draw();
        })
    );
}

// Keep library references explicit so loading a new version is undoable.
function layerLibrary(host, block, remember, draw) {
    const box = node('details');
    box.append(node('summary', 'Shared sections and logic'));
    host.append(box);
    const scope = 'template.layer-library';
    const label = field(box, 'Library name', block.sharedName || block.layerName || '');
    const versions = field(box, 'Saved version', '', []);
    const keys = ['when', 'whenOp', 'whenValue', 'compareKey', 'transform', 'repeat'];
    const refresh = async () => {
        const { items } = await api('sharedDrafts', { scope });
        versions.replaceChildren(...items.map((i) => new Option(i.label + ' · ' + i.id.slice(0, 15), i.id)));
    };
    box.ontoggle = run(async () => {
        if (box.open) await refresh();
    });
    async function save(logic) {
        if (!label.value.trim()) throw Error('Name the shared section or logic preset.');
        const data = logic
            ? Object.fromEntries(keys.map((k) => [k, block[k] || '']))
            : structuredClone(block);
        await api('sharedDrafts', {
            scope,
            label: (logic ? 'Logic · ' : 'Section · ') + label.value.trim(),
            data: { logic, layer: data, name: label.value.trim() },
        });
        await refresh();
    }
    async function load(latest) {
        if (!versions.value) throw Error('Choose a library version.');
        const { data } = await api('sharedDrafts', { scope, id: versions.value });
        if (latest && (data.logic || !block.sharedName || data.name !== block.sharedName))
            throw Error('Select the latest matching section.');
        if (block.locked) throw Error('Unlock the selected layer first.');
        if (!data.logic && !confirm('Replace the selected layer and its children with this section?')) return;
        remember();
        if (data.logic) {
            for (const key of keys)
                if (key !== 'repeat' || block.type === 'Container') block[key] = data.layer[key];
        } else {
            for (const key of Object.keys(block)) delete block[key];
            Object.assign(block, data.layer, { sharedName: data.name });
        }
        draw();
    }
    bar(
        box,
        designIcon(
            button('Save section', () => save(false)),
            'Component'
        ),
        designIcon(
            button('Save logic', () => save(true)),
            'split'
        ),
        designIcon(
            button('Use version', () => load(false)),
            'paste'
        )
    );
    if (block.type === 'Container')
        box.append(
            designIcon(
                button('Insert saved section', async () => {
                    if (!versions.value || block.locked)
                        throw Error('Select a saved section and unlock the container.');
                    const { data } = await api('sharedDrafts', { scope, id: versions.value });
                    if (data.logic || !data.layer) throw Error('Choose a section instead of a logic preset.');
                    remember();
                    (block.children ??= []).push({ ...data.layer, sharedName: data.name });
                    draw();
                }),
                'Component'
            )
        );
    if (block.sharedName)
        box.append(
            button('Refresh ' + block.sharedName, async () => {
                await refresh();
                const latest = [...versions.options].find((opt) =>
                    opt.text.startsWith('Section · ' + block.sharedName + ' · ')
                );
                if (!latest) throw Error('No matching section version found.');
                versions.value = latest.value;
                await load(true);
            })
        );
}

// Keep a single field contract for this tab. Never copy response values into designs or storage.
let templateFields = [];
function templateMapping(host, keys) {
    const valid = [...new Set(keys)].filter((k) => /^[A-Za-z_][A-Za-z0-9_]*$/.test(k));
    if (!valid.length) return;
    const panel = node('details');
    panel.append(
        node('summary', 'Map template fields'),
        node(
            'p',
            'Select fields for record and rows. Only names transfer to Templates. Provide these fields in your handler at runtime.'
        )
    );
    const inputs = valid.slice(0, 100).map((k) => field(panel, k, false, null, 'checkbox'));
    panel.append(
        button('Use in Templates', async () => {
            const fields = valid.filter((_, i) => inputs[i]?.checked);
            if (!fields.length || fields.length > 12) throw Error('Select 1–12 fields.');
            templateFields = fields;
            await tool('Templates');
            message('Open Record data and dependencies to insert a bound grid.');
        })
    );
    host.append(panel);
}
