import { createDocument, Extension } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import { element } from './controls.js';

const cursors = new PluginKey('remoteCursors');
export const LiveCursors = Extension.create({
    name: 'liveCursors',
    addProseMirrorPlugins() {
        return [new Plugin({
            key:cursors,
            state:{
                init:()=>DecorationSet.empty,
                apply(tr, previous) {
                    const people = tr.getMeta(cursors);
                    if (!people) return previous.map(tr.mapping,tr.doc);
                    return DecorationSet.create(tr.doc, people.flatMap(({author,anchor_pos}) => {
                        const pos = Number(anchor_pos);
                        if (pos < 1 || pos >= tr.doc.content.size || !tr.doc.resolve(pos).parent.inlineContent) return [];
                        return [Decoration.widget(pos, () => {
                            const flag = element('span','le-cursor');
                            flag.append(element('small','',author));
                            return flag;
                        })];
                    }));
                }
            },
            props:{decorations:state=>cursors.getState(state)}
        })];
    }
});

function difference(base, doc) {
    const from = base.content.findDiffStart(doc.content);
    if (from === null) return null;
    const {a,b} = base.content.findDiffEnd(doc.content);
    const overlap = Math.max(0,from - Math.min(a,b));
    return {from, to:a+overlap, end:b+overlap};
}

// Only rebase disjoint edits. Ambiguous boundaries require a human decision.
export function rebase(base, local, remote) {
    if (local.eq(remote)) return local;
    const mine = difference(base, local), theirs = difference(base, remote);
    if (!mine) return remote;
    if (!theirs) return local;
    if (mine.to >= theirs.from && theirs.to >= mine.from) return null;
    const shift = mine.to < theirs.from ? mine.end - mine.to : 0;
    try {
        return local.replace(theirs.from+shift, theirs.to+shift, remote.slice(theirs.from,theirs.end));
    } catch { return null; }
}

export function liveSession({editor, config, input, header, clean, request, paused, onVersion, notify}) {
    const status = element('small','le-live');
    status.setAttribute('role','status');
    header.after(status);
    const initial = editor.state.doc;
    let base, version, timer, ticks = 0, generation = 0, conflict = false;
    function reset(doc, revision) {
        conflict = false;
        base = doc;
        version = revision;
        generation++;
        onVersion(version);
    }
    const blocked = () => editor.isDestroyed || conflict || paused() || editor.view.composing ||
        !input.isConnected || document.querySelector('dialog[open].le-dialog') ||
        input.closest('.laika-editor')?.dataset.mode !== 'Write' || document.hidden;
    let socket, running = false, queued = false, retry = 0;
    function wake() {
        clearTimeout(timer);
        if (running) queued = true;
        else timer = setTimeout(run,0);
    }
    function connect(channel) {
        if (!config.socket || !channel || socket || Date.now() < retry) return;
        retry = Date.now() + 5000;
        try { socket = new WebSocket(config.socket); } catch { return; }
        socket.onopen = () => socket.send(channel);
        socket.onmessage = event => {
            if (event.data === 'refresh') { ticks = 0; wake(); }
        };
        socket.onclose = () => { socket = null; };
    }
    reset.publish = () => {
        if (socket?.readyState === WebSocket.OPEN) socket.send('refresh');
    };
    async function tick() {
        if (!navigator.onLine) {
            status.textContent = editor.t('Offline · edits pending');
            return;
        }
        if (blocked()) return;
        const token = generation;
        const stale = () => token !== generation || blocked();
        const result = await request({action:'presence', version:version ?? 0, position:editor.state.selection.head});
        if (stale()) return;
        connect(result.channel);
        const {people, permissions} = result;
        if (ticks++ % 5 === 0 && config.comments !== false) {
            const latest = await request();
            if (stale()) return;
            notify(latest);
        }
        const online = people.map(p=>config.authorAttribution === false ? editor.t('Contributor') : p.author);
        const summary = [editor.t(permissions.save ? 'Live' : 'Live · local edits only'), ...online].join(' · ');
        if (status.textContent !== summary) status.textContent = summary;
        if (!result.version && version === undefined) reset(initial,0);
        else if (result.version !== version) {
            const {content} = await request({id:result.latest});
            if (stale()) return;
            const remote = createDocument(clean(content),editor.schema);
            const local = editor.state.doc;
            const merged = base ? rebase(base,local,remote) : local.eq(remote) ? remote : initial.eq(remote) ? local : null;
            if (!merged) {
                conflict = true;
                editor.view.dispatch(editor.state.tr.setMeta(cursors,[]));
                status.textContent = editor.t('Sync paused. Compare the latest revision in Collaboration.');
                return;
            }
            const diff = difference(local,merged);
            if (diff) {
                const tr = editor.state.tr.replace(diff.from,diff.to,merged.slice(diff.from,diff.end));
                if (!tr.doc.eq(merged)) throw Error('Compare revisions before continuing.');
                editor.view.dispatch(tr.setMeta('addToHistory',false));
            }
            reset(remote,result.version);
        }
        const doc = editor.state.doc;
        const edited = !base.eq(doc);
        const visible = people.filter(p=>Number(p.version)===version && !edited)
            .map(p=>({...p,author:config.authorAttribution === false ? editor.t('Contributor') : p.author}));
        if (visible.length || cursors.getState(editor.state).find().length) {
            editor.view.dispatch(editor.state.tr.setMeta(cursors,visible));
        }
        if (permissions.save && edited) {
            const saving = generation;
            const saved = await request({action:'save',version,content:editor.isEmpty ? '' : editor.getHTML()});
            if (!editor.isDestroyed && generation === saving) reset(doc,saved.version);
        }
    }
    async function run() {
        running = true;
        try { await tick(); }
        catch (error) { status.textContent = editor.t(error.message); }
        running = false;
        if (!editor.isDestroyed) timer = setTimeout(run, queued ? 0 : config.live * 1000);
        queued = false;
    }
    for (const name of ['online','offline']) window.addEventListener(name,wake);
    let debounce;
    if (config.socket) editor.on('update',()=>{
        clearTimeout(debounce);
        debounce = setTimeout(wake,400);
    });
    wake();
    editor.on('destroy',()=>{
        clearTimeout(timer);
        clearTimeout(debounce);
        for (const name of ['online','offline']) window.removeEventListener(name,wake);
        socket?.close();
    });
    return reset;
}
