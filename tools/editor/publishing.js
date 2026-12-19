import {Extension} from '@tiptap/core';
import {Plugin,PluginKey} from '@tiptap/pm/state';
import {Decoration,DecorationSet} from '@tiptap/pm/view';
import {element,button,panel} from './controls.js';
import {block,paragraph,layout} from './blocks.js';

const syntax = new PluginKey('syntax');
export const Syntax = Extension.create({
    name:'syntax',
    addProseMirrorPlugins() {
        return [new Plugin({
            key:syntax,
            state:{
                init:()=>DecorationSet.empty,
                apply:(tr,old)=>tr.getMeta(syntax) || old.map(tr.mapping,tr.doc)
            },
            props:{decorations:state=>syntax.getState(state)},
            view(view) {
                let timer, generation = 0;
                function refresh() {
                    const token = ++generation;
                    clearTimeout(timer);
                    timer = setTimeout(async()=>{
                        const doc = view.state.doc, blocks = [];
                        doc.descendants((node,pos)=>{
                            if (node.type.name === 'codeBlock') blocks.push([node,pos+1]);
                            return !node.isTextblock;
                        });
                        if (!blocks.length && !syntax.getState(view.state).find().length) return;
                        const {highlight} = await import('./laika-render.js').catch(()=>({}));
                        if (!highlight || token !== generation) return;
                        const marks = [], box = element('div');
                        for (const [node,start] of blocks) {
                            box.innerHTML = highlight(node.textContent) || '';
                            let pos = start;
                            const walk = child=>{
                                const from = pos;
                                if (child.nodeType === 3) pos += child.length;
                                else child.childNodes.forEach(walk);
                                if (child.className && pos > from) marks.push(Decoration.inline(from,pos,{class:child.className}));
                            };
                            walk(box);
                        }
                        view.dispatch(view.state.tr.setMeta(syntax,DecorationSet.create(doc,marks)));
                    },200);
                }
                refresh();
                return {update(v,old){if (v.state.doc !== old.doc) refresh();},destroy(){generation++; clearTimeout(timer);}};
            }
        })];
    }
});

export function publishing({editor,root,plugins,clean},add) {
    const insert = node=>editor.chain().focus().insertContent(node).run();
    add('Insert','Equation',async()=>{
        const {math} = await import('./laika-render.js');
        const pos = editor.state.selection.$from;
        let depth = pos.depth;
        while (depth && pos.node(depth).attrs.kind !== 'equation') depth--;
        const ui = panel(editor,'Equation','<label>LaTeX<textarea required name="source" maxlength="2000"></textarea></label><div class="le-equation"></div>','Apply',({source})=>{
            math(source);
            const node = block('equation',paragraph(source));
            if (depth) editor.chain().focus().insertContentAt({from:pos.before(depth),to:pos.after(depth)},node).run();
            else insert(node);
        });
        const field = ui.get('textarea');
        field.value = depth ? pos.node(depth).textContent : 'E = mc^2';
        field.oninput = ()=>{
            try { ui.get('.le-equation').innerHTML = math(field.value); ui.notice.textContent = ''; }
            catch (error) { ui.get('.le-equation').replaceChildren(); ui.notice.textContent = error.message; }
        };
        field.oninput();
    });
    add('Blocks','Page layout',()=>{
        const ui = panel(editor,'Page layout','<label>Paper<select name="paper"><option value="a4">A4</option><option value="letter">Letter</option></select></label>'+
            '<label>Orientation<select name="orientation"><option value="portrait">Portrait</option><option value="landscape">Landscape</option></select></label>'+
            '<label>Margins<select name="margin"><option value="normal">Normal</option><option value="narrow">Narrow</option></select></label>',
            'Apply',({paper,orientation,margin})=>{
                const attrs = {kind:['page',paper,orientation,margin].join('-')};
                const chain = editor.chain().focus();
                if (current?.startsWith('page-') && current !== 'page-break') chain.updateAttributes('articleBlock',attrs).run();
                else if (!editor.state.selection.empty) chain.wrapIn('articleBlock',attrs).run();
                else insert(block(attrs.kind,paragraph(editor.t('Write your content here.'))));
            });
        const current = editor.getAttributes('articleBlock').kind;
        if (current?.startsWith('page-') && current !== 'page-break') {
            current.split('-').slice(1).forEach((value,i)=>ui.form.elements[i].value=value);
        }
    });
    const shelf = element('div','le-library');
    shelf.hidden = true;
    shelf.setAttribute('role','group');
    shelf.setAttribute('aria-label',editor.t('Block library'));
    root.querySelector('.le-area').before(shelf);
    const items = new Map();
    for (const [kind,title] of Object.entries({'columns-2':'Two columns','columns-3':'Three columns',note:'Note callout',warning:'Warning callout',tabs:'Tabs',accordion:'Accordion',contents:'Table of contents','page-break':'Page break'})) {
        items.set(editor.t(title),()=>layout(kind,editor.t));
    }
    for (const [title,html] of Object.entries(plugins.blocks)) items.set(title,()=>clean(html));
    for (const [title,make] of items) {
        const tile = button(title,null,()=>insert(make()));
        tile.onmousedown = null;
        tile.draggable = true;
        tile.ondragstart = e=>e.dataTransfer.setData('application/x-laika-block',title);
        shelf.append(tile);
    }
    editor.view.dom.addEventListener('drop',event=>{
        const make = items.get(event.dataTransfer.getData('application/x-laika-block'));
        if (!make) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const at = editor.view.posAtCoords({left:event.clientX,top:event.clientY});
        if (at) editor.chain().focus().insertContentAt(at.pos,make()).run();
    },true);
    const toggle = ()=>{shelf.hidden = !shelf.hidden;};
    shelf.append(button(editor.t('Close'),null,toggle));
    add('Blocks','Block library',toggle);
}
