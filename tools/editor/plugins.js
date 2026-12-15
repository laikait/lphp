import { button, element, report } from './controls.js';

// Applications register trusted callbacks synchronously before schema construction.
export function configure(input, config, root) {
    const options = { config, input, root, extensions: [], commands: [], shortcuts: {}, blocks: {} };
    input.dispatchEvent(new CustomEvent('laika:editor:configure',{bubbles:true,detail:options}));
    if (config.theme) root.dataset.editorTheme = config.theme;
    return options;
}

export function install(options, editor, tools, clean) {
    const {input,root,commands,blocks,shortcuts} = options;
    const detail = {input,root,editor};
    const emit = name => input.dispatchEvent(new CustomEvent('laika:editor:'+name,{bubbles:true,detail}));
    const insert = html => editor.chain().focus().insertContent(clean(html)).run();
    const run = fn => {
        try { Promise.resolve(fn({...detail,insert})).catch(error=>report(editor,error)); }
        catch (error) { report(editor,error); }
    };
    const group = element('div','le-group le-plugin-tools');
    const entries = [];
    for (const {label,action,toolbar = true,slash = true} of commands) {
        if (!label || typeof action !== 'function') continue;
        if (toolbar) group.append(button(label,null,()=>run(action)));
        if (slash) entries.push(['Insert',label,()=>run(action)]);
    }
    if (group.childElementCount) tools.append(group);
    for (const [label,html] of Object.entries(blocks)) entries.push(['Blocks',label,()=>insert(html)]);
    editor.view.dom.addEventListener('keydown', event=>{
        if (event.isComposing || event.defaultPrevented) return;
        const chord = [event.ctrlKey || event.metaKey ? 'Mod' : '',event.altKey ? 'Alt' : '',
            event.shiftKey ? 'Shift' : '',event.key.toLowerCase()].filter(Boolean).join('-');
        if (!Object.hasOwn(shortcuts,chord) || typeof shortcuts[chord] !== 'function') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        run(shortcuts[chord]);
    },true);
    editor.on('update',()=>emit('change'));
    editor.on('destroy',()=>emit('destroy'));
    return {entries,blocks,ready:()=>emit('ready')};
}
