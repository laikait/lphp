import { Extension } from '@tiptap/core';
import {
    Rows3, Columns3, TableProperties, ChevronDown, TableCellsMerge, TableCellsSplit,
    PaintBucket, Eraser, Trash2, MoveVertical, MoveHorizontal, ArrowUpFromLine,
    ArrowDownFromLine, ArrowLeftFromLine, ArrowRightFromLine, PanelTop, PanelLeft,
    Square, Paintbrush, Grid2X2, TabletSmartphone, Calculator, ArrowDownAZ,
    ArrowDownZA, FileSpreadsheet, TableConfig
} from 'lucide';
import { button, element, icon, menu, panel, report, orderList } from './controls.js';

export const CellFill = Extension.create({
    name: 'cellFill',
    addGlobalAttributes() {
        const prop = (name,css) => ({
            default:null, parseHTML:el=>el.style[name] || null,
            renderHTML:attrs=>attrs[name] ? {style:css + ': ' + attrs[name]} : {}
        });
        return [{
            types: ['tableCell', 'tableHeader'],
            attributes: {
                border:prop('border','border'), padding:prop('padding','padding'),
                verticalAlign:prop('verticalAlign','vertical-align'),
                fill: {
                    default: null,
                    parseHTML: el => el.style.backgroundColor || null,
                    renderHTML: attrs => attrs.fill ? { style: 'background-color: ' + attrs.fill } : {}
                }
            }
        }];
    }
});

export function tableDialog(editor) {
    const modal = element('dialog', 'le-dialog le-insert-table');
    modal.setAttribute('aria-label', 'Insert table');
    const form = element('form');
    form.method = 'dialog';
    const title = element('h3', '', 'Insert table');
    const dimensions = element('span');
    title.append(dimensions);
    const grid = element('div', 'le-matrix');
    grid.setAttribute('aria-hidden', 'true');
    const fields = element('div', 'le-dimensions');
    function dimension(name, limit) {
        const label = element('label', '', name);
        const field = element('input');
        field.type = 'number';
        field.required = true;
        field.min = 1;
        field.max = limit;
        field.value = 3;
        field.oninput = () => paint();
        label.append(field);
        fields.append(label);
        return field;
    }
    const rows = dimension('Rows', 50);
    const columns = dimension('Columns', 20);
    function paint(height = rows.valueAsNumber, width = columns.valueAsNumber) {
        dimensions.textContent = (height || '–') + ' × ' + (width || '–');
        for (const [i, tile] of [...grid.children].entries()) {
            tile.classList.toggle('le-marked', Math.floor(i / 8) < height && i % 8 < width);
        }
    }
    for (let row = 1; row <= 6; row++) {
        for (let column = 1; column <= 8; column++) {
            const tile = element('span');
            tile.onpointerenter = () => paint(row, column);
            tile.onclick = () => {
                rows.value = row;
                columns.value = column;
                paint();
            };
            grid.append(tile);
        }
    }
    grid.onpointerleave = () => paint();
    paint();
    const header = element('label', 'le-first-row');
    const check = element('input');
    check.type = 'checkbox';
    check.checked = true;
    header.append(check, 'Use first row as header');
    const actions = element('div', 'le-table-actions');
    const insert = button('Insert table');
    insert.type = 'submit';
    actions.append(button('Cancel', null, () => modal.close()), insert);
    form.append(title, grid, fields, header, actions);
    modal.append(form);
    form.onsubmit = event => {
        event.preventDefault();
        modal.close();
        editor.chain().focus().insertTable({
            rows: rows.valueAsNumber, cols: columns.valueAsNumber, withHeaderRow: check.checked
        }).run();
    };
    modal.onclose = () => {
        modal.remove();
        if (!editor.isDestroyed) editor.commands.focus();
    };
    document.body.append(modal);
    editor.localize(modal);
    modal.showModal();
}

export function tableToolbar(editor, bar) {
    bar.setAttribute('role', 'group');
    bar.setAttribute('aria-label', 'Table tools');
    function commands(label, glyph, options) {
        const wrapper = element('div', 'le-table-menu');
        const select = menu(label, [['', label], ...options], value => {
            if (value === 'reorderRows' || value === 'reorderColumns') reorder(editor, value === 'reorderRows');
            else if (value === 'formula') formula(editor);
            else if (value === 'border') cellBorder(editor);
            else if (value === 'layout') tableLayout(editor);
            else if (value === 'style') tableStyle(editor);
            else if (['asc','desc','csv'].includes(value)) arrange(editor,value).catch(report);
            else if (value) editor.chain().focus()[value]().run();
            select.value = '';
        });
        select.options[0].hidden = true;
        options.forEach(([, title, symbol, fallback], index) => {
            const option = select.options[index + 1];
            if (CSS.supports('appearance', 'base-select')) option.prepend(icon(symbol));
            else option.prepend(fallback + ' ');
        });
        wrapper.append(icon(glyph), label, icon(ChevronDown), select);
        bar.append(wrapper);
    }
    commands('Rows', Rows3, [
        ['reorderRows', 'Reorder rows', MoveVertical, '↕'],
        ['addRowBefore', 'Insert row above', ArrowUpFromLine, '↑'],
        ['addRowAfter', 'Insert row below', ArrowDownFromLine, '↓'],
        ['deleteRow', 'Delete row', Trash2, '×']
    ]);
    commands('Columns', Columns3, [
        ['reorderColumns', 'Reorder columns', MoveHorizontal, '↔'],
        ['addColumnBefore', 'Insert column left', ArrowLeftFromLine, '←'],
        ['addColumnAfter', 'Insert column right', ArrowRightFromLine, '→'],
        ['deleteColumn', 'Delete column', Trash2, '×']
    ]);
    commands('Headers', TableProperties, [
        ['toggleHeaderRow', 'Toggle header row', PanelTop, '⬒'],
        ['toggleHeaderColumn', 'Toggle header column', PanelLeft, '◧'],
        ['toggleHeaderCell', 'Toggle header cell', Square, '□']
    ]);
    commands('Table', TableConfig, [
        ['style', 'Style and spacing', Paintbrush, '✎'],
        ['border', 'Cell borders', Grid2X2, '⊞'],
        ['layout', 'Sticky and mobile layout', TabletSmartphone, '▯'],
        ['formula', 'Formula', Calculator, '∑'],
        ['asc', 'Sort column A–Z', ArrowDownAZ, '⇡'],
        ['desc', 'Sort column Z–A', ArrowDownZA, '⇣'],
        ['csv', 'Export CSV', FileSpreadsheet, '⇩']
    ]);
    const cells = element('div', 'le-cell-tools');
    const merge = button('Merge selected cells', TableCellsMerge, () => editor.chain().focus().mergeCells().run());
    const split = button('Split merged cell', TableCellsSplit, () => editor.chain().focus().splitCell().run());
    const fill = element('div', 'le-cell-fill');
    const color = element('input');
    color.type = 'color';
    color.title = 'Cell background color';
    color.setAttribute('aria-label', color.title);
    color.value = '#bee9df';
    const setFill = value => editor.chain().focus().setCellAttribute('fill', value).run();
    color.onchange = () => setFill(color.value);
    fill.append(icon(PaintBucket), color);
    cells.append(merge, split, fill, button('Clear cell color', Eraser, () => setFill(null)));
    const remove = button('Remove table', Trash2, () => editor.chain().focus().deleteTable().run());
    remove.className = 'le-remove-table';
    bar.append(cells, remove);
    return () => {
        merge.disabled = !editor.can().mergeCells();
        split.disabled = !editor.can().splitCell();
        const value = editor.getAttributes('tableHeader').fill || editor.getAttributes('tableCell').fill;
        const rgb = value?.match(/^rgb\((\d+),\s*(\d+),\s*(\d+)\)$/);
        color.value = rgb ? '#' + rgb.slice(1).map(n => Number(n).toString(16).padStart(2, '0')).join('') : value || '#bee9df';
        fill.style.setProperty('--cell-fill', color.value);
    };
}

function tableInfo(editor) {
    const { $from } = editor.state.selection;
    for (let level = $from.depth; level > 0; level--) {
        if ($from.node(level).type.name === 'table') {
            return { node:$from.node(level), pos:$from.before(level), column:$from.index(level+1) };
        }
    }
    throw Error('Click inside the table first.');
}

function tableStyle(editor) {
    const ui = panel(editor, 'Table appearance', [
        '<label>Preset<select name="preset"><option>Classic</option><option>Striped</option><option>Ocean</option><option>Minimal</option></select></label>',
        '<label>Border color<input type="color" name="color" value="#c6d4dd"></label>',
        '<label>Border style<select name="line"><option>solid</option><option>dotted</option><option>dashed</option><option>double</option></select></label>',
        '<label>Border width (px)<input name="width" type="number" min="0" max="5" value="1" required></label>',
        '<label>Cell padding<select name="padding"><option>8px</option><option>4px</option><option>12px</option><option>16px</option><option>24px</option></select></label>',
        '<label>Vertical alignment<select name="align"><option>middle</option><option>top</option><option>bottom</option></select></label>'
    ].join(''), 'Apply to table', data => {
        const {node,pos} = tableInfo(editor);
        const tr = editor.state.tr;
        node.forEach((row, offset, index) => row.forEach((cell, col) => {
            const header = cell.type.name === 'tableHeader';
            const fill = data.preset === 'Classic' ? cell.attrs.fill :
                data.preset === 'Minimal' ? null : header ? (data.preset === 'Ocean' ? '#bde4ef' : '#dae5e8') :
                index % 2 ? (data.preset === 'Ocean' ? '#edf9fc' : '#f1f5f7') : null;
            tr.setNodeMarkup(pos + 2 + offset + col, null, { ...cell.attrs, fill, padding:data.padding,
                verticalAlign:data.align, border:data.width + 'px ' + data.line + ' ' + data.color });
        }));
        editor.view.dispatch(tr);
        editor.view.focus();
    });
    ui.get('select').onchange = e => {
        ui.get('[name=width]').value = e.target.value === 'Minimal' ? 0 : 1;
        ui.get('[name=color]').value = e.target.value === 'Ocean' ? '#81bccb' : '#c6d4dd';
    };
}

async function arrange(editor, name) {
    const {node,pos,column} = tableInfo(editor);
    const rows = node.content.content.slice();
    if (name === 'csv') {
        const { exportCSV } = await import('./laika-transfers.js');
        return exportCSV(rows.map(row=>row.content.content.map(cell=>cell.textContent)));
    }
    if (rows.some(row => row.content.content.some(cell => cell.attrs.rowspan > 1 || cell.attrs.colspan > 1))) {
        throw Error('Split merged cells before sorting.');
    }
    const header = rows[0].content.content.every(c=>c.type.name === 'tableHeader') ? rows.shift() : null;
    const collator = new Intl.Collator(undefined,{numeric:true,sensitivity:'base'});
    rows.sort((a,b)=>(name === 'asc' ? 1 : -1) * collator.compare(a.child(column).textContent,b.child(column).textContent));
    if (header) rows.unshift(header);
    editor.view.dispatch(editor.state.tr.replaceWith(pos,pos+node.nodeSize,node.type.create(node.attrs,rows)));
    editor.view.focus();
}

function rectangular(node) {
    return node.content.content.every(row => row.content.content.every(cell =>
        cell.attrs.rowspan === 1 && cell.attrs.colspan === 1));
}

function reorder(editor, byRow) {
    const {node, pos} = tableInfo(editor);
    if (!rectangular(node)) return report(Error('Split merged cells before reordering.'));
    const rows = node.content.content;
    const order = Array.from({length:byRow ? rows.length : rows[0].childCount}, (_, i) => i);
    const ui = panel(editor, byRow ? 'Reorder rows' : 'Reorder columns',
        '<small>Drag a row or use the arrows to reorder.</small><div></div>', 'Apply', () => {
            const items = byRow ? order.map(i => rows[i]) : rows.map(row =>
                row.type.create(row.attrs, order.map(i => row.child(i))));
            editor.view.dispatch(editor.state.tr.replaceWith(pos, pos + node.nodeSize, node.type.create(node.attrs, items)));
            editor.view.focus();
        });
    orderList(ui.get('div'), order, i => {
        const sample = byRow ? rows[i].content.content.map(c => c.textContent).filter(Boolean).join(' · ') : rows[0].child(i).textContent;
        return sample.slice(0,100) || (byRow ? 'Row ' : 'Column ') + (i + 1);
    });
}

function tableLayout(editor) {
    const {node, pos} = tableInfo(editor);
    const ui = panel(editor, 'Table layout',
        '<label><input type="checkbox" name="sticky"> Keep the first header row visible</label>' +
        '<label><input type="checkbox" name="stack"> Stack cells on narrow screens</label>' +
        '<small>See the result in Preview. Use a header row for mobile labels.</small>', 'Apply', ({sticky, stack}) => {
            if (stack && !rectangular(node)) throw Error('Split merged cells before stacking.');
            if (sticky && !node.firstChild.content.content.every(c => c.type.name === 'tableHeader')) {
                throw Error('Enable a header row in Headers first.');
            }
            const layout = sticky && stack ? 'both' : sticky ? 'sticky' : stack ? 'stack' : null;
            editor.view.dispatch(editor.state.tr.setNodeMarkup(pos, null, {...node.attrs, layout}));
        });
    for (const flag of ['sticky','stack']) ui.get('[name='+flag+']').checked = [flag,'both'].includes(node.attrs.layout);
}

function cellBorder(editor) {
    panel(editor, 'Cell borders',
        '<label>Color<input type="color" name="color" value="#126657"></label>' +
        '<label>Style<select name="line"><option>solid</option><option>dashed</option><option>dotted</option><option>double</option></select></label>' +
        '<label>Width (px)<input type="number" min="0" max="5" name="width" required value="1"></label>',
        'Apply to selection', ({width,line,color}) => {
            editor.chain().focus().setCellAttribute('border', width + 'px ' + line + ' ' + color).run();
        });
}

function formula(editor) {
    const {node} = tableInfo(editor);
    const cell = editor.getAttributes('tableCell').formula || editor.getAttributes('tableHeader').formula;
    const ui = panel(editor, 'Column formula',
        '<label>Calculate<select name="fn"><option value="">Remove formula, keep result</option>' +
        '<option value="SUM">SUM · Total</option><option value="AVG">AVG · Average</option><option value="COUNT">COUNT · Numeric cells</option>' +
        '<option value="MIN">MIN · Minimum</option><option value="MAX">MAX · Maximum</option>' +
        '<option value="PRODUCT">PRODUCT · Multiply</option><option value="RANGE">RANGE · Maximum minus minimum</option></select></label>' +
        '<small>Replaces selected cell content. Uses numeric cells above, excluding other formulas. Updates automatically.</small>',
        'Apply', ({fn}) => {
            if (fn && !rectangular(node)) throw Error('Split merged cells before adding a formula.');
            editor.chain().focus().setCellAttribute('formula', fn || null).run();
        });
    ui.get('select').value = cell || 'SUM';
}
