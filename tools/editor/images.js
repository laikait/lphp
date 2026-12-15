import Image from '@tiptap/extension-image';
import { closeHistory } from '@tiptap/pm/history';

export function detachImage(editor) {
    const { state, view } = editor;
    if (state.selection.node?.type.name !== 'image') return;
    view.dispatch(closeHistory(state.tr).deleteSelection().scrollIntoView());
    editor.commands.focus();
}

// Keep a caption and its image together during selection, replacement and undo.
export const ArticleImage = Image.extend({
    addInputRules: () => [],
    addAttributes() {
        const attributes = {};
        for (const key of ['src', 'alt', 'title']) {
            attributes[key] = {
                default: key === 'alt' ? '' : null,
                parseHTML: el => (el.querySelector('img') || el).getAttribute(key)
            };
        }
        attributes.frame = {
            default: '', parseHTML: el => (el.querySelector('img') || el).dataset.frame || '',
            renderHTML: attrs => attrs.frame ? { 'data-frame': attrs.frame } : {}
        };
        attributes.href = { default: '', rendered:false, parseHTML: el=>el.querySelector('a')?.getAttribute('href') || '' };
        attributes.blank = { default: false, rendered:false, parseHTML: el=>el.querySelector('a')?.target === '_blank' };
        attributes.caption = {
            default: '', rendered: false,
            parseHTML: el => el.querySelector('figcaption')?.textContent || ''
        };
        attributes.placement = {
            default: 'left', rendered: false,
            parseHTML: el => el.style.cssFloat || (['center', 'right'].includes(el.style.textAlign) ? el.style.textAlign : 'left')
        };
        attributes.wrap = {
            default: false, rendered: false,
            parseHTML: el => ['left', 'right'].includes(el.style.cssFloat)
        };
        attributes.size = {
            default: '', rendered: false,
            parseHTML: el => el.style.cssFloat ? el.style.width : (el.querySelector('img') || el).style.width
        };
        return attributes;
    },
    parseHTML() {
        return [
            { tag: 'figure', getAttrs: el => el.querySelector('img[src]') ? {} : false },
            { tag: 'img[src]' }
        ];
    },
    renderHTML({ node, HTMLAttributes }) {
        const { size, placement, caption, wrap } = node.attrs;
        const width = wrap ? '100%' : size;
        const img = ['img', width ? { ...HTMLAttributes, style: 'width: ' + width } : HTMLAttributes];
        const { href, blank } = node.attrs;
        const item = href ? ['a', blank ? {href,target:'_blank',rel:'noopener'} : {href}, img] : img;
        if (!href && !wrap && !caption && placement === 'left') return img;
        let style = placement === 'left' ? '' : 'text-align: ' + placement;
        if (wrap) {
            const margin = placement === 'left' ? '0 1rem 1rem 0' : '0 0 1rem 1rem';
            style = 'float: ' + placement + '; width: ' + size + '; margin: ' + margin;
        }
        const figure = ['figure', style ? { style } : {}, item];
        if (caption) figure.push(['figcaption', caption]);
        return figure;
    }
});

function confirmMedia(editor, batch, replacing = false) {
    const item = batch[0];
    const modal = document.createElement('dialog');
    modal.className = 'le-dialog le-delete';
    modal.setAttribute('aria-labelledby', 'le-delete-heading');
    modal.setAttribute('aria-describedby', 'le-delete-file le-delete-warning');
    modal.innerHTML = [
        '<h3 id="le-delete-heading">Delete image permanently?</h3>',
        '<div id="le-delete-file"><img alt=""><div><strong></strong><small></small></div></div>',
        '<p id="le-delete-warning">This deletes the file from the uploads folder and removes it from this editor. Other articles using it will show a broken image. This cannot be undone.</p>',
        '<form method="dialog"><button value="cancel" autofocus>Cancel</button>',
        '<button value="delete">Delete permanently</button></form>'
    ].join('');
    if (replacing) {
        modal.querySelector('h3').textContent = 'Replace image?';
        modal.querySelector('p').textContent = 'Every article using this file will display the new image. This cannot be undone.';
        modal.querySelector('[value=delete]').textContent = 'Replace image';
    } else if (batch.length > 1) modal.querySelector('h3').textContent = 'Delete selected images permanently?';
    modal.querySelector('img').src = item.src;
    editor.localize(modal);
    modal.querySelector('strong').textContent = batch.length > 1 ? batch.length + ' ' + editor.t('images') : item.title || item.original;
    modal.querySelector('small').textContent = batch.map(entry=>entry.name).join(', ');
    document.body.append(modal);
    return new Promise(resolve => {
        modal.onclose = () => {
            modal.remove();
            resolve(modal.returnValue === 'delete');
        };
        modal.showModal();
    });
}

export function imageDialog(editor, input, isImage) {
    const endpoint = input.dataset.imageLibrary;
    const current = editor.state.selection.node?.type.name === 'image' ? editor.getAttributes('image') : null;
    const dialog = document.createElement('dialog');
    dialog.className = 'le-dialog le-media';
    dialog.setAttribute('aria-label', 'Insert or edit image');
    dialog.innerHTML = [
        '<header><h3>Insert image</h3><button type="button" aria-label="Close">×</button></header>',
        '<nav aria-label="Image source"><button type="button">Media library</button><button type="button">Upload files</button><button type="button">Site path</button></nav>',
        '<div class="le-browser"><div class="le-panels">',
        '<div class="le-library"><input type="search" placeholder="Search images…" aria-label="Search images">',
        '<div class="le-folders"><select aria-label="Filter by folder"></select><button type="button">Organize</button></div>',
        '<div class="le-move" hidden><input maxlength="60" placeholder="New or existing folder" aria-label="Destination folder">',
        '<button type="button">Select all</button><button type="button" class="le-bulk-delete">Delete selected</button><button type="button">Move</button></div>',
        '<div class="le-grid"></div></div>',
        '<div class="le-upload" hidden><strong>Drop images here</strong>',
        '<label>Choose files<input type="file" multiple accept="image/jpeg,image/png,image/webp"></label>',
        '<small>JPEG, PNG or WebP · 2 MB each · up to 12 megapixels</small>',
        '<label class="le-optimize"><input type="checkbox" checked> Optimize as WebP</label>',
        '<div class="le-quality">Quality <input aria-label="WebP quality" type="range" min="1" max="100" value="85"><output>85</output></div>',
        '<small>Uploads are saved immediately and are publicly accessible.</small></div>',
        '<div class="le-path" hidden><label>Image path on this site<input placeholder="/uploads/images/photo.png"></label></div>',
        '</div><aside><h4>Image details</h4><img alt="" hidden><small></small>',
        '<label>Title<input name="title" maxlength="500"></label>',
        '<label>Alt text<textarea name="alt" rows="2" maxlength="500"></textarea></label>',
        '<small>Describe the image, or leave blank for decorative images.</small>',
        '<label>Caption<textarea name="caption" rows="2" maxlength="500"></textarea></label>',
        '<button type="button" class="le-replace" hidden>Replace image</button><button type="button" class="le-remove-image" hidden></button>',
        '</aside></div><footer><span role="status"></span><button type="button">Cancel</button>',
        '<button type="button" class="le-apply">Insert image</button></footer>'
    ].join('');
    const get = selector => dialog.querySelector(selector);
    const tabs = [...dialog.querySelectorAll('nav button')];
    const panels = [...dialog.querySelectorAll('.le-panels > div')];
    const search = get('input[type=search]');
    const grid = get('.le-grid');
    const folders = get('.le-folders select'), organize = get('.le-folders button');
    const move = get('.le-move'), destination = get('.le-move input');
    const marked = new Set();
    const quality = get('.le-quality input');
    quality.oninput = () => { get('.le-quality output').value = quality.value; };
    get('.le-optimize input').onchange = event => { get('.le-quality').hidden = !event.target.checked; };
    function stopOrganizing() {
        marked.clear();
        move.hidden = true;
        organize.textContent = editor.t('Organize');
    }
    organize.onclick = () => {
        if (move.hidden) {
            move.hidden = false;
            organize.textContent = editor.t('Done');
            select(null);
        } else stopOrganizing();
        render();
    };
    folders.onchange = () => { select(null); render(); };
    get('.le-move button').onclick = () => {
        const tiles = [...grid.querySelectorAll('button')];
        const clear = tiles.every(tile => marked.has(tile.dataset.name));
        for (const tile of tiles) clear ? marked.delete(tile.dataset.name) : marked.add(tile.dataset.name);
        render();
    };
    get('.le-move button:last-child').onclick = () => run(async () => {
        const folder = destination.value.trim();
        if (!marked.size) throw Error('Select images to move.');
        const batch = items.filter(item => marked.has(item.name));
        try {
            for (const [index, item] of batch.entries()) {
                status.textContent = 'Moving ' + (index + 1) + ' of ' + batch.length + '…';
                const data = new FormData();
                data.set('name', item.name);
                data.set('action', 'move');
                data.set('folder', folder);
                Object.assign(item, await request(data));
                marked.delete(item.name);
            }
        } finally {
            render();
        }
        stopOrganizing();
        destination.value = '';
        folders.value = folder ? 'folder:' + folder : '-unfiled-';
        render();
        status.textContent = 'Moved ' + batch.length + ' to ' + (folder || editor.t('Unfiled')) + '.';
    });
    const upload = get('.le-upload');
    const file = get('input[type=file]');
    const path = get('.le-path input');
    const preview = get('aside img');
    const fields = [...dialog.querySelectorAll('aside [name]')];
    const status = get('[role=status]');
    const apply = get('.le-apply');
    const remove = get('.le-remove-image');
    const controller = new AbortController();
    let items = [], selected = null, busy = false;
    if (current) get('h3').textContent = apply.textContent = 'Update image';
    remove.textContent = 'Remove image';
    remove.title = 'Permanently delete the selected file and its details';
    let deleting = false, limit = 2097152;
    const replace = get('.le-replace');
    const replacement = file.cloneNode();
    replacement.multiple = false;
    replace.onclick = () => replacement.click();
    replacement.onchange = async () => {
        const item = selected, image = replacement.files[0];
        replacement.value = '';
        if (!item || !image || !await confirmMedia(editor,[item],true) || !dialog.open) return;
        run(async()=>{
            const data = new FormData();
            data.set('image',image);
            data.set('name',item.name);
            data.set('action','replace');
            data.set('quality',quality.value);
            Object.assign(item,await request(data));
            item.thumbnail = (item.thumbnail || item.src) + '?v=' + Date.now();
            select(item);
            render();
            preview.src = item.src + '?v=' + Date.now();
            status.textContent = editor.t('Image replaced.');
        });
    };
    remove.onclick = () => deleteImages(selected ? [selected] : []);
    get('.le-bulk-delete').onclick = () => deleteImages(items.filter(item=>marked.has(item.name)));
    async function deleteImages(batch) {
        if (busy || !batch.length || panels[0].hidden || !await confirmMedia(editor,batch) || !dialog.open) return;
        run(async () => {
            deleting = true;
            let close = false;
            try {
                for (const item of batch) {
                    status.textContent = editor.t('Deleting image…');
                    const data = new FormData();
                    data.set('action', 'delete');
                    data.set('name', item.name);
                    const result = await request(data);
                    if (result.deleted !== item.name) throw Error('The server did not confirm deletion.');
                    items = items.filter(image => image.name !== item.name);
                    marked.delete(item.name);
                    if (!editor.isDestroyed) {
                        const {state,view} = editor;
                        const tr = state.tr.setMeta('addToHistory',false);
                        state.doc.descendants((node,pos)=>{
                            if (node.type.name === 'image' && node.attrs.src === item.src) {
                                tr.delete(tr.mapping.map(pos),tr.mapping.map(pos + node.nodeSize));
                            }
                        });
                        if (tr.docChanged) view.dispatch(tr);
                    }
                    if (path.value === item.src) path.value = '';
                    if (current?.src === item.src) close = true;
                }
            } finally {
                deleting = false;
                select(null);
                render();
            }
            if (close) dialog.close();
            status.textContent = editor.t('Image deleted.');
        });
    }
    dialog.oncancel = event => { if (deleting) event.preventDefault(); };
    get('header button').onclick = get('footer button').onclick = () => { if (!deleting) dialog.close(); };
    dialog.onclose = () => {
        controller.abort();
        dialog.remove();
        if (!editor.isDestroyed) editor.commands.focus();
    };
    function show(index) {
        tabs.forEach((tab, i) => {
            tab.setAttribute('aria-pressed', String(index === i));
            panels[i].hidden = index !== i;
        });
        status.textContent = '';
        if (index === 2) path.focus();
        else if (!index) search.focus();
        update();
    }
    function update() {
        const manual = !panels[2].hidden;
        const src = manual ? path.value.trim() : selected?.src;
        const valid = Boolean(src && isImage(src));
        apply.disabled = busy || !valid || !upload.hidden;
        remove.hidden = panels[0].hidden || !selected || !grid.querySelector('[aria-pressed=true]');
        replace.hidden = remove.hidden || !/\.(png|webp)$/.test(selected?.name);
        replace.disabled = remove.disabled = busy;
        for (const field of fields) field.disabled = busy || !upload.hidden || (!manual && !selected);
        preview.hidden = !valid || !upload.hidden;
        if (!preview.hidden && preview.getAttribute('src') !== src) preview.src = src;
        for (const tab of tabs) tab.disabled = busy;
        file.disabled = busy;
        path.disabled = busy;
        grid.inert = move.inert = busy;
        organize.disabled = folders.disabled = busy;
    }
    function select(item, values = item) {
        selected = item;
        for (const field of fields) field.value = values?.[field.name] || '';
        get('aside small').textContent = item ? item.original + ' · ' + Math.ceil(item.size / 1024) + ' KB · ' + (item.usage || 0) + ' ' + editor.t('tracked articles') : '';
        for (const tile of grid.children) tile.setAttribute('aria-pressed', String(tile.dataset.name === item?.name));
        update();
    }
    function render() {
        const filter = folders.value || '*';
        folders.replaceChildren(new Option(editor.t('All folders'), '*'), new Option(editor.t('Unfiled'), '-unfiled-'));
        for (const folder of [...new Set(items.map(i => i.folder).filter(Boolean))].sort()) {
            folders.add(new Option(folder, 'folder:' + folder));
        }
        folders.value = [...folders.options].some(o => o.value === filter) ? filter : '*';
        grid.replaceChildren();
        const query = search.value.trim().toLowerCase();
        for (const item of items) {
            if (folders.value !== '*' && folders.value !== (item.folder ? 'folder:' + item.folder : '-unfiled-')) continue;
            if (![item.original, item.title, item.alt, item.caption, item.name].some(value => value.toLowerCase().includes(query))) continue;
            const tile = document.createElement('button');
            tile.type = 'button';
            tile.dataset.name = item.name;
            tile.title = item.title || item.original;
            tile.setAttribute('aria-pressed', String(move.hidden ? selected?.name === item.name : marked.has(item.name)));
            const thumb = new window.Image();
            thumb.alt = tile.title;
            thumb.loading = 'lazy';
            thumb.src = item.thumbnail || item.src;
            tile.append(thumb);
            tile.onclick = () => {
                if (move.hidden) return select(item);
                if (marked.has(item.name)) marked.delete(item.name);
                else marked.add(item.name);
                tile.setAttribute('aria-pressed', String(marked.has(item.name)));
                status.textContent = marked.size + ' selected · Leave folder blank to unfile';
            };
            grid.append(tile);
        }
        const count = grid.children.length;
        if (!count) grid.textContent = items.length ? editor.t('No matching images.') : editor.t('Your library is empty. Upload an image to get started.');
        if (!panels[0].hidden) {
            remove.hidden = !move.hidden || !grid.querySelector('[aria-pressed=true]');
            apply.disabled = busy || remove.hidden;
        }
        status.textContent = !move.hidden ? marked.size + ' selected · Leave folder blank to unfile' : count + ' ' + editor.t(count === 1 ? 'image' : 'images');
    }
    async function request(data) {
        if (data) data.set('_token', input.form.elements.namedItem('_token')?.value || '');
        const response = await fetch(endpoint, {
            method: data ? 'POST' : 'GET', body: data, signal: controller.signal,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(result.message || 'Image request failed. Check access and file size.');
        return result;
    }
    async function run(task) {
        if (busy) return;
        busy = true;
        update();
        try { await task(); }
        catch (error) { status.textContent = error.message; }
        finally { busy = false; update(); }
    }
    function addFiles(files) {
        if (!files.length) return;
        run(async () => {
            const batch = [...files];
            try {
                for (const [index, image] of batch.entries()) {
                    status.textContent = 'Uploading ' + (index + 1) + ' of ' + batch.length + '…';
                    if (image.size > limit) throw new Error(editor.t('Image exceeds the upload limit.'));
                    const data = new FormData();
                    data.set('image', image);
                    if (get('.le-optimize input').checked) data.set('optimize','webp');
                    data.set('quality', quality.value);
                    const item = await request(data);
                    items.unshift(item);
                    select(item);
                }
                folders.value = '*';
                search.value = '';
                show(0);
                grid.scrollTop = 0;
            } finally {
                render();
                file.value = '';
            }
        });
    }
    file.onchange = () => addFiles(file.files);
    upload.ondragover = event => { event.preventDefault(); upload.classList.add('le-over'); };
    upload.ondragleave = () => upload.classList.remove('le-over');
    upload.ondrop = event => {
        event.preventDefault();
        upload.classList.remove('le-over');
        addFiles(event.dataTransfer.files);
    };
    search.oninput = render;
    path.oninput = update;
    for (const [i, tab] of tabs.entries()) tab.onclick = () => {
        if (i !== 0) stopOrganizing();
        if (i === 2 && panels[2].hidden) {
            path.value = selected?.src || current?.src || '';
            get('aside small').textContent = '';
        } else if (i !== 2 && !panels[2].hidden) {
            select(selected, selected?.src === current?.src ? current : selected);
        }
        show(i);
        if (!i) render();
    };
    apply.onclick = () => run(async () => {
        const attrs = { src: panels[2].hidden ? selected.src : path.value.trim() };
        for (const field of fields) attrs[field.name] = field.value.trim();
        if (panels[2].hidden && fields.some(field => selected[field.name] !== attrs[field.name])) {
            status.textContent = editor.t('Saving image details…');
            const data = new FormData();
            data.set('name', selected.name);
            for (const field of fields) data.set(field.name, attrs[field.name]);
            await request(data);
        }
        if (!attrs.title) attrs.title = null;
        if (editor.isDestroyed) return dialog.close();
        const chain = editor.chain();
        if (current) chain.updateAttributes('image', attrs).run();
        else chain.setImage(attrs).run();
        dialog.close();
    });
    document.body.append(dialog);
    editor.localize(dialog);
    dialog.showModal();
    path.value = current?.src || '';
    if (!endpoint) {
        get('nav').hidden = true;
        show(2);
        select(null, current);
        return;
    }
    show(0);
    run(async () => {
        status.textContent = editor.t('Loading images…');
        const library = await request();
        items = library.images;
        limit = library.limit || limit;
        quality.value = library.quality || 85;
        quality.oninput();
        if (library.formats) {
            replacement.accept = file.accept = library.formats.map(ext=>'.'+ext).join(',');
            get('.le-upload small').textContent = library.formats.join(', ') + ' · ' + Math.ceil(limit/1024) + ' KB';
        }
        const item = items.find(i => i.src === current?.src);
        if (current && !item) show(2);
        render();
        select(item, current || item);
        if (current && !item) status.textContent = '';
        grid.querySelector('[aria-pressed=true]')?.scrollIntoView({ block: 'nearest' });
    });
}
