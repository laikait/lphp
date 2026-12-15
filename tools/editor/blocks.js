import { Node, Extension } from '@tiptap/core';

export const kinds = new Set('columns-2 columns-3 columns-4 column note warning button accordion tabs panel contents page-break gallery slider comparison embed audio video attachment'.split(' '));
export const ArticleBlock = Node.create({
    name: 'articleBlock', group: 'block', content: 'block+', defining: true, isolating: true,
    addAttributes: () => ({ kind: { default: 'note', parseHTML: el => el.dataset.le } }),
    parseHTML: () => [{ tag: 'div[data-le]', getAttrs: el => kinds.has(el.dataset.le) ? {} : false }],
    renderHTML: ({ node }) => ['div', { 'data-le': node.attrs.kind }, 0]
});

export const Spacing = Extension.create({
    name: 'spacing',
    addGlobalAttributes() {
        const prop = (name, css) => ({
            default: null, parseHTML: el => el.style[name] || null,
            renderHTML: attrs => attrs[name] ? { style: css + ': ' + attrs[name] } : {}
        });
        return [
            { types: ['paragraph', 'heading'], attributes: {
                lineHeight: prop('lineHeight', 'line-height'), marginBottom: prop('marginBottom', 'margin-bottom'),
                backgroundColor: prop('backgroundColor', 'background-color')
            } },
            { types: ['textStyle'], attributes: { letterSpacing: prop('letterSpacing', 'letter-spacing') } }
        ];
    }
});

export const paragraph = text => ({ type: 'paragraph', content: text ? [{ type: 'text', text }] : [] });
export const block = (kind, ...content) => ({ type: 'articleBlock', attrs: { kind }, content });
export function linkBlock(kind, href, label) {
    return block(kind, { type: 'paragraph', content: [{
        type: 'text', text: label || href, marks: [{ type: 'link', attrs: { href } }]
    }] });
}

export function layout(kind) {
    const p = paragraph;
    if (kind.startsWith('columns-')) {
        return block(kind, ...Array.from({ length: +kind.at(-1) }, (_, i) => block('column', p('Column ' + (i + 1)))));
    }
    if (kind === 'tabs') return block(kind, ...['Overview', 'Details', 'More'].map(title =>
        block('panel', p(title), p('Write your content here.'))));
    if (kind === 'accordion') return block(kind, p('Section title'), p('Write your content here.'));
    return block(kind, p(({ note: 'Note', warning: 'Important', contents: 'Table of contents', 'page-break': 'Page break' })[kind]));
}
