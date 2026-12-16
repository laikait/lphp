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
    row.append(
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
        'Tablet',
        'Mobile',
        'Hover',
        'Focus',
        'Active',
    ]);
    const props = node('div');
    panel.append(props);
    const settings = () => (scope.value === 'Base' ? b : ((b.variants ??= {})[scope.value] ??= {}));
    const keys = [
        'padding',
        'radius',
        'fontSize',
        'span',
        'zoom',
        'animation',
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
            ...(scope.value === 'Tablet' || scope.value === 'Mobile'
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
            input.onfocus = remember;
            input.oninput = () => {
                settings()[key] = input.type === 'checkbox' ? input.checked : input.value;
                preview();
            };
        }
        props.append(
            button('Reset styling', () => {
                remember();
                const target = settings();
                for (const key of keys) delete target[key];
                refresh();
                preview();
            })
        );
    }
    scope.onchange = () => {
        if (['Base', 'Tablet', 'Mobile'].includes(scope.value))
            device.value = scope.value === 'Base' ? 'Desktop' : scope.value;
        refresh();
        preview();
    };
    refresh();
}

function canvasEditing(el, b, selected, remember, commit, device, columns) {
    const style = () => (device.value === 'Desktop' ? b : ((b.variants ??= {})[device.value] ??= {}));
    const current = () =>
        Number(
            (device.value === 'Desktop' ? null : b.variants?.[device.value]?.span) ||
                (device.value === 'Mobile' ? b.variants?.Tablet?.span : null) ||
                b.span ||
                100
        );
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

function designAudit(panel, design) {
    const issues = [];
    let headings = 0;
    function visit(blocks, path = '') {
        blocks.forEach((b, i) => {
            const id = path + (i + 1);
            if (b.type === 'Title') headings++;
            if (b.type === 'Image' && !b.text?.trim()) issues.push('Image ' + id + ' has no description.');
            if (b.type === 'Link' && !b.text?.trim()) issues.push('Link ' + id + ' needs a label.');
            if (b.fontSize && Number(b.fontSize) < 12) issues.push('Layer ' + id + ' uses small text.');
            if (b.type === 'Container') visit(b.children, id + '.');
        });
    }
    visit(design.blocks);
    if (headings > 1) issues.push('Use one main page heading.');
    const luminance = (color) => {
        const rgb = color
            .slice(1)
            .match(/../g)
            .map((part) => parseInt(part, 16) / 255)
            .map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
        return 0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2];
    };
    const a = luminance(design.background || '#ffffff'),
        b = luminance(design.ink || '#182b45');
    if ((Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05) < 4.5)
        issues.push('Page text contrast is below 4.5 to 1.');
    panel.replaceChildren(
        node('summary', 'Design checks · ' + issues.length),
        ...issues.map((issue) => node('p', issue)),
        node('p', 'Check keyboard focus and verify final colors at all three widths.')
    );
}
