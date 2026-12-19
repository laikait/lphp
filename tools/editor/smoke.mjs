export async function check(labels) {
    const { mountEditor } = await import('/js/laika-editor.js');
    function assert(value, description) {
        if (!value) throw Error(description);
    }
    function mount(name, config, content) {
        const input = document.createElement('textarea');
        input.name = name;
        input.dataset.editor = JSON.stringify(config);
        input.value = content;
        document.forms[0].append(input);
        mountEditor(input);
        return input.closest('.laika-editor');
    }
    const command = (root, name) => root.querySelector('[data-le-command="' + name + '"]');
    const tools = root => [...root.querySelectorAll('[data-le-tool]')].map(el => el.dataset.leTool);
    const custom = mount('custom', { toolbar: ['image','|','bold','size','heading','find'], locale: 'bn-BD', labels }, '<p>Write</p>');
    assert(tools(custom).join() === 'image,bold,size,heading,find', 'custom toolbar order: ' + tools(custom));
    assert(command(custom,'Bold').title === labels.Bold, 'translated button');
    command(custom,'Preview').click();
    assert(custom.querySelector('.le-preview p').textContent === 'Write', 'preserve article');
    command(custom,'Write').click();
    assert(command(custom,'Write').getAttribute('aria-pressed') === 'true', 'translated mode');
    command(custom,'All commands').click();
    const search = document.querySelector('dialog[open] input');
    search.value = labels.Table;
    search.dispatchEvent(new Event('input'));
    document.querySelector('dialog[open] .le-command-list button').click();
    const table = document.querySelector('dialog[open]');
    assert(table?.textContent.includes(labels['Insert table']), 'hidden table command');
    table.close();
    const option = custom.querySelector('.le-table-menu option[value="addRowBefore"]');
    assert(option.textContent.includes(labels['Insert row above']), 'translated table menu');
    command(custom,'Image').click();
    const image = document.querySelector('dialog[open]');
    assert(image.querySelector('h3').textContent === labels['Insert image'], 'localized image picker');
    image.close();
    command(custom,'Find and replace').click();
    const find = document.querySelector('dialog[open]');
    const query = find.querySelector('[name=query]');
    query.value = 'Write';
    query.dispatchEvent(new Event('input'));
    assert(find.querySelector('output').textContent === '1 '+labels.matches, 'localized search count');
    find.close();
    const events = [];
    let api;
    const form = document.forms[0];
    for (const name of ['seo_title','seo_description']) {
        const field = document.createElement('input');
        field.type = 'hidden';
        field.name = name;
        form.append(field);
    }
    form.addEventListener('laika:editor:configure',({detail})=>{
        detail.blocks.Signature = '<p>Best regards</p>';
        detail.commands.push({label:'Author',action:({insert})=>insert('<p>Writer</p>')});
        detail.shortcuts['Mod-Shift-k'] = ({insert})=>insert('<p>Shortcut</p>');
    },{once:true});
    for (const key of ['ready','change','destroy']) form.addEventListener('laika:editor:'+key,event=>{
        if (event.target.name === 'extended') {
            events.push(key);
            api = event.detail.editor;
        }
    });
    const extra = mount('extended',{toolbar:['bold'],theme:'news',seo:['seo_title','seo_description']},'<p>Hello</p>');
    assert(extra.dataset.editorTheme === 'news','theme');
    command(extra,'Author').click();
    api.view.dom.dispatchEvent(new KeyboardEvent('keydown',{key:'k',ctrlKey:true,shiftKey:true,bubbles:true,cancelable:true}));
    function choose(label) {
        command(extra,'All commands').click();
        const item = [...document.querySelectorAll('dialog[open] .le-command-list button')].find(node=>node.textContent === label);
        assert(item,'command '+label);
        item.click();
    }
    choose('Signature');
    assert(['Writer','Shortcut','Best regards'].every(word=>api.getText().includes(word)), 'custom actions');
    choose('SEO preview');
    const title = document.querySelector('dialog[open] input');
    title.value = 'Search headline';
    title.dispatchEvent(new Event('input'));
    assert(new FormData(form).get('seo_title') === title.value,'SEO submission');
    title.closest('dialog').close();
    api.destroy();
    assert(events[0] === 'ready' && events.includes('change') && events.at(-1)==='destroy','lifecycle');
    extra.remove();
    const basic = mount('simple', { toolbar:'basic' }, '<p>Test</p>');
    assert(command(basic,'Bold').title === 'Bold' && !tools(basic).includes('table'), 'basic preset');
    const html = Array.from({length:1000}, (_, i) => '<p>Section ' + i + ' with a short paragraph of article text.</p>').join('');
    const original = window.fetch;
    let version = 1, shared = '<p>Tea</p>', saves = 0;
    window.fetch = async (url,{body})=>{
        const action = body?.get('action');
        const permissions = {save:true};
        if (action === 'save') {
            assert(Number(body.get('version'))===version,'stale live save');
            shared = body.get('content');
            saves++;
            version++;
        }
        return Response.json({version,permissions,content:shared,people:[{author:'Alice',version,anchor_pos:1}],latest:'rev'});
    };
    let session;
    form.addEventListener('laika:editor:ready',event=>session=event.detail.editor,{once:true});
    const live = mount('live',{live:0.05,collaboration:'/collaboration',document:'doc',comments:false},shared);
    async function until(test, label) {
        for (let i=0;i<100;i++) {
            if (test()) return;
            await new Promise(resolve=>setTimeout(resolve,30));
        }
        throw Error(label+' '+live.querySelector('.le-live')?.textContent);
    }
    await until(()=>live.querySelector('.le-cursor'),'presence');
    session.commands.setContent('<p>Green tea</p>');
    await until(()=>saves===1,'live save');
    shared = '<p>Tea garden</p>';
    version++;
    await until(()=>session.getText()==='Tea garden','live receive');
    session.commands.setContent('<p>New name</p>');
    shared = '<p>Other name</p>';
    version++;
    await until(()=>live.querySelector('.le-live').textContent.includes('paused'),'conflict');
    assert(saves===1 && session.getText()==='New name','preserve conflict');
    session.destroy();
    live.remove();
    const deleted = [];
    const images = ['first.png','second.png'].map(name=>({name,src:'/images/'+name,thumbnail:'/thumb/'+name,
        original:name,title:name,alt:'',caption:'',folder:'',usage:3,size:512}));
    window.fetch = async (url,{body})=>{
        if (!body) return Response.json({images,quality:74,formats:['png'],limit:1024});
        deleted.push(body.get('name'));
        return Response.json({deleted:body.get('name')});
    };
    const source = basic.querySelector('textarea');
    source.dataset.imageLibrary = '/media';
    command(basic,'Image').click();
    const picker = document.querySelector('dialog[open].le-media');
    await until(()=>picker.querySelector('.le-grid img'),'gallery');
    const thumbnail = picker.querySelector('.le-grid img');
    assert(thumbnail.getAttribute('src')==='/thumb/first.png','thumbnail');
    thumbnail.closest('button').click();
    assert(!picker.querySelector('.le-replace').hidden && picker.querySelector('aside small').textContent.includes('3 tracked'), 'replacement and usage');
    picker.querySelector('.le-folders button').click();
    picker.querySelector('.le-move button').click();
    const remove = picker.querySelector('.le-bulk-delete');
    remove.click();
    document.querySelector('dialog[open].le-delete button[value=cancel]').click();
    await until(()=>!document.querySelector('.le-delete'),'cancel');
    assert(!deleted.length,'cancel bulk deletion');
    remove.click();
    document.querySelector('dialog[open].le-delete button[value=delete]').click();
    await until(()=>deleted.length===2,'delete batch');
    assert(deleted.join() === 'first.png,second.png','bulk deletion');
    picker.close();
    window.fetch = original;
    let largeEditor;
    form.addEventListener('laika:editor:ready',event=>largeEditor=event.detail.editor,{once:true});
    const start = performance.now();
    const full = mount('large', {}, html);
    const ready = performance.now();
    assert(tools(full).length === 32, 'full controls: ' + tools(full));
    const body = full.querySelector('[contenteditable=true]');
    body.focus();
    getSelection().collapse(body.firstChild.firstChild, 0);
    await new Promise(resolve=>requestAnimationFrame(resolve));
    const sourceHTML = full.querySelector('textarea');
    const inputSynced = new Promise(resolve=>sourceHTML.addEventListener('input',()=>resolve(performance.now()),{once:true}));
    const typing = performance.now();
    document.execCommand('insertText', false, 'New ');
    const synced = await inputSynced;
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    const edited = performance.now();
    assert(full.querySelector('textarea').value.includes('New Section 0'), 'sync edit');
    assert(sourceHTML.value===largeEditor.getHTML(),'large article serialization');
    largeEditor.chain().setTextSelection({from:1,to:4}).toggleBold().run();
    assert(sourceHTML.value.includes('<strong>New</strong>') && sourceHTML.value===largeEditor.getHTML(),'formatted block serialization');
    const switching = performance.now();
    command(full,'HTML').click();
    command(full,'Write').click();
    command(full,'Preview').click();
    const preview = full.querySelector('.le-preview');
    assert(preview.querySelectorAll('p').length === 1000 && preview.textContent.includes('Section 999'), 'long article');
    const finished = performance.now();
    full.style.width = '360px';
    assert(full.scrollWidth <= full.clientWidth + 1,'mobile overflow '+full.scrollWidth+' viewport '+window.innerWidth+' '+[...full.querySelectorAll('*')].filter(el=>el.scrollWidth>380).slice(0,6).map(el=>[el.tagName,el.className,el.clientWidth,el.scrollWidth]).join(';'));
    assert([...full.querySelectorAll('button')].every(el=>el.textContent.trim() || el.getAttribute('aria-label')), 'button names');
    return { mountMs: Math.round(ready-start), editMs: Math.round(synced-typing), editThroughPaintMs: Math.round(edited-typing), modesMs: Math.round(finished-switching) };
}
