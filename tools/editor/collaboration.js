import { liveSession } from './live.js';
import { Extension, createDocument } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import { MessagesSquare, RefreshCw, Send, History, Check, X, GitPullRequest, MessageSquarePlus } from 'lucide';
import { button, element, panel } from './controls.js';

const annotations = new PluginKey('editorComments');

// Match a quote within a single text block. Avoid highlighting the wrong
// occurrence after an edit when the same passage appears more than once.
function ranges(doc, threads) {
    const marks = [];
    const blocks = [];
    doc.descendants((node, pos) => {
        if (node.isTextblock) {
            blocks.push({pos:pos+1, text:node.textBetween(0,node.content.size,'','\uFFFC')});
            return false;
        }
    });
    for (const thread of threads) {
        const quote = thread.anchor;
        if (!quote) continue;
        const hits = [];
        for (const block of blocks) {
            const at = Number(thread.anchor_pos) - block.pos;
            if (at >= 0 && block.text.startsWith(quote,at)) {
                hits.splice(0,hits.length,block.pos + at);
                break;
            }
            if (hits.length > 1) continue;
            const first = block.text.indexOf(quote);
            if (first >= 0) {
                hits.push(block.pos + first);
                if (block.text.indexOf(quote,first+1) >= 0) hits.push(-1);
            }
        }
        if (hits.length === 1) marks.push(Decoration.inline(hits[0],hits[0]+quote.length,
            {class:'le-annotation','data-thread':thread.id},{thread:thread.id}));
    }
    return DecorationSet.create(doc,marks);
}

export const Annotations = Extension.create({
    name:'editorComments',
    addProseMirrorPlugins() {
        return [new Plugin({
            key:annotations,
            state:{
                init:()=>DecorationSet.empty,
                apply(tr, previous) {
                    const threads = tr.getMeta(annotations);
                    if (threads) return ranges(tr.doc,threads);
                    return previous.map(tr.mapping,tr.doc);
                }
            },
            props:{decorations:state=>annotations.getState(state)}
        })];
    }
});

function action(editor, label, glyph, run) {
    const btn = button(label,glyph,run);
    if (glyph) btn.append(label);
    editor.localize(btn);
    return btn;
}

function comparison(editor,body, left, right, clean, labels) {
    const pair = element('section','le-compare-revisions');
    for (const [i,html] of [left,right].entries()) {
        const side = element('section');
        const article = element('article','le-content');
        article.innerHTML = clean(html);
        side.append(element('strong','',editor.t(labels[i])),article);
        pair.append(side);
    }
    body.append(pair);
    const [a,b] = [...pair.querySelectorAll('article')].map(el=>el.innerText);
    if (a === b) return;
    let start = 0, end = 0;
    const limit = Math.min(a.length,b.length);
    while (start < limit && a[start] === b[start]) start++;
    while (end < limit-start && a[a.length-end-1] === b[b.length-end-1]) end++;
    const diff = element('p','le-text-change');
    diff.append(a.slice(Math.max(0,start-36),start),element('del','',a.slice(start,a.length-end)),
        element('ins','',b.slice(start,b.length-end)),b.slice(b.length-end,b.length-end+36));
    body.append(diff);
}

export function collaboration({editor, config, input, header, clean, write}) {
    const endpoint = config.collaboration;
    const controller = new AbortController();
    let state, baseline, tracking = false, busy = false;
    const open = button('Collaboration', MessagesSquare, () => show());
    const badge = button('Review tracked changes', GitPullRequest, () => show('changes'));
    badge.append('Tracking');
    badge.hidden = true;
    const bar = header.querySelector('.le-utilities') || header;
    bar.insertBefore(open,bar.lastElementChild);
    open.before(badge);
    editor.on('destroy',()=>controller.abort());

    async function request(values = {}) {
        const url = new URL(endpoint,location.href);
        const method = values.action ? 'POST' : 'GET';
        const body = method === 'POST' ? new FormData() : null;
        const params = body || url.searchParams;
        params.set('document',config.document);
        for (const [name,value] of Object.entries(values)) params.set(name,value);
        if (body) body.set('_token',input.form?.elements.namedItem('_token')?.value || input.dataset.csrf || '');
        const response = await fetch(url,{method,body,signal:controller.signal,
            headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
        const result = await response.json().catch(()=>null);
        if (!response.ok || !result || response.redirected) {
            throw Error(result?.message || 'Cannot load collaboration. Check sign-in, permissions and the editor endpoint.');
        }
        if (body && !['presence','read'].includes(values.action)) resetLive?.publish?.();
        return result;
    }
    const alerts = element('span','le-alerts');
    alerts.setAttribute('aria-live','polite');
    open.append(alerts);
    const seen = new Set();
    let reviewing = false, pendingReview = false;
    const announced = new Set();
    function notify(latest) {
        state = latest;
        const unread = config.comments === false ? [] : latest.notifications?.filter(id=>!seen.has(id)) || [];
        alerts.textContent = unread.length ? String(unread.length) : '';
        const fresh = unread.filter(id=>!announced.has(id));
        fresh.forEach(id=>announced.add(id));
        if (fresh.length) input.dispatchEvent(new CustomEvent('laika:mentions',{bubbles:true,detail:fresh}));
        annotate();
    }
    const resetLive = config.live && liveSession({editor, config, input, header, clean, request, notify,
        paused:()=>tracking || pendingReview || reviewing || busy, onVersion:value=>baseline=value});
    const content = async id => (await request({id})).content;
    function annotate() {
        if (config.comments === false || editor.isDestroyed) return;
        editor.view.dispatch(editor.state.tr.setMeta(annotations,state.comments.filter(c=>!c.parent_id && !c.decision)));
    }
    function track(value) {
        tracking = value;
        const status = header.parentElement.querySelector('.le-live');
        if (status && (value || pendingReview)) status.textContent = editor.t('Live sync paused for review.');
        badge.hidden = !value;
    }
    function load(html, version, historical = false) {
        editor.commands.setContent(clean(html));
        pendingReview = historical;
        baseline = version;
        if (resetLive) resetLive(editor.state.doc,version);
        track(false);
        annotate();
    }
    function byline(entry) {
        const time = new Date(Number(entry.created_at)*1000).toLocaleString();
        return element('small','',(config.authorAttribution === false ? '' : entry.author + ' · ') + time);
    }
    editor.view.dom.addEventListener('click', event => {
        const id = event.target.closest('[data-thread]')?.dataset.thread;
        if (id) show('comments',id);
    });
    function show(initial, threadId) {
        write();
        const {from,to,$from,$to} = editor.state.selection;
        const selection = $from.sameParent($to) && $from.parent.isTextblock ?
            editor.state.doc.textBetween(from,to,'','\uFFFC') : '';
        const anchor = selection.includes('\uFFFC') ? '' : selection.trim();
        let active = initial || (anchor && config.comments !== false ? 'comments' : tracking ? 'changes' : 'history');
        const ui = panel(editor, 'Collaboration','',null);
        reviewing = true;
        ui.dialog.addEventListener('close',()=>reviewing=false);
        ui.dialog.classList.add('le-team');
        const nav = element('div','le-team-nav'), body = element('section','le-team-body');
        ui.body.append(nav,body);
        ui.form.onsubmit = event => event.preventDefault();
        const onDestroy = () => ui.dialog.close();
        editor.on('destroy',onDestroy);
        ui.dialog.addEventListener('close',()=>editor.off('destroy',onDestroy));
        async function run(task) {
            if (busy) return;
            busy = ui.body.inert = true;
            ui.notice.textContent = editor.t('Loading…');
            try {
                const message = await task();
                ui.notice.textContent = typeof message === 'string' ? message : '';
            } catch (error) { ui.notice.textContent = editor.t(error.message); }
            finally { busy = ui.body.inert = false; }
        }
        const control = (label,glyph,task) => action(editor,label,glyph,()=>run(task));
        async function refresh() {
            const result = await request();
            if (!ui.dialog.open || editor.isDestroyed) return;
            notify(result);
            if (!state.version) baseline = 0;
            if (baseline === undefined && state.version) {
                const saved = await content(state.revisions[0].id);
                if (createDocument(clean(saved),editor.schema).eq(editor.state.doc)) baseline = state.version;
            }
            render();
        }
        async function post(action, fields, message) {
            const result = await request({action, version:state.version,...fields});
            if (editor.isDestroyed) return;
            if (['restore','accept'].includes(action) && result.decision !== 'reject') load(result.content,result.version);
            if (result.decision === 'reject') message = 'Changes rejected.';
            if (action === 'save') {
                pendingReview = false;
                baseline = result.version;
                if (resetLive) resetLive(editor.state.doc,result.version);
            }
            if (action === 'suggest') {
                pendingReview = true;
                track(false);
            }
            await refresh();
            return editor.t(message);
        }
        function render() {
            body.replaceChildren();
            nav.replaceChildren();
            const tabs = [];
            if (config.comments !== false) tabs.push(['comments','Comments']);
            if (config.trackChanges !== false) tabs.push(['changes','Changes']);
            tabs.push(['history',config.revisionHistory === false ? 'Shared draft' : 'Revisions']);
            if (!tabs.some(([key])=>key === active)) active = tabs[0][0];
            for (const [key,label] of tabs) {
                const item = button(editor.t(label),null,()=>{active = key; render();ui.notice.textContent = '';});
                item.setAttribute('aria-pressed',String(active===key));
                nav.append(item);
            }
            nav.append(control('Refresh',RefreshCw,refresh));
            if (active === 'comments') comments();
            else if (active === 'changes') changes();
            else history();
        }
        function compose(parent, id) {
            const text = element('textarea');
            text.rows = 2;
            parent.append(element('small','',editor.t('Mention someone with @ followed by their display name.')));
            text.maxLength = 4000;
            text.placeholder = editor.t(id ? 'Write a reply' : 'Add a comment');
            text.setAttribute('aria-label',text.placeholder);
            const matches = element('div','le-mentions');
            text.oninput = () => {
                matches.replaceChildren();
                const match = /(?:^|\s)@([^@\n]{0,80})$/u.exec(text.value.slice(0,text.selectionStart));
                if (!match) return;
                const start = text.selectionStart - match[1].length, end = text.selectionStart;
                for (const name of (state.mentions || []).filter(n=>n.toLowerCase().startsWith(match[1].toLowerCase())).slice(0,6)) {
                    matches.append(button('@'+name,null,()=>{
                        text.setRangeText(name+' ',start,end,'end');
                        text.focus();
                        matches.replaceChildren();
                    }));
                }
            };
            parent.append(text,matches,control(id ? 'Reply' : 'Post comment',Send,()=>{
                if (!text.value.trim()) throw Error('Write a message first.');
                return post(id ? 'reply' : 'comment', {
                    ...(id ? {id} : {anchor,position:from + selection.indexOf(anchor)}),content:text.value
                },'Message saved.');
            }));
        }
        function comments() {
            const notices = state.notifications || [];
            for (const id of notices) {
                if (seen.has(id)) continue;
                seen.add(id);
                request({action:'read',id}).catch(error=>{
                    seen.delete(id);
                    ui.notice.textContent = editor.t(error.message);
                });
            }
            alerts.textContent = '';
            if (state.permissions.comment) {
                if (anchor && anchor.length <= 1000) {
                    body.append(element('blockquote','',anchor));
                    compose(body);
                } else body.append(element('p','',editor.t('Select up to 1,000 characters within one paragraph to start a thread.')));
            }
            const roots = state.comments.filter(c=>!c.parent_id);
            if (!roots.length) body.append(element('p','',editor.t('No discussions yet.')));
            if (threadId) roots.sort((a,b)=>Number(b.id===threadId)-Number(a.id===threadId));
            for (const item of roots) {
                const card = element('section','le-team-card');
                const mark = annotations.getState(editor.state).find(undefined,undefined,s=>s.thread===item.id)[0];
                const jump = button(item.anchor,null,()=>{
                    ui.dialog.close();
                    editor.chain().focus().setTextSelection({from:mark.from,to:mark.to}).scrollIntoView().run();
                });
                jump.disabled = !mark;
                card.append(jump);
                if (!mark && !item.decision) card.append(element('small','',editor.t('Passage not found in this draft.')));
                for (const entry of [item,...state.comments.filter(c=>c.parent_id===item.id)]) {
                    const line = element('section',entry.parent_id ? 'le-team-reply' : '');
                    if (notices.includes(entry.id)) line.append(element('strong','',editor.t('Mention or reply')));
                    line.append(byline(entry),element('p','',entry.content));
                    card.append(line);
                }
                if (item.decision) card.append(element('small','',editor.t('Resolved')));
                if (state.permissions.review) card.append(control(item.decision ? 'Reopen' : 'Resolve',Check,
                    ()=>post(item.decision ? 'reopen' : 'resolve',{id:item.id},'')));
                if (!item.decision && state.permissions.comment) card.append(control('Reply',MessageSquarePlus,()=>{
                    if (!card.querySelector('textarea')) compose(card,item.id);
                }));
                body.append(card);
            }
        }
        function history() {
            if (!state.version) {
                body.append(element('p','',editor.t('No shared revisions yet. An editor can save the first revision.')));
            } else {
                body.append(element('p','',editor.t('Latest shared revision') + ' · ' + state.version));
                if (baseline !== state.version) body.append(element('p','',editor.t('Compare the latest revision before saving or proposing changes.')));
            }
            if (state.permissions.save && !tracking && baseline === state.version) {
                body.append(control('Save shared revision',History,()=>post('save',{content:editor.getHTML()},'Shared revision saved.')));
            }
            for (const entry of config.revisionHistory === false ? state.revisions.slice(0,1) : state.revisions) {
                const card = element('section','le-team-card');
                const source = state.revisions.find(item=>item.id===entry.parent_id);
                const latest = Number(entry.version) === state.version;
                card.append(element('strong','',editor.t('Revision') + ' ' + entry.version + (source ? ' · ' + editor.t('Restored from') + ' ' + source.version :
                    entry.parent_id ? ' · ' + editor.t('Accepted change') : '')),byline(entry));
                card.append(control('Compare',History,async()=>{
                    const html = await content(entry.id);
                    body.replaceChildren();
                    comparison(editor,body,editor.getHTML(),html,clean,['Your draft',editor.t('Revision') + ' ' + entry.version]);
                    body.append(element('p','',editor.t('Loading replaces the current editor contents. Restoring also creates a new shared revision.')));
                    body.append(control('Load into editor',null,()=>{
                        load(html,Number(entry.version),!latest);
                        ui.dialog.close();
                    }));
                    if (latest && (pendingReview || baseline !== state.version)) {
                        body.append(control('Keep my draft against this revision',null,()=>{
                            pendingReview = false;
                            baseline = state.version;
                            if (resetLive) resetLive(createDocument(clean(html),editor.schema),state.version);
                            render();
                        }));
                    }
                    if (!latest && state.permissions.save) {
                        body.append(control('Restore as new revision',History,()=>post('restore',{id:entry.id},'Revision restored.')));
                    }
                    body.append(control('Back',null,render));
                }));
                body.append(card);
            }
        }
        function changes() {
            const latest = state.revisions[0];
            if (state.permissions.suggest) {
                if (!latest || baseline !== state.version) {
                    body.append(element('p','',latest ? editor.t('Compare the latest revision before submitting changes.') :
                        editor.t('An editor must save the first shared revision before you can track edits.')));
                    body.append(control('Open shared draft',History,()=>{ active='history'; render(); }));
                } else if (!tracking) {
                    body.append(element('p','',editor.t('Track edits against revision') + ' ' + state.version + '. ' + editor.t('Your edits stay local until submitted for review.')));
                    body.append(control('Start tracking',GitPullRequest,()=>{
                        track(true);
                        ui.dialog.close();
                        editor.commands.focus();
                    }));
                } else {
                    body.append(control('Review my edits',GitPullRequest,async()=>{
                        const saved = await content(latest.id);
                        if (createDocument(clean(saved),editor.schema).eq(editor.state.doc)) throw Error('There are no edits to submit.');
                        body.replaceChildren();
                        const draft = editor.getHTML();
                        comparison(editor,body,saved,draft,clean,[editor.t('Revision') + ' ' + state.version,'Your edits']);
                        body.append(control('Submit for review',Send,()=>post('suggest',{content:draft},'Change submitted. Your draft is still open.')));
                        body.append(control('Back',null,render));
                    }));
                }
                if (tracking) body.append(control('Stop tracking and keep edits',X,()=>{ track(false); render(); }));
            }
            if (!state.changes.length) body.append(element('p','',editor.t('No changes submitted yet.')));
            for (const change of state.changes) {
                const card = element('section','le-team-card');
                const stale = Number(change.version) !== state.version;
                const status = change.decision === 'partial' ? 'Partially accepted' : change.decision === 'accept' ? 'Accepted' : change.decision === 'reject' ? 'Rejected' :
                    stale ? 'Outdated' : 'Pending review';
                card.append(element('strong','',editor.t(status) + ' · ' + editor.t('Based on revision') + ' ' + change.version),byline(change));
                if (change.reviewer && config.authorAttribution !== false) card.append(element('small','',editor.t('Reviewed by') + ' ' + change.reviewer));
                card.append(control('View changes',GitPullRequest,async()=>{
                    const base = state.revisions.find(item=>item.version===change.version);
                    if (!base) throw Error('The comparison revision has expired.');
                    const [before,after] = await Promise.all([content(base.id),content(change.id)]);
                    body.replaceChildren();
                    comparison(editor,body,before,after,clean,[editor.t('Revision') + ' ' + change.version,'Proposed edits']);
                    if (!change.decision && state.permissions.review) {
                        if (!stale) {
                            body.append(element('p','',editor.t('Accepting saves a new shared revision and replaces your open draft.')));
                            body.append(control('Review characters',GitPullRequest,async()=>{
                                const {characters} = await request({id:change.id,blocks:'characters'});
                                body.replaceChildren();
                                const choices = characters.map(({before,after,context})=>{
                                    const line = element('label','le-character'), check = element('input');
                                    check.type = 'checkbox';
                                    check.checked = true;
                                    line.append(check,context,element('del','',before),element('ins','',after));
                                    body.append(line);
                                    return check;
                                });
                                body.append(control('Apply decisions',Check,()=>post('accept',{
                                    id:change.id,mode:'characters',choices:choices.map(c=>Number(c.checked)).join('')
                                },'Changes accepted.')),control('Back',null,render));
                            }));
                            body.append(control('Review individual blocks',GitPullRequest,async()=>{
                                const {blocks} = await request({id:change.id,blocks:1});
                                body.replaceChildren();
                                const choices = blocks.map(({before,after})=>{
                                    const check = element('input');
                                    check.type = 'checkbox';
                                    check.checked = true;
                                    if (before !== after) {
                                        const label = element('label');
                                        label.append(check,editor.t('Use proposed block'));
                                        body.append(label);
                                        comparison(editor,body,before,after,clean,['Original','Proposed']);
                                    }
                                    return check;
                                });
                                body.append(control('Apply decisions',Check,()=>post('accept',{
                                    id:change.id,choices:choices.map(c=>Number(c.checked)).join('')
                                },'Changes accepted.')),control('Back',null,render));
                            }));
                            body.append(control('Accept changes',Check,()=>post('accept',{id:change.id},'Changes accepted.')));
                        } else body.append(element('p','',editor.t('A newer revision exists. This proposal cannot be accepted.')));
                        body.append(control('Reject changes',X,()=>post('reject',{id:change.id},'Changes rejected.')));
                    }
                    body.append(control('Back',null,render));
                }));
                body.append(card);
            }
        }
        run(refresh);
    }
}
