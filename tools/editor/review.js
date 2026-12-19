import { element, button, panel } from './controls.js';

function inspect(editor, body) {
    let level = 0, count = 0;
    function issue(pos, text) {
        count++;
        const jump = button(text, null, () => {
            body.closest('dialog').close();
            const node = editor.state.doc.nodeAt(pos);
            const chain = editor.chain().focus();
            if (node.isAtom) chain.setNodeSelection(pos);
            else chain.setTextSelection(pos + 1);
            chain.scrollIntoView().run();
        });
        body.append(jump);
    }
    editor.state.doc.descendants((node,pos) => {
        const name = node.type.name;
        if (name === 'heading') {
            const n = node.attrs.level;
            if (!node.textContent.trim()) issue(pos, editor.t('Empty heading') + ' · H' + n);
            if ((level && n > level + 1) || (!level && n > 2)) {
                issue(pos, editor.t('Skipped heading level') + ' · H' + n + ' ' + node.textContent.slice(0,60));
            }
            if (level && n === 1) issue(pos, editor.t('Review top-level heading') + ' · ' + node.textContent.slice(0,60));
            level = n;
        }
        if (name === 'image' && !node.attrs.alt?.trim()) {
            issue(pos, editor.t('Check blank alt text') + ' · ' + (node.attrs.title || node.attrs.src?.split('/').pop() || 'Image'));
        }
        if (name === 'table' && !node.firstChild?.content.content.some(c=>c.type.name === 'tableHeader')) {
            issue(pos, editor.t('Table without column headers'));
        }
        if (node.isText && node.marks.some(mark=>mark.type.name === 'link') &&
            /^(here|click here|read more|more|link)$/i.test(node.text.trim())) {
            issue(pos, editor.t('Use descriptive link text') + ' · ' + node.text);
        }
    });
    body.prepend(element('p','',count ? count + ' ' + editor.t('items to review. Choose one to jump to it.') : editor.t('No issues found in these checks.')));
    body.append(element('small','',editor.t('Decorative images may have blank alt text. Review reading order and contrast separately.')));
}

function readability(editor, body) {
    const text = editor.getText({blockSeparator:'\n'}).trim();
    const words = text.match(/[\p{L}\p{N}][\p{L}\p{N}\p{M}’'-]*/gu) || [];
    const sentences = text.split(/[.!?。！？।\n]+/).filter(line=>/[\p{L}\p{N}]/u.test(line));
    const average = words.length / Math.max(1, sentences.length);
    body.append(element('p','',words.length + ' ' + editor.t('words') + ' · ' + sentences.length + ' ' + editor.t('sentences') + ' · ' +
        average.toFixed(1) + ' ' + editor.t('words per sentence')));
    const long = sentences.filter(s=>s.trim().split(/\s+/).length > 25);
    body.append(element('strong','',long.length ? editor.t('Consider splitting these long sentences') : editor.t('No sentences over 25 words.')));
    for (const sentence of long) body.append(element('p','',sentence.trim()));
    body.append(element('small','',editor.t('Estimates use punctuation and line breaks. Sentence length alone does not measure comprehension.')));
}

function links(editor, body) {
    const urls = new Set();
    editor.state.doc.descendants(node => {
        for (const mark of node.marks) if (mark.type.name === 'link') urls.add(mark.attrs.href);
        if (node.type.name === 'image' && node.attrs.href) urls.add(node.attrs.href);
    });
    if (!urls.size) return body.append(element('p','',editor.t('No links in this article.')));
    const check = button(editor.t('Check links'),null,async () => {
        check.disabled = true;
        for (const [url, status] of rows) {
            if (!body.isConnected || !body.closest('dialog')?.open) break;
            const controller = new AbortController();
            const timeout = setTimeout(()=>controller.abort(), 7000);
            status.textContent = editor.t('Checking…');
            try {
                const target = new URL(url, location.href);
                if (!['https:', 'http:'].includes(target.protocol)) throw Error();
                const options = {credentials:'omit',referrerPolicy:'no-referrer',signal:controller.signal};
                let response = await fetch(target,{...options, method:'HEAD'});
                if ([400,405,501].includes(response.status)) {
                    response = await fetch(target,options);
                    response.body?.cancel().catch(()=>{});
                }
                status.textContent = response.ok ? 'OK' : [404,410].includes(response.status) ?
                    editor.t('Broken') + ' · ' + response.status : editor.t('Verify manually') + ' · ' + response.status;
            } catch { status.textContent = editor.t('Unverified · open to check'); }
            finally { clearTimeout(timeout); }
        }
        check.disabled = false;
    });
    body.append(element('p','',editor.t('Your browser checks each URL with HEAD and retries with GET if needed. Some sites block these requests.')),check);
    const rows = new Map();
    for (const url of urls) {
        const row = element('p'), link = element('a','',url), status = element('small','',editor.t('Unchecked'));
        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        row.append(link,element('br'),status);
        body.append(row);
        rows.set(url,status);
    }
}

function seo(editor, body, draft) {
    const title = element('input'), description = element('textarea');
    const fields = draft.fields;
    title.maxLength = 255;
    description.maxLength = 1000;
    if (fields) {
        draft.title = fields[0].value;
        draft.description = fields[1].value;
    }
    description.rows = 4;
    title.value = draft.title ?? editor.view.dom.querySelector('h1,h2,h3')?.textContent ?? '';
    description.value = draft.description ?? editor.getText().replace(/\s+/g,' ').slice(0,160);
    const first = element('label','',editor.t('Search title')), second = element('label','',editor.t('Description'));
    first.append(title);
    second.append(description);
    const heading = element('strong'), excerpt = element('p'), counts = element('small');
    const snippet = element('section','le-search-result');
    snippet.append(element('small','',location.host),heading,excerpt);
    body.append(first,second,counts,snippet,
        element('small','',editor.t(fields ? 'Submitted with this form.' : 'Preview only. These fields are not submitted or added to the article.')));
    function paint() {
        draft.title = title.value;
        draft.description = description.value;
        heading.textContent = title.value || editor.t('Untitled');
        excerpt.textContent = description.value;
        counts.textContent = Array.from(title.value).length + ' ' + editor.t('title characters') + ' · ' +
            Array.from(description.value).length + ' ' + editor.t('description characters');
    }
    title.oninput = description.oninput = () => {
        paint();
        if (fields) for (const [index,control] of [title,description].entries()) {
            fields[index].value = control.value;
            fields[index].dispatchEvent(new Event('input',{bubbles:true}));
        }
    };
    paint();
}

export function reviews(editor, add, fields) {
    const draft = {fields:fields?.every(Boolean) ? fields : null};
    for (const [name,render] of [['Accessibility checker',inspect],['Readability',readability],
        ['Check links',links],['SEO preview',seo]]) {
        add('Review',name,()=>{
            const ui = panel(editor, name,'',null);
            ui.body.classList.add('le-review');
            render(editor,ui.body,draft);
        });
    }
}
