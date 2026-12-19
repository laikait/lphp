import {library as imageLibrary,images as requestImages} from './providers.js';
import { Crop, SlidersHorizontal } from 'lucide';
import { panel, button, element, report, orderList } from './controls.js';
import { linkBlock, block } from './blocks.js';

async function upload(input, endpoint, file, image) {
    const data = new FormData();

    data.set(image ? 'image' : 'attachment',file);
    if (image) {
        data.set('optimize','webp');
        return requestImages(input,data);
    }
    data.set('_token',input.form?.elements.namedItem('_token')?.value || input.dataset.csrf || '');
    const response = await fetch(endpoint,{method:'POST',body:data,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
    const result = await response.json().catch(()=>({}));
    if (!response.ok || !result.name) throw Error(result.message || 'Upload failed. Check the file size and permissions.');
    return result;
}

export function uploadFile(editor,input,endpoint) {
    panel(editor, 'Attach media or a document',
        '<label>File<input type="file" name="file" required accept=".pdf,.txt,.docx,.mp3,.wav,.ogg,.webm,.mp4"></label><small>MP3, WAV, OGG, MP4, WebM, PDF, TXT or DOCX. Up to 10 MB, subject to server limits.</small>',
        'Upload and insert', async ({file}) => {
            const data = await upload(input,endpoint,file,false);
            const type = data.type.split('/')[0];
            const href = endpoint + (endpoint.includes('?') ? '&' : '?') + 'file=' + encodeURIComponent(data.name);
            editor.chain().focus().insertContent(linkBlock(['video','audio'].includes(type) ? type : 'attachment',href,data.title)).run();
        });
}

export function gallery(editor, input, kind) {
    const { $from, node } = editor.state.selection;
    let current = node?.attrs.kind === kind ? node : null;
    let pos = $from.pos;
    for (let d = $from.depth; d > 0; d--) {
        if ($from.node(d).attrs.kind === kind) {
            current = $from.node(d);
            pos = $from.before(d);
            break;
        }
    }
    const picked = current ? current.content.content.filter(n => n.type.name === 'image').map(n => n.attrs) : [];
    const names = { gallery:'Image gallery', slider:'Image slider', comparison:'Before and after' };
    const ui = panel(editor, names[kind],
        '<small>Drag selected images to change their order.</small><div class="le-selection"></div>' +
        '<div class="le-gallery-grid"></div>', current ? 'Update' : 'Insert', () => {
            if (!picked.length) throw Error('Choose at least one image.');
            if (kind === 'comparison' && picked.length !== 2) throw Error('Select exactly two images, before then after.');
            const content = block(kind, ...picked.map(attrs => ({type:'image', attrs})));
            const chain = editor.chain().focus();
            if (current) chain.insertContentAt({from:pos,to:pos + current.nodeSize}, content).run();
            else chain.insertContent(content).run();
        });
    const grid = ui.get('.le-gallery-grid');
    function refresh() {
        render();
        for (const tile of grid.children) {
            tile.setAttribute('aria-pressed', String(picked.some(item => item.src === tile.dataset.src)));
        }
        ui.notice.textContent = picked.length + ' ' + editor.t('selected');
    }
    function remove(item) {
        picked.splice(picked.indexOf(item), 1);
        refresh();
    }
    const render = orderList(editor,ui.get('.le-selection'), picked, item => item.title || item.alt || item.src.split('/').pop(), remove);
    requestImages(input).then(({images})=>{
        if (!images?.length) ui.notice.textContent = editor.t('Upload images with the Image button first.');
        for (const item of images || []) {
            const tile = button(item.title || item.original,null,()=>{
                const old = picked.find(entry => entry.src === item.src);
                if (old) return remove(old);
                picked.push(item);
                refresh();
            });
            tile.dataset.src = item.src;
            const image = new Image();
            image.src = item.thumbnail || item.src;
            image.alt = item.alt;
            image.draggable = false;
            tile.replaceChildren(image);
            grid.append(tile);
        }
        if (images?.length) refresh();
    }).catch(()=>{ui.notice.textContent=editor.t('Unable to load the library.');});
}

function resizeHandle(editor,surface,area) {
    const handle = element('button','le-resize','↘');
    handle.type = 'button';
    handle.title = editor.t('Drag to resize image');
    handle.hidden = true;
    area.append(handle);
    let active;
    function place() {
        if (active) return;
        const pic = surface.querySelector('img.ProseMirror-selectednode,figure.ProseMirror-selectednode img');
        handle.hidden = !pic;
        if (!pic) return;
        const rect = pic.getBoundingClientRect(), box = area.getBoundingClientRect();
        handle.style.left = rect.right-box.left+area.scrollLeft-16+'px';
        handle.style.top = rect.bottom-box.top+area.scrollTop-16+'px';
    }
    const observe = new ResizeObserver(place);
    observe.observe(surface);
    const refresh = () => requestAnimationFrame(place);
    editor.on('transaction',refresh);
    surface.addEventListener('load',refresh,true);
    editor.on('destroy',()=>observe.disconnect());
    handle.onpointerdown = event => {
        event.preventDefault();
        const pic = surface.querySelector('img.ProseMirror-selectednode,figure.ProseMirror-selectednode img');
        if (!pic) return;
        const attrs = editor.getAttributes('image');
        const target = attrs.wrap ? pic.closest('figure') : pic;
        const parent = target.closest('figure')?.parentElement || target.parentElement;
        const css = getComputedStyle(parent);
        const width = parent.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight);
        active = {target, width, start:event.clientX, initial:pic.clientWidth, previous:target.style.width,
            factor:attrs.placement === 'right' ? -1 : attrs.placement === 'center' ? 2 : 1, max:attrs.wrap ? 89 : 100};
        handle.setPointerCapture(event.pointerId);
    };
    handle.onpointermove = event => {
        if (!active) return;
        const {target,width,start,initial,factor,max} = active;
        const size = Math.max(10,Math.min(max,Math.round((initial + (event.clientX-start)*factor)*100/width)));
        target.style.width = size + '%';
        active.size = size + '%';
    };
    handle.onpointercancel = handle.onpointerup = event => {
        if (!active) return;
        const {target,previous,size} = active;
        target.style.width = previous;
        active = null;
        if (event.type === 'pointerup' && size) editor.chain().focus().updateAttributes('image',{size}).run();
        refresh();
    };
}

export function imageFeatures(editor, input, surface, area, bar, isLink) {
    resizeHandle(editor,surface,area);
    bar.append(button('Appearance', SlidersHorizontal, () => {
        const attrs = editor.getAttributes('image');
        const ui = panel(editor, 'Image appearance',
            '<label>Frame<select name="frame"><option value="">Plain</option><option value="border">Border</option><option value="rounded">Rounded</option><option value="shadow">Shadow</option><option value="card">Rounded with shadow</option></select></label>' +
            '<label>Link<input name="href" placeholder="https:// or /page"></label><label><input name="blank" type="checkbox"> Open in new tab</label>',
            'Apply',({frame,href,blank})=>{
                if (href && !isLink(href)) throw Error('Use an HTTP, HTTPS or site path.');
                editor.chain().focus().updateAttributes('image',{frame,href,blank:!!blank}).run();
            });
        ui.get('select').value = attrs.frame || '';
        ui.get('[name=href]').value = attrs.href || '';
        ui.get('[name=blank]').checked = !!attrs.blank;
    }));
    if (!imageLibrary(input)) return;
    bar.append(button('Crop & rotate', Crop, async () => {
        const attrs = editor.getAttributes('image');
        const source = new Image();
        if (new URL(attrs.src,location.href).origin !== location.origin) return;
        source.src = attrs.src;
        try { await source.decode(); } catch { return report(editor,Error('Cannot open this image.')); }
        if (editor.getAttributes('image').src !== source.src && editor.getAttributes('image').src !== attrs.src) return;
        let rotation = 0, x = 1, y = 1;
        const ui = panel(editor, 'Edit a copy',
            '<canvas></canvas><label>Crop width<input type="range" min="10" max="100" value="100" name="w"></label>' +
            '<label>Crop height<input type="range" min="10" max="100" value="100" name="h"></label>' +
            '<label>Horizontal position<input type="range" name="x"></label><label>Vertical position<input type="range" name="y"></label>' +
            '<label>Filter<select name="filter"><option value="none">Original</option><option value="gray">Monochrome</option><option value="sepia">Sepia</option></select></label>' +
            '<label>Brightness<input type="range" max="200" value="100" name="brightness"></label>' +
            '<label>Contrast<input type="range" max="200" value="100" name="contrast"></label>' +
            '<label>Saturation<input type="range" max="200" value="100" name="saturation"></label>' +
            '<label>Watermark text<input name="watermark" maxlength="100" placeholder="Optional"></label>' +
            '<label>Watermark opacity<input type="range" name="opacity" value="75"></label>',
            'Save a copy', async ()=>{
                draw(2560);
                const blob = await new Promise(resolve=>canvas.toBlob(resolve,'image/webp',.86));
                if (!blob || blob.size > 2097152) throw Error('The cropped image exceeds 2 MB. Crop a smaller area.');
                const file = new File([blob],blob.type === 'image/webp' ? 'Edited.webp' : 'Edited.png',{type:blob.type});
                const result = await upload(input,imageLibrary(input),file,true);
                editor.chain().focus().updateAttributes('image',{src:result.src}).run();
            });
        const canvas = ui.get('canvas');
        function draw(limit) {
            const data = Object.fromEntries(new FormData(ui.form));
            const w = source.naturalWidth*data.w/100, h = source.naturalHeight*data.h/100;
            const scale = Math.min(1,limit/Math.max(w,h));
            canvas.width = Math.max(1,Math.round((rotation%2 ? h : w)*scale));
            canvas.height = Math.max(1,Math.round((rotation%2 ? w : h)*scale));
            const ctx = canvas.getContext('2d');
            ctx.translate(canvas.width/2,canvas.height/2);
            ctx.rotate(rotation*Math.PI/2);
            ctx.scale(scale*x,scale*y);
            ctx.drawImage(source,(source.naturalWidth-w)*data.x/100,(source.naturalHeight-h)*data.y/100,w,h,-w/2,-h/2,w,h);
            if (data.filter !== 'none' || [data.brightness,data.contrast,data.saturation].some(v=>v !== '100')) {
                const pixels = ctx.getImageData(0,0,canvas.width,canvas.height), rgb = pixels.data;
                const saturation = data.filter === 'none' ? data.saturation/100 : 0;
                const gain = data.brightness * data.contrast / 10000, offset = 128*(1-data.contrast/100);
                for (let i=0;i<rgb.length;i+=4) {
                    const gray = rgb[i]*.299 + rgb[i+1]*.587 + rgb[i+2]*.114;
                    for (let c=0;c<3;c++) {
                        const tone = data.filter === 'sepia' ? 1.18 - .19*c : 1;
                        rgb[i+c] = (gray + (rgb[i+c]-gray)*saturation)*tone*gain + offset;
                    }
                }
                ctx.putImageData(pixels,0,0);
            }
            if (data.watermark.trim()) {
                ctx.resetTransform();
                const gap = canvas.width * .035;
                ctx.textAlign = 'right';
                ctx.font = 'bold ' + Math.max(1, Math.min(canvas.width * .05, canvas.height * .1)) + 'px sans-serif';
                ctx.globalAlpha = Number(data.opacity) / 100;
                ctx.shadowColor = '#000';
                ctx.shadowBlur = Math.max(1, gap / 6);
                ctx.fillStyle = '#fff';
                ctx.fillText(data.watermark, canvas.width - gap, canvas.height * .93, canvas.width - 2 * gap);
            }
        }
        ui.form.oninput = () => draw(600);
        ui.body.append(button(editor.t('Rotate 90°'),null,()=>{rotation++; draw(600);}),button(editor.t('Flip horizontal'),null,()=>{x*=-1;draw(600);}),button(editor.t('Flip vertical'),null,()=>{y*=-1;draw(600);}));
        draw(600);
    }));
}

export async function pasteImage(editor,input,file) {
    const at = editor.state.selection.from;
    const result = await upload(input,imageLibrary(input),file,true);
    if (!editor.isDestroyed) editor.chain().focus().insertContentAt(Math.min(at,editor.state.doc.content.size),{type:'image',attrs:{src:result.src,title:result.title,alt:''}}).run();
}
