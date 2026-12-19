import {library as imageLibrary} from './providers.js';
import {publishing} from './publishing.js';
import { citation, toggleNumbering } from './document.js';
import { reviews } from './review.js';
import { element, button, panel, report } from './controls.js';
import { layout, linkBlock, paragraph } from './blocks.js';
import { embedSource } from '../../public/assets/js/laika-article.js';
import { WandSparkles, Search, Plus, Moon, BookOpen, History, MoreHorizontal, MessageSquarePlus } from 'lucide';

function typography(editor) {
    const ui = panel(editor, 'Typography', [
        '<label>Font family<select name="fontFamily"></select></label>',
        '<label>Line height<select name="lineHeight"></select></label>',
        '<label>Letter spacing<select name="letterSpacing"></select></label>',
        '<label>Space after paragraph<select name="marginBottom"></select></label>'
    ].join(''), 'Apply', data => {
        const chain = editor.chain().focus();
        const style = {}, spacing = {};
        for (const key of ['fontFamily','letterSpacing']) style[key] = data[key] || null;
        for (const key of ['lineHeight','marginBottom']) spacing[key] = data[key] || null;
        chain.setMark('textStyle', style).removeEmptyTextStyle()
            .updateAttributes('paragraph', spacing).updateAttributes('heading', spacing).run();
    });
    const attrs = { ...editor.getAttributes('textStyle'), ...editor.getAttributes(editor.isActive('heading') ? 'heading' : 'paragraph') };
    for (const [key, options] of Object.entries({
        fontFamily: ['Arial','Georgia','Verdana','Tahoma','Garamond','monospace','serif','system-ui'],
        lineHeight: ['1','1.25','1.5','1.75','2','2.5'],
        letterSpacing: ['-1px','0px','1px','2px','3px','4px','5px'],
        marginBottom: ['0px','4px','8px','12px','16px','24px','32px']
    })) {
        const select = ui.get('[name=' + key + ']');
        for (const value of ['', ...options]) select.add(new Option(value || editor.t('Default'), value));
        select.value = attrs[key] || '';
    }
}

function changeCase(editor, mode) {
    const { state, view } = editor;
    const { from, to, empty } = state.selection;
    if (empty) throw Error('Select some text first.');
    const tr = state.tr;
    state.doc.nodesBetween(from, to, (node, pos) => {
        if (!node.isText) return;
        const start = Math.max(from, pos), end = Math.min(to, pos + node.nodeSize);
        const text = node.text.slice(start - pos, end - pos);
        const result = mode === 'upper' ? text.toUpperCase() : mode === 'lower' ? text.toLowerCase()
            : text.toLowerCase().replace(/(^|\s)\p{L}/gu, c => c.toUpperCase());
        if (result) tr.replaceWith(tr.mapping.map(start), tr.mapping.map(end), state.schema.text(result, node.marks));
    });
    view.dispatch(tr);
    view.focus();
}

function findReplace(editor) {
    let current = -1;
    const ui = panel(editor, 'Find and replace',
        '<label>Find<input name="query" required></label><label>Replace with<input name="replacement"></label>',
        null);
    const matches = () => {
        const query = ui.form.elements.query.value;
        const result = [];
        if (query) editor.state.doc.descendants((node, pos) => {
            if (!node.isTextblock) return;
            const text = node.textBetween(0, node.content.size, '', '\uFFFC');
            for (let at = text.indexOf(query); at >= 0; at = text.indexOf(query, at + query.length)) {
                result.push({from: pos + at + 1, to: pos + at + 1 + query.length});
            }
        });
        return result;
    };
    const next = () => {
        const hits = matches();
        if (!hits.length) { ui.notice.textContent = editor.t('No matches.'); return; }
        current = (current + 1) % hits.length;
        editor.chain().setTextSelection(hits[current]).scrollIntoView().run();
        const {from, to} = hits[current];
        const parent = editor.state.doc.resolve(from).parent;
        ui.notice.textContent = (current + 1) + ' ' + editor.t('of') + ' ' + hits.length + ' · ' + parent.textContent.slice(0, 160);
    };
    const replace = all => {
        const hits = matches();
        if (!hits.length) return next();
        const tr = editor.state.tr;
        const chosen = all ? hits : [hits[current] || hits[0]];
        for (const {from, to} of chosen.reverse()) tr.insertText(ui.form.elements.replacement.value, from, to);
        editor.view.dispatch(tr);
        current = -1;
        ui.notice.textContent = editor.t('Replaced') + ' ' + chosen.length + ' ' + editor.t('occurrence(s).');
    };
    ui.form.elements.query.oninput = () => { current = -1; ui.notice.textContent = matches().length + ' ' + editor.t('matches'); };
    ui.body.append(button(editor.t('Next match'), null, next), button(editor.t('Replace'), null, () => replace(false)), button(editor.t('Replace all'), null, () => replace(true)));
    ui.form.onsubmit = event => { event.preventDefault(); next(); };
}

function colorPanel(editor, recent) {
    const ui = panel(editor, 'Text and highlight colors',
        '<label>Apply to<select name="kind"><option>Text</option><option>Highlight</option></select></label>' +
        '<label>Color<input type="color" name="picker" value="#126657"></label>' +
        '<label>HEX or RGB<input name="value" required value="#126657" placeholder="rgb(18, 102, 87)"></label>', 'Apply', data => {
        const rgb = data.value.match(/^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/i);
        let color = data.value.trim();
        if (rgb && rgb.slice(1).every(n => +n <= 255)) color = '#' + rgb.slice(1).map(n => (+n).toString(16).padStart(2, '0')).join('');
        if (!/^#[\da-f]{6}$/i.test(color)) throw Error('Enter a six-digit HEX color or rgb(0, 0, 0) with values up to 255.');
        recent.unshift(color);
        recent.length = Math.min(10, recent.length);
        if (data.kind === 'Text') editor.chain().focus().setColor(color).run();
        else editor.chain().focus().setHighlight({color}).run();
    });
    const { picker, value } = ui.form.elements;
    picker.oninput = () => { value.value = picker.value; };
    for (const color of new Set(recent)) {
        const swatch = button(color, null, () => { picker.value = value.value = color; });
        swatch.style.borderBottom = '5px solid ' + color;
        ui.body.append(swatch);
    }
}

function symbols(editor) {
    const ui = panel(editor, 'Symbols and emoji', '', null);
    for (const symbol of '© ® ™ € £ ¥ ৳ ₹ ± × ÷ ≈ ≤ ≥ ∞ → ← ✓ ✕ ★ • — … 😀 😊 👋 👍 🙌 🎉 💡 ❤️ 🔥 🚀 🌱 📌 ✅ ⚠️'.split(' ')) {
        ui.body.append(button(symbol, null, () => {
            ui.dialog.close();
            editor.chain().focus().insertContent(symbol).run();
        }));
    }
}

function linked(editor, kind, isLink) {
    const embed = kind === 'embed';
    panel(editor, embed ? 'Embed video or social post' : 'Insert button',
        '<label>Label<input name="label" maxlength="180"></label><label>URL<input name="url" required placeholder="https://"></label>' +
        (embed ? '<small>YouTube, Vimeo, Instagram and X. Preview loads media only when requested.</small>' : ''),
        'Insert', data => {
            const url = data.url.trim();
            if (embed ? !embedSource(url) : !isLink(url)) throw Error('Enter a supported URL.');
            editor.chain().focus().insertContent(linkBlock(kind, url, data.label)).run();
        });
}

function palette(editor, commands, title) {
    const ui = panel(editor, title, '<input aria-label="Search commands" placeholder="Search commands…">', null);
    const list = element('div','le-command-list');
    const search = ui.get('input');
    ui.body.append(list);
    function render() {
        list.replaceChildren();
        let last;
        for (const [category, name, run] of commands) {
            if (![category, name, editor.t(category), editor.t(name)].join(' ').toLowerCase().includes(search.value.toLowerCase().trim())) continue;
            if (last !== category) list.append(element('strong','',editor.t(category)));
            last = category;
            list.append(button(editor.t(name), null, () => {
                ui.dialog.close();
                try { Promise.resolve(run()).catch(error=>report(editor,error)); } catch (error) { report(editor,error); }
            }));
        }
        if (!list.children.length) list.textContent = editor.t('No matching commands');
    }
    search.oninput = render;
    ui.form.onsubmit = event => { event.preventDefault(); list.querySelector('button')?.click(); };
    ui.form.onkeydown = event => {
        if (!['ArrowUp','ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        const nodes = [search, ...list.querySelectorAll('button')];
        nodes[(nodes.indexOf(document.activeElement) + (event.key === 'ArrowDown' ? 1 : -1) + nodes.length) % nodes.length].focus();
    };
    render();
}

function revisions(editor, input, config, clean, footer) {
    const key = JSON.stringify(['laika-draft',location.pathname,(input.form?.dataset.laikaForm || input.id || 'editor'),input.name,config.draftKey]);
    const label = element('span','le-save-status');
    footer.prepend(label);
    let dirty = false;
    const read = () => JSON.parse(localStorage.getItem(key) || '[]');
    function save(force = false) {
        if (!force && !dirty) return;
        try {
            const list = read(), html = clean(input.value);
            if (list[0]?.html !== html) list.unshift({html, date: Date.now()});
            localStorage.setItem(key, JSON.stringify(list.slice(0, 12)));
            dirty = false;
            label.textContent = editor.t('Saved locally') + ' · ' + new Date().toLocaleTimeString();
        } catch { label.textContent = editor.t('Browser storage unavailable · draft not saved'); }
    }
    const mark = () => { dirty = true; label.textContent = editor.t('Unsaved changes'); };
    const flush = () => save();
    input.addEventListener('input', mark);
    const interval = setInterval(flush, config.autosave * 1000);
    window.addEventListener('pagehide', flush);
    editor.on('destroy', () => {
        flush();
        clearInterval(interval);
        input.removeEventListener('input', mark);
        window.removeEventListener('pagehide', flush);
    });
    try { if (read().length) label.textContent = editor.t('Local draft available'); } catch { label.textContent = editor.t('Storage unavailable'); }
    return () => {
        const ui = panel(editor, 'Draft history', '<small>Stored in this browser only. Up to 12 revisions.</small><label>Saved version<select></select></label>', 'Restore', () => {
            const item = read()[ui.get('select').value];
            if (!item) return false;
            save(true);
            editor.commands.setContent(clean(item.html));
        });
        ui.dialog.classList.add('le-wide');
        const select = ui.get('select');
        const compare = element('section','le-draft-compare');
        const render = () => {
            const list = read();
            select.replaceChildren(...list.map((entry,i) => new Option(new Date(entry.date).toLocaleString(), i)));
            ui.ok.disabled = !list.length;
            select.onchange();
        };
        select.onchange = () => {
            compare.replaceChildren();
            for (const [title,html] of [['Saved',read()[select.value]?.html],['Current',input.value]]) {
                const column = element('div');
                const preview = element('div','le-content');
                preview.innerHTML = clean(html || '');
                column.append(element('strong','',editor.t(title)),preview);
                compare.append(column);
            }
        };
        ui.body.append(button(editor.t('Save revision'),null,() => {save(true);render();}),button(editor.t('Clear history'),null,() => {
            localStorage.removeItem(key); label.textContent = ''; dirty = false; render();
        }),compare);
        try {render();} catch { ui.notice.textContent = editor.t('Browser storage unavailable'); ui.ok.disabled = true; }
    };
}

function floating(editor, root, tools, comments, order) {
    const bar = element('div','le-floating');
    bar.hidden = true;
    for (const title of ['Bold','Italic','Underline','Link','Highlight']) {
        const original = tools.querySelector('[data-le-command="' + title + '"]');
        if (Array.isArray(order) && !order.includes(title.toLowerCase())) continue;
        const copy = original.cloneNode(true);
        copy.onmousedown = e => e.preventDefault();
        copy.onclick = () => original.click();
        bar.append(copy);
    }
    if (comments) bar.append(button('Discuss selection', MessageSquarePlus, () => {
        root.querySelector('[data-le-command="Collaboration"]').click();
    }));
    if (!bar.children.length) return;
    editor.localize(bar);
    document.body.append(bar);
    const update = () => {
        const selection = getSelection();
        bar.hidden = !editor.isFocused || editor.state.selection.empty || !selection.rangeCount ||
            selection.isCollapsed || !root.contains(selection.anchorNode) || root.dataset.mode !== 'Write';
        if (bar.hidden) return;
        const rect = selection.getRangeAt(0).getBoundingClientRect();
        bar.style.left = Math.max(4, Math.min(innerWidth - bar.offsetWidth - 4, rect.left + (rect.width-bar.offsetWidth)/2)) + 'px';
        bar.style.top = (rect.top > 54 ? rect.top - 48 : rect.bottom + 4) + 'px';
        bar.dataset.theme = root.dataset.theme || '';
    };
    const schedule = () => requestAnimationFrame(() => { if (!editor.isDestroyed) update(); });
    editor.on('selectionUpdate',schedule);
    editor.on('blur',() => { bar.hidden = true; });
    document.addEventListener('scroll',schedule,true);
    editor.on('destroy',() => { bar.remove(); document.removeEventListener('scroll',schedule,true); });
}

export function writingTools(ctx) {
    const {editor, config, tools, input, root, clean, footer, header, isLink, uploadFile, gallery} = ctx;
    if (config.toolbar === 'basic') {
        if (config.autosave) {
            const history = revisions(editor,input,config,clean,footer);
            header.insertBefore(button('Draft history',History,() => {ctx.write();history();}),header.lastElementChild);
        }
        return;
    }
    const recent = [];
    const commands = [...ctx.plugins.entries];
    const add = (group, name, run) => commands.push([group,name,run]);
    const buttons = new Map([...tools.querySelectorAll('button')].map(node => [node.dataset.leCommand, node]));
    const press = name => buttons.get(name).click();
    const insert = json => editor.chain().focus().insertContent(json).run();
    const transfer = async action => (await import('./laika-transfers.js')).transfer(ctx, action);
    const theme = () => {
        root.dataset.theme = getComputedStyle(root).colorScheme === 'dark' ? 'light' : 'dark';
    };
    const focus = () => {
        if (!root.classList.contains('le-expanded')) header.querySelector('[data-le-command="Expand editor"]').click();
        root.classList.toggle('le-focus');
    };
    publishing(ctx,add);
    add('Write','Typography and spacing',() => typography(editor));
    add('Write','Text and highlight colors',() => colorPanel(editor,recent));
    add('Write','Find and replace',() => findReplace(editor));
    for (const [key,name] of [['upper','UPPERCASE'],['lower','lowercase'],['title','Title Case']]) add('Write',name,() => changeCase(editor,key));
    add('Write','Symbols and emoji',() => symbols(editor));
    for (const [name, action] of [['Heading',() => editor.chain().focus().setHeading({level:2}).run()],['Image',() => press('Image')],['Table',() => press('Insert table')],['Link',() => press('Link')],['Quote',() => press('Quote')]]) add('Insert',name,action);
    add('Insert','Footnote',() => citation(editor,'footnote'));
    add('Insert','Reference',() => citation(editor,'reference'));
    add('Write','Toggle heading numbering',() => toggleNumbering(editor));
    for (const [kind,name] of Object.entries({'columns-2':'Two columns','columns-3':'Three columns','columns-4':'Four columns',note:'Note callout',warning:'Warning callout',accordion:'Accordion',tabs:'Tabs',contents:'Table of contents','page-break':'Page break'})) {
        add('Blocks', name, () => insert(layout(kind,editor.t)));
    }
    add('Blocks','Styled button',() => linked(editor,'button',isLink));
    add('Blocks','Remove block wrapper',() => editor.chain().focus().lift('articleBlock').run());
    if (config.templates) {
        add('Templates','Article outline',() => insert([{type:'heading',attrs:{level:2},content:paragraph(editor.t('Article title')).content},paragraph(editor.t('Introduction')),layout('note',editor.t),paragraph(editor.t('Conclusion'))]));
        add('Templates','Frequently asked questions',() => insert([layout('accordion',editor.t),layout('accordion',editor.t)]));
        add('Templates','Save or insert a template',() => {
            const key = 'le-templates:' + location.pathname;
            const saved = JSON.parse(localStorage.getItem(key) || '[]');
            const ui = panel(editor, 'Reusable templates','<label>Name<input required maxlength="60" name="label"></label>','Save current article',data => {
                localStorage.setItem(key, JSON.stringify([{name:data.label,html:clean(input.value)}, ...saved.filter(t=>t.name!==data.label)].slice(0,12)));
            });
            for (const template of saved) ui.body.append(button(template.name,null,() => { ui.dialog.close(); insert(clean(template.html)); }));
        });
    }
    add('Media','Video or social embed',() => linked(editor,'embed',isLink));
    if (imageLibrary(input)) {
        add('Media','Image gallery',() => gallery('gallery'));
        add('Media','Image slider',() => gallery('slider'));
        add('Media','Before and after',() => gallery('comparison'));
    }
    if (config.attachments) add('Media','Upload audio, video, PDF or document',uploadFile);
    for (const action of ['Import Word (.docx)','Import CSV','Export HTML','Export Word (.docx)','Export Markdown','Print or save PDF']) add('Files',action,() => transfer(action));
    let history;
    if (config.autosave) {
        history = revisions(editor,input,config,clean,footer);
        add('Files','Draft history and comparison',history);
    }
    reviews(editor,add,config.seo?.map(name=>input.form?.elements.namedItem(name)));
    add('View','Dark or light mode',theme);
    add('View','Distraction-free writing',focus);
    add('View','Toggle spell check',() => { editor.view.dom.spellcheck = !editor.view.dom.spellcheck; });
    add('View','Keyboard shortcuts',() => panel(editor, 'Keyboard shortcuts','<p>/ on a new line opens commands.</p><p>Ctrl or ⌘ with B, I, U formats text. Z undoes. Shift + Z redoes.</p><p>Ctrl or ⌘ + Shift + F opens Find. Type ==text== to highlight or [label](https://example.org) for a link. Tab moves between table cells and nests list items. Escape leaves focus mode.</p>',null));
    const show = () => { ctx.write(); palette(editor, commands, 'Editor commands'); };
    const extra = element('div','le-group');
    extra.append(button('Typography',WandSparkles,()=>typography(editor)),button('Find and replace',Search,()=>findReplace(editor)),
        button('Insert block',Plus,()=>palette(editor, commands.filter(([group])=>['Insert','Blocks','Media','Templates'].includes(group)),'Insert block')));
    tools.append(extra);
    const utilities = element('div','le-utilities');
    if (history) utilities.append(button('Draft history',History,() => {ctx.write();history();}));
    utilities.append(button('Toggle dark mode',Moon,theme),button('Focus mode',BookOpen,focus),button('All commands',MoreHorizontal,show));
    header.insertBefore(utilities,header.lastElementChild);
    floating(editor,root,tools,config.collaboration && config.comments !== false, config.toolbar);
    editor.view.dom.addEventListener('keydown',event => {
        const {empty,$from} = editor.state.selection;
        if (event.key === '/' && empty && $from.parent.type.name === 'paragraph' && !$from.parentOffset) {
            event.preventDefault(); show();
        } else if ((event.ctrlKey || event.metaKey) && event.shiftKey && event.key.toLowerCase() === 'f') {
            event.preventDefault(); findReplace(editor);
        }
    });
}
