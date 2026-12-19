import test from 'node:test';
import assert from 'node:assert/strict';
import { getSchema } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { TableKit } from '@tiptap/extension-table';
import { EditorState } from '@tiptap/pm/state';
import { DocumentFeatures, Note, toggleNumbering } from './document.js';
import { Annotations } from './collaboration.js';

const schema = getSchema([StarterKit, TableKit, DocumentFeatures, Note]);
function state(nodes) {
    return EditorState.create({
        schema, doc:schema.node('doc', null, nodes),
        plugins:DocumentFeatures.config.addProseMirrorPlugins()
    });
}
const p = value => schema.node('paragraph', null, value ? schema.text(value) : []);
const row = (value, formula = null) => schema.node('tableRow', null, [
    schema.node('tableCell', {formula}, [p(value)])
]);
const heading = level => schema.node('heading', {level}, schema.text('Title'));

test('inline discussions disambiguate quotes, follow edits and stay outside saved content', () => {
    const [plugin] = Annotations.config.addProseMirrorPlugins();
    const doc = schema.node('doc', null, [p('Tea and Tea')]);
    let s = EditorState.create({schema, doc, plugins:[plugin]});
    const positions = () => plugin.getState(s).find().map(mark=>[mark.from,mark.to]);
    s = s.apply(s.tr.setMeta(plugin,[{id:'a',anchor:'Tea'}]));
    assert.deepEqual(positions(), []);
    s = s.apply(s.tr.setMeta(plugin,[{id:'a',anchor:'Tea',anchor_pos:9}]));
    assert.deepEqual(positions(), [[9,12]]);
    assert.equal(s.doc, doc);
    s = s.apply(s.tr.insertText('Hot ',1));
    assert.deepEqual(positions(), [[13,16]]);
    s = s.apply(s.tr.delete(13,16));
    assert.deepEqual(positions(), []);
});

test('formulas follow edits and skip other results and nonnumeric entries', () => {
    const table = schema.node('table', {layout:'both'}, [
        row('Label'), row('4'), row('6'), row('', 'SUM'), row('', 'AVG'), row('', 'COUNT')
    ]);
    let s = state([p('Intro')]);
    s = s.apply(s.tr.insert(s.doc.content.size, table));
    const values = () => s.doc.lastChild.content.content.map(r => r.textContent);
    assert.deepEqual(values(), ['Label','4','6','10','5','2']);
    s.doc.descendants((node, pos) => {
        if (node.isText && node.text === '4') s = s.apply(s.tr.insertText('-2.5', pos, pos+1));
    });
    assert.deepEqual(values(), ['Label','-2.5','6','3.5','1.75','2']);
    assert.equal(s.doc.lastChild.attrs.layout, 'both');
});

test('numbering follows outline edits and can be switched off', () => {
    const editor = {state:state([heading(2),heading(3),heading(2)]),view:{
        dispatch(tr) { editor.state = editor.state.apply(tr); }
    }};
    const numbers = () => editor.state.doc.content.content.map(n => n.attrs.number);
    toggleNumbering(editor);
    assert.deepEqual(numbers(), ['1','1.1','2']);
    editor.view.dispatch(editor.state.tr.insert(0, heading(2)));
    assert.deepEqual(numbers(), ['1','2','2.1','3']);
    toggleNumbering(editor);
    assert.deepEqual(numbers(), [null,null,null,null]);
});

import { rebase } from './live.js';

test('concurrent text changes merge in either order and conflicting edits pause', () => {
    const doc = value => schema.node('doc',null,[p(value)]);
    const base = doc('First and last');
    const a = doc('Second and last'), b = doc('First and third');
    assert.equal(rebase(base,a,b).textContent,'Second and third');
    assert.equal(rebase(base,b,a).textContent,'Second and third');
    assert.equal(rebase(base,a,doc('Other and last')),null);
    assert.equal(rebase(base,a,a),a);
    assert.equal(rebase(base,doc('First and last!'),doc('First and last?')),null);
});

test('advanced formulas aggregate literal values including negatives', () => {
    const table = schema.node('table',null,[row('-3'),row('4'),...['MIN','MAX','PRODUCT','RANGE'].map(op=>row('',op))]);
    const s = state([p('Intro')]);
    assert.deepEqual(s.apply(s.tr.insert(s.doc.content.size,table)).doc.lastChild.content.content.map(r=>r.textContent),
        ['-3','4','-3','4','-12','7']);
});
