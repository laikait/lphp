import { Extension, Node, markInputRule, InputRule } from '@tiptap/core';
import { Plugin, TextSelection } from '@tiptap/pm/state';
import { panel } from './controls.js';

export const Note = Node.create({
    name:'citation', inline:true, group:'inline', atom:true, priority:1100,
    addAttributes() {
        return {
            kind:{default:'footnote',parseHTML:el=>el.dataset.note},
            body:{default:'',parseHTML:el=>el.textContent}
        };
    },
    parseHTML() { return [{tag:'sup[data-note]', priority:100}]; },
    renderHTML({node}) { return ['sup', {'data-note':node.attrs.kind}, node.attrs.body]; }
});

export function citation(editor, kind) {
    const current = editor.state.selection.node;
    const editing = current?.type.name === 'citation';
    if (editing) kind = current.attrs.kind;
    const ui = panel(editor, kind === 'reference' ? 'Reference' : 'Footnote',
        '<label>Note or source<textarea name="body" rows="4" required maxlength="2000"></textarea></label>' +
        '<small>Preview collects numbered notes at the end of the article.</small>',
        editing ? 'Update' : 'Insert', ({body}) => {
            if (!body.trim()) throw Error('Enter a note or source.');
            editor.chain().focus().insertContent({type:'citation',attrs:{kind,body:body.trim()}}).run();
        });
    if (editing) ui.get('textarea').value = current.attrs.body;
}

function numberHeadings(doc, tr, enabled) {
    const levels = [];
    doc.descendants((node, pos) => {
        if (node.type.name !== 'heading') return;
        const level = node.attrs.level;
        levels.length = level;
        levels[level - 1] = (levels[level - 1] || 0) + 1;
        const number = enabled ? levels.filter(Boolean).join('.') : null;
        if (node.attrs.number !== number) tr.setNodeMarkup(pos, null, {...node.attrs, number});
    });
}

function numbered(doc) {
    let active = false;
    doc.descendants(node => {
        if (node.attrs.number) active = true;
        return !active;
    });
    return active;
}

export function toggleNumbering(editor) {
    const {doc, tr} = editor.state;
    numberHeadings(doc, tr, !numbered(doc));
    if (tr.docChanged) editor.view.dispatch(tr);
    else panel(editor, 'Heading numbering', '<p>Add a heading first.</p>');
}

// Formulas aggregate literal numeric cells in the same column above the result.
function recalculate(doc, tr, schema) {
    const changes = [];
    doc.descendants((node, pos) => {
        if (node.type.name !== 'table') return;
        const columns = [];
        const merged = node.content.content.some(row => row.content.content.some(cell =>
            cell.attrs.colspan > 1 || cell.attrs.rowspan > 1));
        node.forEach((row, offset) => row.forEach((cell, colOffset, index) => {
            const stats = columns[index] ||= {sum:0, count:0, min:Infinity, max:-Infinity, product:1};
            const fn = cell.attrs.formula;
            if (!fn) {
                const value = cell.textContent.trim();
                if (/^[+-]?(?:\d+\.?\d*|\.\d+)$/.test(value) && Number.isFinite(Number(value))) {
                    stats.min = Math.min(stats.min,Number(value));
                    stats.max = Math.max(stats.max,Number(value));
                    stats.product *= Number(value);
                    stats.sum += Number(value);
                    stats.count++;
                }
                return;
            }
            const value = {SUM:stats.sum, AVG:stats.sum/stats.count, COUNT:stats.count,
                MIN:stats.min, MAX:stats.max, RANGE:stats.max-stats.min, PRODUCT:stats.count ? stats.product : NaN}[fn];
            const result = merged ? 'Split merged cells' : Number.isFinite(value) ? String(+value.toFixed(8)) : '—';
            if (cell.textContent !== result) {
                const from = pos + offset + colOffset + 3;
                changes.push({from, to:from + cell.content.size, result});
            }
        }));
    });
    for (const {from,to,result} of changes.reverse()) {
        const inside = tr.selection.empty && tr.selection.from >= from && tr.selection.from < to;
        tr.replaceWith(from, to, schema.nodes.paragraph.create(null, schema.text(result)));
        if (inside) tr.setSelection(TextSelection.create(tr.doc, from + 1 + result.length));
    }
}

export const DocumentFeatures = Extension.create({
    name:'documentFeatures',
    addGlobalAttributes() {
        function data(types, name) {
            return {types, attributes:{[name]:{
                default:null, parseHTML:el => el.dataset[name] || null,
                renderHTML:attrs => attrs[name] ? {['data-' + name]:attrs[name]} : {}
            }}};
        }
        return [data(['tableCell','tableHeader'],'formula'), data(['table'],'layout'), data(['heading'],'number')];
    },
    addProseMirrorPlugins() {
        return [new Plugin({
            appendTransaction(transactions, oldState, state) {
                if (!transactions.some(t => t.docChanged)) return;
                const tr = state.tr;
                if (numbered(state.doc)) numberHeadings(state.doc, tr, true);
                recalculate(state.doc, tr, state.schema);
                return tr.docChanged ? tr : null;
            }
        })];
    },
    addInputRules() {
        const { schema } = this.editor;
        return [
            markInputRule({find:/(?:^|\s)(==([^=]+)==)$/,type:schema.marks.highlight}),
            new InputRule({
                find:/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+|\/(?!\/)[^\s)]*)\)$/,
                handler:({state, range, match})=>{
                    if (match[2].includes('\\')) return null;
                    const mark = schema.marks.link.create({href:match[2]});
                    state.tr.replaceWith(range.from, range.to, schema.text(match[1], [mark]));
                }
            })
        ];
    }
});
