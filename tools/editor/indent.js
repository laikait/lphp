import { Extension } from '@tiptap/core';

const blocks = ['paragraph', 'heading', 'bulletList', 'orderedList'];
const lists = ['bulletList', 'orderedList'];

export const Indentation = Extension.create({
    name: 'indentation',
    addGlobalAttributes() {
        return [{
            types: blocks,
            attributes: {
                indent: {
                    default: 0,
                    parseHTML: el => parseInt(el.style.marginInlineStart, 10) || 0,
                    renderHTML: ({ indent }) => indent ? { style: 'margin-inline-start: ' + indent + 'rem' } : {}
                }
            }
        }];
    },
    addCommands() {
        return {
            changeIndent: direction => ({ tr, dispatch, commands }) => {
                const { $from, from, to } = tr.selection;
                let changed = false;
                function shift(node, pos) {
                    const current = node.attrs.indent;
                    const next = Math.min(12, Math.max(0, current + direction * 2));
                    if (next === current) return;
                    if (dispatch) tr.setNodeAttribute(pos, 'indent', next);
                    changed = true;
                }
                // Preserve real list nesting. The first item has no previous
                // sibling to nest under, so move its entire list instead.
                for (let depth = $from.sharedDepth(to); depth > 0; depth--) {
                    const list = $from.node(depth);
                    if (!lists.includes(list.type.name)) continue;
                    if (direction > 0 && $from.index(depth) > 0) return commands.sinkListItem('listItem');
                    if (direction < 0 && !list.attrs.indent) return commands.liftListItem('listItem');
                    shift(list, $from.before(depth));
                    return changed;
                }
                tr.doc.nodesBetween(from, to, (node, pos) => {
                    if (!blocks.includes(node.type.name)) return;
                    shift(node, pos);
                    return false;
                });
                return changed;
            }
        };
    }
});
