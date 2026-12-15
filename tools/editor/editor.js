import {library as imageLibrary,setProvider} from './providers.js';
import {Syntax} from './publishing.js';
import { configure, install } from './plugins.js';
import { LiveCursors } from './live.js';
import { interfaceLabels, layout } from './interface.js';
import { Annotations, collaboration } from "./collaboration.js";
import { DocumentFeatures, Note, citation } from './document.js';
import { workspace } from './workspace.js';
import { ArticleBlock, Spacing, kinds } from './blocks.js';
import { writingTools } from './writing.js';
import { imageFeatures, uploadFile, gallery, pasteImage } from './media.js';
import { enhanceArticle } from '../../public/assets/js/laika-article.js';
import { element, icon, button, menu, report } from './controls.js';
import { fontSizeControl } from './font-size.js';
import { CellFill, tableDialog, tableToolbar } from './tables.js';
import { Editor } from '@tiptap/core';
import { DOMSerializer } from '@tiptap/pm/model';
import StarterKit from '@tiptap/starter-kit';
import { TableKit } from '@tiptap/extension-table';
import { TextStyle, Color, FontSize, FontFamily } from '@tiptap/extension-text-style';
import TextAlign from '@tiptap/extension-text-align';
import { Indentation } from './indent.js';
import { ArticleImage, imageDialog, detachImage } from './images.js';
import Highlight from '@tiptap/extension-highlight';
import Superscript from '@tiptap/extension-superscript';
import Subscript from '@tiptap/extension-subscript';
import DOMPurify from 'dompurify';
import {
    Undo2, Redo2, Bold, Italic, Underline, Strikethrough, Highlighter, RemoveFormatting,
    List, ListOrdered, Quote, Code, SquareCode, Minus, Link, Unlink, Image as Picture,
    AlignLeft, AlignCenter, AlignRight, AlignJustify, Table, Maximize2, Minimize2, Trash2,
    AlignHorizontalJustifyStart, AlignHorizontalJustifyCenter, AlignHorizontalJustifyEnd,
    ChevronDown, MoveHorizontal, TextWrap, PanelTop, PanelLeft, PanelRight,
    Subscript as Sub, Superscript as Sup, IndentIncrease, IndentDecrease, Eye, CodeXml, Pencil
} from 'lucide';

const isImage = value => /^\/(?!\/)[^\\\s\x00-\x1f]+$/.test(value);
const isLink = value => isImage(value) || /^https?:\/\/[^\\\s\x00-\x1f]+$/i.test(value);
const allowed = {
    ALLOWED_TAGS: 'p br hr h1 h2 h3 h4 h5 h6 strong b em i u s strike sub sup span mark code pre blockquote a ol ul li table thead tbody tfoot tr th td img figure figcaption div'.split(' '),
    ALLOWED_ATTR: ['style', 'href', 'target', 'rel', 'src', 'alt', 'title', 'colspan', 'rowspan', 'start', 'data-le', 'data-frame', 'colwidth', 'data-note', 'data-number', 'data-layout', 'data-formula'],
    ALLOW_DATA_ATTR: false, ALLOW_ARIA_ATTR: false
};
const purifier = DOMPurify(window);
purifier.addHook('uponSanitizeAttribute', (node, attr) => {
    if (attr.attrName === 'data-note') attr.keepAttr = node.nodeName === 'SUP' && /^(footnote|reference)$/.test(attr.attrValue);
    if (attr.attrName === 'data-number') attr.keepAttr = /^H[1-6]$/.test(node.nodeName) && /^\d{1,6}(\.\d{1,6}){0,5}$/.test(attr.attrValue);
    if (attr.attrName === 'data-layout') attr.keepAttr = node.nodeName === 'TABLE' && /^(sticky|stack|both)$/.test(attr.attrValue);
    if (attr.attrName === 'data-formula') attr.keepAttr = /^(TD|TH)$/.test(node.nodeName) && /^(SUM|AVG|COUNT|MIN|MAX|PRODUCT|RANGE)$/.test(attr.attrValue);
    if (attr.attrName === 'data-le') attr.keepAttr = node.nodeName === 'DIV' && kinds.has(attr.attrValue);
    if (attr.attrName === 'data-frame') attr.keepAttr = node.nodeName === 'IMG' && /^(border|rounded|shadow|card)$/.test(attr.attrValue);
    if (attr.attrName === 'colwidth') attr.keepAttr = /^(TD|TH)$/.test(node.nodeName) && /^[1-9][0-9]{1,3}(,[1-9][0-9]{1,3}){0,19}$/.test(attr.attrValue);
    if (attr.attrName === 'target' || attr.attrName === 'rel') attr.keepAttr = node.nodeName === 'A';
    if (attr.attrName === 'href') attr.keepAttr = isLink(attr.attrValue);
    if (attr.attrName === 'src') attr.keepAttr = isImage(attr.attrValue);
    if (attr.attrName === 'style') {
        if (node.nodeName === 'FIGURE') {
            const side = attr.attrValue.match(/(?:^|;)\s*float:\s*(left|right)\s*(?:;|$)/i)?.[1].toLowerCase();
            const width = attr.attrValue.match(/(?:^|;)\s*width:\s*([1-8][0-9])%\s*(?:;|$)/i)?.[1];
            if (side && width) {
                const margin = side === 'left' ? '0 1rem 1rem 0' : '0 0 1rem 1rem';
                attr.attrValue = 'float: ' + side + '; width: ' + width + '%; margin: ' + margin;
                return;
            }
        }
        if (node.nodeName === 'IMG') {
            attr.keepAttr = /^width: *([1-9][0-9]|100)%;?$/i.test(attr.attrValue.trim());
            return;
        }
        attr.attrValue = attr.attrValue.split(';').map(s => s.trim()).filter(s =>
            /^(font-family: *(Arial|Georgia|Verdana|Tahoma|Garamond|monospace|serif|system-ui)|letter-spacing: *(-1|[0-5])px|line-height: *(1|1\.25|1\.5|1\.75|2|2\.5)|margin-bottom: *(0|4|8|12|16|24|32)px)$/i.test(s) ||
            (/^(TD|TH)$/.test(node.nodeName) && /^(vertical-align: *(top|middle|bottom)|padding: *(4|8|12|16|24)px|border: *[0-5]px (solid|dashed|dotted|double) (#[\da-f]{6}|rgb\(\d{1,3}, *\d{1,3}, *\d{1,3}\)))$/i.test(s)) ||
            (/^(P|H[1-6]|UL|OL)$/.test(node.nodeName) && /^margin-inline-start: *(2|4|6|8|10|12)rem$/i.test(s)) ||
            /^(text-align: *(left|center|right|justify)|(background-)?color: *(#[\da-f]{6}|rgb\(\d{1,3}, *\d{1,3}, *\d{1,3}\))|font-size: *([89]|[1-9][0-9]|1[01][0-9]|120)px)$/i.test(s)
        ).join('; ');
        attr.keepAttr = Boolean(attr.attrValue);
    }
});
const clean = html => purifier.sanitize(html, allowed);
const linkOptions = {
    nofollow: 'Do not endorse',
    noreferrer: 'Hide the referrer',
    sponsored: 'Paid or sponsored link',
    ugc: 'User-generated content'
};
function linkSettings(blank, rel) {
    const tokens = rel.toLowerCase().split(/\s+/);
    const values = ['noopener', ...Object.keys(linkOptions)].filter(key =>
        tokens.includes(key) || (blank && key === 'noopener'));
    return { target: blank ? '_blank' : null, rel: values.join(' ') || null };
}
purifier.addHook('afterSanitizeAttributes', node => {
    if (node.nodeName !== 'A') return;
    const settings = linkSettings(node.getAttribute('target') === '_blank', node.getAttribute('rel') || '');
    for (const [key, value] of Object.entries(settings)) {
        if (value) node.setAttribute(key, value);
        else node.removeAttribute(key);
    }
});
function linkDialog(editor) {
    const dialog = element('dialog', 'le-dialog');
    const form = element('form');
    form.method = 'dialog';
    const editing = editor.isActive('link');
    form.append(element('h3', '', editing ? 'Edit link' : 'Insert link'));
    const address = element('input');
    address.required = true;
    address.placeholder = 'https://example.com';
    address.value = editor.getAttributes('link').href || '';
    const label = element('label', '', 'Link address');
    label.append(address);
    const title = element('input');
    const caption = element('label', '', 'Link text');
    const { from, to } = editor.state.selection;
    title.value = editor.state.doc.textBetween(from, to);
    caption.append(title);
    form.append(label);
    if (!editing && from === to) form.append(caption);
    const attrs = editor.getAttributes('link');
    const tokens = (attrs.rel || '').split(/\s+/);
    const options = element('fieldset', 'le-link-options');
    options.append(element('legend', '', 'Link options'));
    for (const [key, text] of Object.entries({ blank: 'Open in a new tab', ...linkOptions })) {
        const row = element('label');
        const check = element('input');
        check.type = 'checkbox';
        check.name = key;
        check.checked = key === 'blank' ? attrs.target === '_blank' : tokens.includes(key);
        row.append(check, text);
        if (key !== 'blank') row.append(element('code', '', key));
        options.append(row);
    }
    form.append(options);
    const actions = element('div');
    const apply = button('Apply');
    apply.type = 'submit';
    actions.append(button('Cancel', null, () => dialog.close()), apply);
    form.append(actions);
    address.oninput = () => address.setCustomValidity('');
    form.onsubmit = event => {
        event.preventDefault();
        const url = address.value.trim();
        if (!isLink(url)) {
            address.setCustomValidity(editor.t('Enter an HTTP, HTTPS or local path.'));
            address.reportValidity();
            return;
        }
        dialog.close();
        const chain = editor.chain().focus();
        const data = new FormData(form);
        const rel = Object.keys(linkOptions).filter(key => data.has(key)).join(' ');
        const attrs = { href: url, ...linkSettings(data.has('blank'), rel) };
        if (from === to && !editing) {
            chain.insertContent({ type: 'text', text: title.value || url, marks: [{ type: 'link', attrs }] }).run();
        } else chain.extendMarkRange('link').setLink(attrs).run();
    };
    dialog.onclose = () => dialog.remove();
    dialog.append(form);
    document.body.append(dialog);
    editor.localize(dialog);
    dialog.showModal();
}

const instances = new WeakMap();
export const presets = {
    compact:{toolbar:'basic',height:160},
    article:{templates:true,readingTime:true,outline:true,blockEditing:true},
    document:{height:600,outline:true,blockEditing:true,devicePreview:true,templates:true,wordCount:true}
};
export function mountEditor(input, settings = {}) {
    if (instances.has(input)) return instances.get(input);
    const original = ['tabindex','aria-label','data-csrf','data-image-library'].map(name=>[name,input.getAttribute(name)]);
    const lifecycle = new AbortController();
    const {signal} = lifecycle;
    if (!document.querySelector('link[data-laika-editor]')) {
        const sheet = element('link');
        sheet.rel = 'stylesheet';
        sheet.dataset.laikaEditor = '';
        sheet.href = new URL('../css/laika-editor.css', import.meta.url);
        document.head.append(sheet);
    }
    const values = {...JSON.parse(input.dataset.editor || '{}'),...settings};
    const config = {...presets[values.preset],...values};
    if (config.csrf) input.dataset.csrf = config.csrf;
    if (config.imageLibrary) input.dataset.imageLibrary = config.imageLibrary;

    const form = input.form;
    const root = element('div', 'laika-editor');
    const options = configure(input,config,root);
    setProvider(input,options.mediaProvider || config.mediaProvider);
    const full = config.toolbar !== 'basic';
    const label = input.labels[0];
    const name = label?.textContent.trim() || input.name || input.getAttribute('aria-label') || 'Article';
    const header = element('div', 'le-header');
    const tools = element('div', 'le-tools');
    tools.setAttribute('role', 'group');
    tools.setAttribute('aria-label', 'Text formatting');
    const surface = element('div', 'le-content');
    const preview = element('div', 'le-content le-preview');
    const footer = element('div', 'le-footer');
    const count = element('span');
    const tableTools = element('div', 'le-table-tools');
    const modes = element('div', 'le-modes');
    const area = element('div', 'le-area');
    let mode = 'Write';

    if (config.height) root.style.setProperty('--le-height', config.height + 'px');
    const editor = new Editor({
        element: surface,
        content: clean(input.value),
        injectCSS: false,
        extensions: [
            StarterKit.configure({
                link: { openOnClick: false, autolink: false, isAllowedUri: isLink, HTMLAttributes: { target: null, rel: null } }
            }),
            TextStyle, Color, FontSize, FontFamily, Highlight.configure({ multicolor: true }),
            Superscript, Subscript, Indentation, TextAlign.configure({ types: ['heading', 'paragraph'] }),
            ...options.extensions,
            ...(config.live ? [LiveCursors] : []),
            ...(config.collaboration && config.comments !== false ? [Annotations] : []),
            ArticleImage, ArticleBlock, Syntax, DocumentFeatures, Note, Spacing, CellFill, TableKit.configure({ table: { resizable: full, cellMinWidth: 40 } })
        ],
        editorProps: {
            attributes: { 'aria-label': name, role: 'textbox', spellcheck: 'true', 'aria-multiline': 'true', 'aria-required': String(input.required) },
            transformPastedHTML: clean,
            handlePaste(_, event) {
                if (!full) return false;
                const data = event.clipboardData;
                const file = data?.files?.[0];
                const text = data?.getData('text/plain');
                if (text?.includes('\t') && !editor.isActive('codeBlock') && !editor.isActive('table')) {
                    const pos = editor.state.selection.from;
                    import('./laika-transfers.js').then(({spreadsheet})=>{
                        if (!editor.isDestroyed) editor.chain().focus().insertContentAt(pos,spreadsheet(text,'\t')).run();
                    }).catch(error=>report(editor,error));
                    return true;
                }
                if (file?.type.startsWith('image/') && imageLibrary(input)) {
                    pasteImage(editor,input,file).catch(error=>report(editor,error));
                    return true;
                }
                return false;
            },
            handleDoubleClickOn(view, pos, node, nodePos) {
                if (node.type.name !== 'citation') return false;
                editor.commands.setNodeSelection(nodePos);
                citation(editor, node.attrs.kind);
                return true;
            },
            handleClickOn(view, pos, node, nodePos) {
                if (node.type.name !== 'image') return false;
                editor.chain().setNodeSelection(nodePos).focus().run();
                return true;
            },
            handleDrop: (_, event) => {
                if (!event.dataTransfer?.files.length) return false;
                event.preventDefault();
                return true;
            }
        }
    });
    interfaceLabels(editor, config);
    const t = editor.t;
    const actions = [];
    function section() {
        const group = element('div', 'le-group');
        tools.append(group);
        return group;
    }
    function action(group, title, glyph, command, active) {
        const item = button(title, glyph, () => command(editor.chain().focus()).run());
        group.append(item);
        if (active) actions.push(() => item.setAttribute('aria-pressed', String(editor.isActive(active))));
        return item;
    }
    const history = section();
    const undo = action(history, 'Undo', Undo2, c => c.undo());
    const redo = action(history, 'Redo', Redo2, c => c.redo());
    const blocks = menu('Paragraph style', [['p', 'Paragraph'], ...[1,2,3,4,5,6].map(n => [n, 'Heading ' + n])],
        value => value === 'p' ? editor.chain().focus().setParagraph().run() : editor.chain().focus().setHeading({ level: +value }).run());
    const typography = section();
    typography.classList.add('le-typography');
    const refreshSize = fontSizeControl(editor, typography, blocks);
    const marks = section();
    action(marks, 'Bold', Bold, c => c.toggleBold(), 'bold');
    action(marks, 'Italic', Italic, c => c.toggleItalic(), 'italic');
    action(marks, 'Underline', Underline, c => c.toggleUnderline(), 'underline');
    action(marks, 'Strikethrough', Strikethrough, c => c.toggleStrike(), 'strike');
    action(marks, 'Subscript', Sub, c => c.toggleSubscript(), 'subscript');
    action(marks, 'Superscript', Sup, c => c.toggleSuperscript(), 'superscript');
    const paint = section();
    const color = element('input');
    color.type = 'color';
    color.value = '#126657';
    color.title = 'Text color';
    color.setAttribute('aria-label', color.title);
    color.onchange = () => editor.chain().focus().setColor(color.value).run();
    paint.append(color);
    action(paint, 'Highlight', Highlighter, c => c.toggleHighlight({ color: '#ffec99' }), 'highlight');
    action(paint, 'Clear formatting', RemoveFormatting, c => c.unsetAllMarks().clearNodes());
    const align = section();
    for (const [direction, glyph] of [['left', AlignLeft], ['center', AlignCenter], ['right', AlignRight], ['justify', AlignJustify]]) {
        action(align, 'Align ' + direction, glyph, c => c.setTextAlign(direction), { textAlign: direction });
    }
    const lists = section();
    action(lists, 'Bullet list', List, c => c.toggleBulletList(), 'bulletList');
    action(lists, 'Numbered list', ListOrdered, c => c.toggleOrderedList(), 'orderedList');
    const indent = action(lists, 'Indent', IndentIncrease, c => c.changeIndent(1));
    const outdent = action(lists, 'Outdent', IndentDecrease, c => c.changeIndent(-1));
    const code = section();
    action(code, 'Quote', Quote, c => c.toggleBlockquote(), 'blockquote');
    action(code, 'Inline code', Code, c => c.toggleCode(), 'code');
    action(code, 'Code block', SquareCode, c => c.toggleCodeBlock(), 'codeBlock');
    action(code, 'Divider', Minus, c => c.setHorizontalRule());
    const insert = section();
    insert.append(button('Link', Link, () => linkDialog(editor)));
    action(insert, 'Unlink', Unlink, c => c.extendMarkRange('link').unsetLink());
    insert.append(button('Image', Picture, () => imageDialog(editor, input, isImage)));
    insert.append(button('Insert table', Table, () => tableDialog(editor)));
    const refreshTable = tableToolbar(editor, tableTools);

    const imageTools = element('div', 'le-tools le-image-tools');
    imageTools.setAttribute('role', 'group');
    imageTools.setAttribute('aria-label', 'Selected image');
    const updateImage = attrs => editor.chain().focus().updateAttributes('image', attrs).run();
    const edit = button('Edit image', Pencil, () => imageDialog(editor, input, isImage));
    edit.append('Edit');
    const placement = element('div', 'le-placement');
    placement.setAttribute('role', 'group');
    placement.setAttribute('aria-label', 'Image alignment');
    for (const [side, symbol] of [['left', AlignHorizontalJustifyStart], ['center', AlignHorizontalJustifyCenter], ['right', AlignHorizontalJustifyEnd]]) {
        const control = button('Align image ' + side, symbol, () => updateImage({
            placement: side, wrap: side !== 'center' && editor.getAttributes('image').wrap
        }));
        control.dataset.side = side;
        placement.append(control);
    }
    const imageSize = menu('Image size', [['', 'Original'], ['25%', '25%'], ['50%', '50%'], ['75%', '75%'], ['100%', 'Full width']],
        size => updateImage({ size, wrap: !!size && size !== '100%' && editor.getAttributes('image').wrap }));
    const flow = menu('Text placement', [['', 'Text below'], ['left', 'Text on left'], ['right', 'Text on right']], side => {
        if (!side) return updateImage({ wrap: false });
        const { size } = editor.getAttributes('image');
        updateImage({ wrap: true, placement: side === 'left' ? 'right' : 'left',
            size: !size || size === '100%' ? '50%' : size });
    });
    const sizeLabel = element('span');
    sizeLabel.setAttribute('aria-hidden', 'true');
    function imageMenu(select, symbol, label, optionIcons) {
        const wrapper = element('div', 'le-image-menu');
        wrapper.append(icon(symbol));
        if (label) wrapper.append(label);
        wrapper.append(icon(ChevronDown), select);
        if (CSS.supports('appearance', 'base-select')) {
            for (const option of select.options) {
                option.prepend(icon(optionIcons?.[option.value] || symbol));
            }
        }
        return wrapper;
    }
    const sizeMenu = imageMenu(imageSize, MoveHorizontal, sizeLabel);
    const flowMenu = imageMenu(flow, TextWrap, null, { '': PanelTop, left: PanelRight, right: PanelLeft });
    const writeBeside = button('Write beside image', null, () => {
        const { $to, node } = editor.state.selection;
        if (node?.type.name !== 'image') return;
        const chain = editor.chain().focus();
        if ($to.nodeAfter?.type.name !== 'paragraph') {
            chain.insertContentAt($to.pos, { type: 'paragraph' });
        }
        chain.setTextSelection($to.pos + 1).scrollIntoView().run();
    });
    writeBeside.className = 'le-write-beside';
    const remove = button('Remove image', Trash2, () => detachImage(editor));
    remove.title = 'Remove image from article (keeps the uploaded file)';
    remove.className = 'le-remove-image';
    imageTools.append(edit, placement, sizeMenu, flowMenu, writeBeside);

    if (full) imageFeatures(editor, input, surface, area, imageTools, isLink);
    else {
        paint.remove();
        code.remove();
        align.remove();
        insert.querySelector('[data-le-command="Insert table"]').remove();
    }
    imageTools.append(remove);

    function refresh() {
        undo.disabled = !editor.can().undo();
        redo.disabled = !editor.can().redo();
        indent.disabled = !editor.can().changeIndent(1);
        outdent.disabled = !editor.can().changeIndent(-1);
        blocks.value = editor.getAttributes('heading').level || 'p';
        refreshSize();
        tableTools.hidden = !full || mode !== 'Write' || !editor.isActive('table');
        if (!tableTools.hidden) refreshTable();
        const selected = editor.state.selection.node;
        imageTools.hidden = mode !== 'Write' || selected?.type.name !== 'image';
        if (!imageTools.hidden) {
            for (const control of placement.children) {
                control.setAttribute('aria-pressed', String(control.dataset.side === selected.attrs.placement));
            }
            flow.value = selected.attrs.wrap ? (selected.attrs.placement === 'left' ? 'right' : 'left') : '';
            flow.title = t('Text placement') + ' – ' + flow.selectedOptions[0].text;
            writeBeside.hidden = !selected.attrs.wrap;
            imageSize.querySelector('[data-custom]')?.remove();
            if (selected.attrs.size && ![...imageSize.options].some(opt => opt.value === selected.attrs.size)) {
                const custom = new Option(selected.attrs.size,selected.attrs.size);
                if (CSS.supports('appearance', 'base-select')) custom.prepend(icon(MoveHorizontal));
                custom.dataset.custom = '';
                imageSize.add(custom);
            }
            imageSize.value = selected.attrs.size;
            sizeLabel.textContent = selected.attrs.size || t('Original');
        }
        for (const update of actions) update();
    }

    // ProseMirror reuses immutable blocks across edits. Serialize only changed
    // blocks in large articles, preserving full serialization for custom schemas.
    const rendered = new WeakMap();
    function articleHTML() {
        const doc = editor.state.doc;
        if (doc.childCount < 100 || options.extensions.length) return editor.getHTML();
        const serializer = DOMSerializer.fromSchema(editor.schema);
        const buffer = document.createElement('div');
        const parts = [];
        doc.forEach(block => {
            if (!rendered.has(block)) {
                buffer.replaceChildren(serializer.serializeNode(block));
                rendered.set(block,buffer.innerHTML);
            }
            parts.push(rendered.get(block));
        });
        return parts.join('');
    }

    function sync(notify = true) {
        const text = editor.getText().trim();
        if (mode !== 'HTML') {
            const html = articleHTML();
            input.value = text || html.includes('<img ') ? html : '';
            if (mode === 'Preview') {
                preview.innerHTML = clean(html);
                enhanceArticle(preview, {translate:t});
            }
        }
        const words = text && (config.wordCount !== false || config.readingTime) ? text.split(/\s+/u).length : 0;
        count.textContent = config.wordCount === false ? '' :
            words + ' ' + t(words === 1 ? 'word' : 'words') + ' · ' + Array.from(text).length + ' ' + t('characters');
        if (config.readingTime) count.textContent += (count.textContent ? ' · ' : '') + Math.ceil(words / 200) + ' ' + t('min read');
        const length = input.minLength > 0 || input.maxLength >= 0 ? Array.from(input.value).length : 0;
        const short = length && length < input.minLength;
        const long = input.maxLength >= 0 && length > input.maxLength;
        input.setCustomValidity(short || long ? t('Check the HTML length limit.') : '');
        if (notify) {
            input.removeAttribute('aria-invalid');
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }
    let updateWorkspace;
    function view(next) {
        if (mode === 'HTML') editor.commands.setContent(clean(input.value), { emitUpdate: false });
        mode = next;
        root.dataset.mode = next;
        updateWorkspace?.(next);
        for (const control of modes.children) control.setAttribute('aria-pressed', String(control.dataset.leCommand === next));
        tools.hidden = surface.hidden = next !== 'Write';
        preview.hidden = next !== 'Preview';
        input.tabIndex = next === 'HTML' ? 0 : -1;
        preview.replaceChildren();
        refresh();
        sync(false);
    }
    for (const [title, glyph] of [['Write', Pencil], ['HTML', CodeXml], ['Preview', Eye]]) {
        const control = button(title, glyph, () => view(title));
        control.append(document.createTextNode(title));
        modes.append(control);
    }
    const expand = button('Expand editor', Maximize2, () => fullscreen(!root.classList.contains('le-expanded')));
    function fullscreen(enabled) {
        root.classList.toggle('le-expanded', enabled);
        if (!enabled) root.classList.remove('le-focus');
        expand.title = t(enabled ? 'Exit expanded view' : 'Expand editor');
        expand.setAttribute('aria-label', expand.title);
        expand.replaceChildren(icon(enabled ? Minimize2 : Maximize2));
    }
    root.onkeydown = event => {
        if (event.key === 'Escape') fullscreen(false);
    };
    header.append(modes, expand);
    footer.append(count);
    if (label?.contains(input)) {
        input.id ||= 'le-' + (input.form?.dataset.laikaForm || input.id || 'editor') + '-' + input.name;
        label.htmlFor = input.id;
        label.after(input);
    }
    input.before(root);
    root.append(header, tools, imageTools, tableTools, area, footer);
    area.append(surface, preview, input);
    input.classList.add('le-source');
    input.setAttribute('aria-label', name + ' HTML');
    root.style.setProperty('--le-rows', Math.max(input.rows, 8));
    input.addEventListener('focus', () => {
        if (mode !== 'HTML') {
            if (mode === 'Preview') view('Write');
            editor.commands.focus();
        }
    },{signal});
    input.addEventListener('input', () => {
        if (mode === 'HTML') {
            input.setCustomValidity('');
            count.textContent = Array.from(input.value).length + ' ' + t('HTML characters');
        }
    },{signal});
    const plugins = install(options,editor,tools,clean);
    writingTools({plugins,editor, config, input, root, tools, header, footer, clean, isLink,
        write: () => { if (mode !== 'Write') view('Write'); },
        uploadFile: () => uploadFile(editor,input,config.attachments),
        gallery: kind => gallery(editor,input,kind)
    });
    if (config.collaboration) collaboration({editor, config, input, header, clean, write: () => {
        if (mode !== 'Write') view('Write');
    }});
    updateWorkspace = workspace({ editor, config, root, area, header, preview });
    layout(tools, config.toolbar);
    for (const section of [header, tools, tableTools, imageTools]) editor.localize(section);
    editor.on('transaction', refresh);
    editor.on('update', () => sync());
    form?.addEventListener('reset', () => queueMicrotask(() => {
        editor.commands.setContent(clean(input.defaultValue), { emitUpdate: false });
        mode = 'Write';
        view('Write');
    }),{signal});
    form?.addEventListener('laika:dispose', () => editor.destroy(), { once: true,signal });
    view('Write');
    const instance = {editor,root,destroy:()=>editor.destroy()};
    instances.set(input,instance);
    editor.on('destroy',()=>{
        lifecycle.abort();
        instances.delete(input);
        setProvider(input,null);
        root.before(input);
        root.remove();
        input.classList.remove('le-source');
        for (const [name,value] of original) {
            if (value === null) input.removeAttribute(name);
            else input.setAttribute(name,value);
        }
    });
    plugins.ready();
    return instance;
}
