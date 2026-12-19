import { DOMSerializer } from '@tiptap/pm/model';
import { Selection } from '@tiptap/pm/state';
import { closeHistory } from '@tiptap/pm/history';
import {
    ListTree, Monitor, Tablet, Smartphone, Scan, GripVertical, ArrowUp, ArrowDown,
    Copy, CopyPlus, Trash2, Palette, Pencil, Heading2, Pilcrow, Plus, X
} from 'lucide';
import { button, element, panel, report } from './controls.js';

export function workspace(ctx) {
    const { config } = ctx;
    const updates = [];
    if (config.outline) updates.push(outline(ctx));
    if (config.devicePreview) updates.push(devices(ctx));
    if (config.contextMenu || config.blockEditing) updates.push(blockTools(ctx));
    return mode => updates.forEach(update => update(mode));
}

function outline({ editor, header, area }) {
    const shell = element('div', 'le-workspace');
    const sidebar = element('div', 'le-outline');
    sidebar.setAttribute('role', 'navigation');
    sidebar.setAttribute('aria-label', 'Document headings');
    const list = element('div');
    const toggle = button('Document outline', ListTree, () => {
        opened = !opened;
        update();
    });
    let opened = false, writing = false;
    sidebar.append(element('strong', '', 'Outline'), button('Close outline', X, () => toggle.click()), list);
    editor.localize(sidebar);
    area.before(shell);
    shell.append(sidebar, area);
    (header.querySelector('.le-utilities') || header).prepend(toggle);
    function render() {
        if (sidebar.hidden) return;
        list.replaceChildren();
        editor.state.doc.descendants((node, pos) => {
            if (node.type.name !== 'heading') return;
            const jump = button(node.textContent.trim() || editor.t('Untitled heading'), null, () => {
                if (getComputedStyle(sidebar).position === 'absolute') toggle.click();
                editor.chain().focus().setTextSelection(pos + 1).run();
                editor.view.nodeDOM(pos)?.scrollIntoView({block:'center'});
            });
            jump.prepend(element('small', '', 'H' + node.attrs.level));
            jump.style.paddingInlineStart = (.4 + .45 * (node.attrs.level - 1)) + 'rem';
            list.append(jump);
        });
        if (!list.childElementCount) list.append(element('p', '', editor.t('Add headings to navigate your article.')));
    }
    function update() {
        toggle.hidden = !writing;
        sidebar.hidden = !writing || !opened;
        toggle.setAttribute('aria-pressed', String(!sidebar.hidden));
        render();
    }
    editor.on('update', render);
    return mode => { writing = mode === 'Write'; update(); };
}

function devices({ editor, header, area, preview }) {
    const group = element('div', 'le-devices');
    group.setAttribute('role', 'group');
    group.setAttribute('aria-label', 'Preview width');
    const readout = element('span');
    const frame = element('div', 'le-device-frame');
    preview.before(frame);
    frame.append(preview);
    header.firstElementChild.after(group);
    function choose(active, width) {
        for (const item of group.querySelectorAll('button')) item.setAttribute('aria-pressed', String(item === active));
        frame.style.width = width ? width + 'px' : '100%';
        readout.textContent = width ? width + ' px' : editor.t('Fit');
        area.scrollLeft = 0;
    }
    for (const [name, glyph, width] of [['Fit editor', Scan, 0], ['Mobile', Smartphone, 390],
        ['Tablet', Tablet, 768], ['Desktop', Monitor, 1280]]) {
        const control = button(name, glyph, () => choose(control, width));
        group.append(control);
    }
    group.append(readout);
    choose(group.firstChild, 0);
    return mode => {
        group.hidden = frame.hidden = mode !== 'Preview';
        if (frame.hidden) area.scrollLeft = 0;
    };
}

function styleBlock(editor, node, pos) {
    const ui = panel(editor, 'Block style',
        '<label>Background<input type="color" name="color"></label>' +
        '<label><input type="checkbox" name="clear"> No background</label>' +
        '<label>Space below<select name="spacing"><option value="">Default</option>' +
        [0,4,8,12,16,24,32].map(n => '<option value="'+n+'px">'+n+' px</option>').join('') + '</select></label>',
        'Apply', data => {
            if (editor.state.doc.nodeAt(pos) !== node) return;
            editor.view.dispatch(editor.state.tr.setNodeMarkup(pos, null, {
                ...node.attrs, backgroundColor: data.clear ? null : data.color, marginBottom: data.spacing || null
            }));
        });
    const color = ui.get('[name=color]');
    const clear = ui.get('[name=clear]');
    const rgb = node.attrs.backgroundColor?.match(/\d+/g);
    color.value = node.attrs.backgroundColor?.startsWith('rgb')
        ? '#' + rgb.map(n => Number(n).toString(16).padStart(2, '0')).join('')
        : node.attrs.backgroundColor || '#e0f1ec';
    clear.checked = !node.attrs.backgroundColor;
    color.oninput = () => { clear.checked = false; };
    ui.get('select').value = node.attrs.marginBottom || '';
}

async function copyBlock(editor, node) {
    const wrapper = element('div');
    wrapper.append(DOMSerializer.fromSchema(editor.schema).serializeNode(node));
    const text = node.textContent || node.attrs.alt || node.attrs.src || '';
    if (!navigator.clipboard) throw Error('Copy requires HTTPS or localhost.');
    if (!navigator.clipboard.write || !window.ClipboardItem) return navigator.clipboard.writeText(text);
    await navigator.clipboard.write([new ClipboardItem({
        'text/html': new Blob([wrapper.innerHTML], {type:'text/html'}),
        'text/plain': new Blob([text], {type:'text/plain'})
    })]);
}

// Positions refer to whole top-level nodes so a drag cannot split a table or list.
function blockTools({ editor, root, area, config }) {
    const dom = editor.view.dom;
    const popup = element('div', 'le-block-menu');
    popup.popover = 'auto';
    popup.setAttribute('role', 'group');
    popup.setAttribute('aria-label', editor.t('Block actions'));
    root.append(popup);
    let current, drag;
    const grip = button(editor.t('Block actions'), GripVertical, () => {
        if (!current) return;
        const rect = grip.getBoundingClientRect();
        open(current, rect.right + 4, rect.top);
    });
    const marker = element('div', 'le-block-marker');
    marker.hidden = grip.hidden = true;
    const hide = () => {
        grip.hidden = marker.hidden = true;
        current = drag = null;
        if (popup.matches(':popover-open')) popup.hidePopover();
    };
    function blockAt(position) {
        const { doc } = editor.state;
        const resolved = doc.resolve(Math.min(position, doc.content.size - 1));
        const pos = resolved.depth ? resolved.before(1) : resolved.pos;
        return { pos, node:doc.nodeAt(pos), el:editor.view.nodeDOM(pos) };
    }
    function target(event) {
        let el = event.target;
        if (el !== dom && dom.contains(el)) {
            while (el.parentElement !== dom) el = el.parentElement;
            return blockAt(editor.view.posAtDOM(dom, Array.prototype.indexOf.call(dom.childNodes, el)));
        }
        const hit = editor.view.posAtCoords({left:event.clientX, top:event.clientY});
        if (hit) return blockAt(hit.pos);
    }
    function apply(tr, pos) {
        tr.setSelection(Selection.near(tr.doc.resolve(Math.min(pos, tr.doc.content.size))));
        editor.view.dispatch(closeHistory(tr).scrollIntoView());
        editor.view.focus();
    }
    function move({ node, pos }, to) {
        const end = pos + node.nodeSize;
        if (to >= pos && to <= end) return;
        const dest = to > pos ? to - node.nodeSize : to;
        apply(editor.state.tr.delete(pos, end).insert(dest, node), dest);
    }
    function open(item, x, y) {
        if (!item) return;
        const { node, pos } = item;
        const end = pos + node.nodeSize;
        const { doc } = editor.state;
        popup.replaceChildren();
        function action(label, glyph, run, disabled = false) {
            const control = button(label, glyph, () => {
                hide();
                if (doc === editor.state.doc) run();
            });
            control.append(label);
            control.disabled = disabled;
            editor.localize(control);
            popup.append(control);
        }
        if (node.type.name === 'image') {
            action('Edit image', Pencil, () => {
                editor.chain().setNodeSelection(pos).run();
                root.querySelector('.le-image-tools [data-le-command="Edit image"]').click();
            });
        }
        if (['paragraph','heading'].includes(node.type.name)) {
            const heading = node.type.name === 'heading';
            action(heading ? 'Turn into paragraph' : 'Turn into heading', heading ? Pilcrow : Heading2, () =>
                editor.chain().focus().setTextSelection(pos + 1).toggleHeading({level:node.attrs.level || 2}).run());
            action('Block style', Palette, () => styleBlock(editor, node, pos));
        }
        if (node.type.name === 'table') {
            action('Insert row below', Plus, () => {
                const cell = item.cellPos ?? editor.state.selection.from;
                const at = cell > pos && cell < end ? cell : pos + 4;
                editor.chain().focus().setTextSelection(at).addRowAfter().run();
            });
        }
        action('Insert paragraph below', Plus, () => apply(editor.state.tr.insert(end, editor.schema.nodes.paragraph.create()), end + 1));
        action('Copy block', Copy, () => copyBlock(editor, node).catch(error=>report(editor,error)));
        action('Duplicate block', CopyPlus, () => apply(editor.state.tr.insert(end, node), end));
        const before = doc.resolve(pos).nodeBefore, after = doc.resolve(end).nodeAfter;
        action('Move up', ArrowUp, () => move(item, pos - before.nodeSize), !before);
        action('Move down', ArrowDown, () => move(item, end + after.nodeSize), !after);
        action('Remove block', Trash2, () => apply(editor.state.tr.delete(pos, end), pos));
        popup.showPopover();
        popup.style.left = Math.max(6, Math.min(x, innerWidth - popup.offsetWidth - 6)) + 'px';
        popup.style.top = Math.max(6, Math.min(y, innerHeight - popup.offsetHeight - 6)) + 'px';
        popup.querySelector('button').focus({preventScroll:true});
    }
    popup.onkeydown = event => {
        if (event.key === 'Escape') {
            event.stopPropagation();
            hide();
            editor.view.focus();
        }
        const buttons = [...popup.querySelectorAll('button:enabled')];
        if (['ArrowUp','ArrowDown'].includes(event.key)) {
            event.preventDefault();
            const delta = event.key === 'ArrowUp' ? -1 : 1;
            buttons[(buttons.indexOf(event.target) + delta + buttons.length) % buttons.length].focus();
        }
    };
    popup.onfocusout = event => {
        if (event.relatedTarget && !popup.contains(event.relatedTarget)) popup.hidePopover();
    };
    if (config.contextMenu) dom.addEventListener('contextmenu', event => {
        if (event.shiftKey || !editor.state.selection.empty && !editor.state.selection.node) return;
        event.preventDefault();
        const item = target(event);
        const cell = event.target.closest("td,th");
        if (item && cell) item.cellPos = editor.view.posAtDOM(cell, 0) + 1;
        open(item, event.clientX, event.clientY);
    });
    dom.addEventListener('keydown', event => {
        if (!(event.altKey && event.key === 'F10')) return;
        event.preventDefault();
        const pos = editor.state.selection.from;
        const item = blockAt(pos);
        if (item) {
            const rect = item.el.getBoundingClientRect();
            open(item, rect.left, rect.top);
        }
    });
    if (config.blockEditing) {
        dom.classList.add('le-has-grip');
        grip.className = 'le-block-grip';
        grip.title = editor.t('Drag to move or click for block actions (Alt+F10)');
        area.append(grip, marker);
        function showGrip(event) {
            if (drag || popup.matches(':popover-open')) return;
            current = target(event);
            if (!current) { grip.hidden = true; return; }
            const offset = current.el.getBoundingClientRect().top - area.getBoundingClientRect().top;
            grip.style.top = Math.max(0, area.scrollTop + offset) + 'px';
            grip.hidden = false;
        }
        dom.addEventListener('pointermove', event => { if (!event.buttons) showGrip(event); });
        dom.addEventListener('pointerup', showGrip);
        area.addEventListener('pointerleave', () => { if (!drag && !popup.matches(':popover-open')) grip.hidden = true; });
        grip.onpointerdown = event => {
            if (!current || event.button !== 0) return;
            drag = { start:event.clientY, item:current };
            grip.setPointerCapture(event.pointerId);
        };
        grip.onpointermove = event => {
            if (!drag || Math.abs(event.clientY - drag.start) < 5 && drag.to === undefined) return;
            const box = area.getBoundingClientRect();
            if (event.clientY < box.top + 24) area.scrollTop -= 16;
            if (event.clientY > box.bottom - 24) area.scrollTop += 16;
            const hit = editor.view.posAtCoords({
                left:box.left + 44, top:Math.max(box.top + 1, Math.min(event.clientY, box.bottom - 1))
            });
            if (!hit) return;
            const block = blockAt(hit.pos);
            const rect = block.el.getBoundingClientRect();
            const before = event.clientY < rect.top + rect.height / 2;
            drag.to = before ? block.pos : block.pos + block.node.nodeSize;
            const edge = before ? rect.top : rect.bottom;
            marker.style.top = (area.scrollTop + edge - box.top) + 'px';
            marker.hidden = false;
        };
        grip.onpointercancel = hide;
        grip.onpointerup = () => {
            const drop = drag;
            drag = null;
            if (drop?.to === undefined) return;
            hide();
            move(drop.item, drop.to);
        };
    }
    editor.on('transaction', ({transaction}) => { if (transaction.docChanged) hide(); });
    return hide;
}
