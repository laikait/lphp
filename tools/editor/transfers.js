import {wordFile} from './word.js';
import { unzipSync, strFromU8 } from 'fflate';
import Papa from 'papaparse';
import TurndownService from 'turndown';
import { download, panel } from './controls.js';

const p = text => ({ type: 'paragraph', content: text ? [{type:'text',text}] : [] });
export function spreadsheet(source, delimiter = '') {
    const result = Papa.parse(source, { delimiter, skipEmptyLines:true, preview:501 });
    const width = Math.max(0, ...result.data.map(row => row.length));
    if (result.errors.some(e => e.code !== 'UndetectableDelimiter') || !width || width > 50 || result.data.length > 500) {
        throw Error('Choose a valid spreadsheet with at most 500 rows and 50 columns.');
    }
    return { type:'table', content:result.data.map((row,i)=>({
        type:'tableRow', content:Array.from({length:width}, (_,j)=>({
            type:i ? 'tableCell' : 'tableHeader', content:[p(row[j])]
        }))
    })) };
}

function word(bytes) {
    const key = 'word/document.xml';
    const data = unzipSync(bytes, {filter: entry => entry.name === key && entry.originalSize <= 5000000})[key];
    if (!data) throw Error('Choose a DOCX with a document body up to 5 MB.');
    const doc = new DOMParser().parseFromString(strFromU8(data),'application/xml');
    const children = (node,tag) => [...node.getElementsByTagNameNS('*',tag)];
    const paragraph = node => {
        const style = children(node,'pStyle')[0]?.getAttribute('w:val') || '';
        const level = /^Heading([1-6])$/i.exec(style)?.[1];
        const content = [];
        for (const run of children(node,'r')) {
            const marks = [];
            for (const [tag,type] of Object.entries({b:'bold',i:'italic',u:'underline',strike:'strike'})) {
                const prop = children(run,tag)[0];
                if (prop && !['false','0','none'].includes(prop.getAttribute('w:val'))) marks.push({type});
            }
            for (const part of run.children) {
                if (part.localName === 't' && part.textContent) content.push({type:'text',text:part.textContent,marks});
                if (part.localName === 'br') content.push({type:'hardBreak'});
                if (part.localName === 'tab') content.push({type:'text',text:'\t'});
            }
        }
        return level ? {type:'heading',attrs:{level:+level},content} : {type:'paragraph',content};
    };
    const blocks = [];
    for (const child of children(doc,'body')[0]?.children || []) {
        if (child.localName === 'p') blocks.push(paragraph(child));
        if (child.localName === 'tbl') {
            const rows = [...child.children].filter(node => node.localName === 'tr').map(row=>({
                type:'tableRow',content:[...row.children].filter(node=>node.localName==='tc').map(cell=>({
                    type:'tableCell', content:children(cell,'p').map(paragraph)
                }))
            }));
            if (rows.length) blocks.push({type:'table',content:rows});
        }
    }
    if (!blocks.length) throw Error('No supported document content found.');
    return blocks;
}

export function exportCSV(rows) {
    download(Papa.unparse(rows,{escapeFormulae:true}),'text/csv;charset=utf-8','table.csv');
}

export async function transfer({editor, input, clean, root}, action) {
    if (action.startsWith('Import')) {
        const docx = action.includes('Word');
        const ui = panel(editor, action, '<label>Choose file<input required name="file" type="file"></label>', 'Insert', async ({file}) => {
            if (!file.size || file.size > 10000000) throw Error('Choose a file up to 10 MB.');
            const content = docx ? word(new Uint8Array(await file.arrayBuffer())) : spreadsheet(await file.text());
            editor.chain().focus().insertContent(content).run();
        });
        ui.get('input').accept = docx ? '.docx' : '.csv,.tsv';
        return;
    }
    const html = clean(input.value);
    if (action === 'Export Word (.docx)') return download(await wordFile(html),'application/vnd.openxmlformats-officedocument.wordprocessingml.document','article.docx');
    if (action === 'Export Markdown') {
        const markdown = new TurndownService({headingStyle:'atx',codeBlockStyle:'fenced'});
        markdown.keep(['table','details','figure']);
        download(markdown.turndown(html),'text/markdown','article.md');
    } else if (action === 'Export HTML') {
        const sheet = document.querySelector('link[data-laika-editor]').sheet;
        const css = [...sheet.cssRules].map(rule=>rule.cssText).join('\n');
        const doc = document.implementation.createHTMLDocument('Article');
        const style = doc.createElement('style');
        style.textContent = css;
        doc.head.append(style);
        doc.body.className = 'le-article';
        doc.body.innerHTML = html;
        for (const node of doc.querySelectorAll('[src],[href]')) {
            for (const key of ['src','href']) {
                const path = node.getAttribute(key);
                if (path?.startsWith('/')) node.setAttribute(key,location.origin + path);
            }
        }
        download('<!doctype html><meta charset="utf-8">' + doc.documentElement.outerHTML,'text/html','article.html');
    } else {
        const page = document.createElement('article');
        page.className = 'le-article le-print';
        page.innerHTML = html;
        if (page.querySelector("pre code,[data-le=equation]")) (await import("./laika-render.js")).decorate(page);
        document.body.append(page);
        try { window.print(); } finally { page.remove(); }
    }
}
