import katex from 'katex';
import hljs from 'highlight.js/lib/common';

export function math(source) {
    if (!source.trim() || source.length > 2000) throw Error('Enter a formula up to 2,000 characters.');
    return katex.renderToString(source,{output:'mathml',displayMode:true,trust:false,maxExpand:200,maxSize:20});
}
export function highlight(source) {
    if (!source.trim() || source.length > 20000) return null;
    return hljs.highlightAuto(source,['javascript','php','python','css','xml','sql','bash','json','java','cpp']).value;
}
export function decorate(root) {
    for (const node of root.querySelectorAll('[data-le=equation]')) {
        if (!node.querySelector('math')) {
            try { node.innerHTML = math(node.textContent); } catch { /* Keep the editable source as fallback. */ }
        }
    }
    for (const node of root.querySelectorAll('pre code')) {
        const markup = highlight(node.textContent);
        if (markup) node.innerHTML = markup;
    }
}
