import { element } from './controls.js';

const controls = {
    Undo: 'undo', Redo: 'redo', 'Paragraph style': 'heading', Bold: 'bold', Italic: 'italic',
    Underline: 'underline', Strikethrough: 'strike', Subscript: 'subscript', Superscript: 'superscript',
    'Text color': 'color', Highlight: 'highlight', 'Clear formatting': 'clear',
    'Align left': 'left', 'Align center': 'center', 'Align right': 'right', 'Align justify': 'justify',
    'Bullet list': 'bulletList', 'Numbered list': 'orderedList', Indent: 'indent', Outdent: 'outdent',
    Quote: 'quote', 'Inline code': 'code', 'Code block': 'codeBlock', Divider: 'divider',
    Link: 'link', Unlink: 'unlink', Image: 'image', 'Insert table': 'table',
    Typography: 'typography', 'Find and replace': 'find', 'Insert block': 'insert'
};

export function layout(tools, order) {
    const nodes = new Map();
    for (const node of tools.querySelectorAll(':scope > .le-group > *')) {
        if (node.closest('.le-plugin-tools')) continue;
        const id = node.matches('.le-size') ? 'size' : controls[node.title];
        if (id) {
            node.dataset.leTool = id;
            nodes.set(id, node);
        }
    }
    if (!Array.isArray(order) || !order.length || order.some(id => id !== '|' && !nodes.has(id))) return;
    const groups = [element('div', 'le-group')];
    for (const id of order) {
        if (id === '|') groups.push(element('div', 'le-group'));
        else groups.at(-1).append(nodes.get(id));
    }
    const plugins = tools.querySelector('.le-plugin-tools');
    tools.replaceChildren(...groups);
    if (plugins) tools.append(plugins);
}

export function interfaceLabels(editor, { locale, labels = {} }) {
    editor.t = key => {
        if (Object.hasOwn(labels, key) && typeof labels[key] === 'string') return labels[key];
        if (/^Heading [1-6]$/.test(key)) return editor.t('Heading') + key.slice(-2);
        return key;
    };
    // Call only on static UI before filling in document text, file names or discussion data.
    editor.localize = node => {
        if (locale) node.lang = locale;
        if (!Object.keys(labels).length) return;
        const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const text = walker.currentNode;
            const key = text.data.trim();
            if (!key || text.parentElement.matches('code,textarea,script,style')) continue;
            if (text.parentElement.matches('option:not([value])')) text.parentElement.setAttribute('value', text.parentElement.value);
            text.data = text.data.replace(key, () => editor.t(key));
        }
        for (const el of [node, ...node.querySelectorAll('[title],[aria-label],[placeholder]')]) {
            for (const attr of ['title', 'aria-label', 'placeholder']) {
                if (el.hasAttribute(attr)) el.setAttribute(attr, editor.t(el.getAttribute(attr)));
            }
        }
    };
}
