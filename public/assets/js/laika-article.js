// Preview and published articles share the same progressive enhancements.
export function embedSource(href) {
    let url;
    try { url = new URL(href); } catch { return null; }
    if (url.protocol !== 'https:') return null;
    const host = url.hostname.replace(/^(www|m)\./, '');
    const parts = url.pathname.split('/').filter(Boolean);
    if (host === 'youtube.com' || host === 'youtu.be') {
        const id = host === 'youtu.be' ? parts[0] : url.searchParams.get('v') || parts[1];
        if (/^[a-zA-Z0-9_-]{11}$/.test(id || '')) return 'https://www.youtube-nocookie.com/embed/' + id;
    }
    if (host === 'vimeo.com' && /^\d+$/.test(parts[0])) return 'https://player.vimeo.com/video/' + parts[0];
    if (['twitter.com', 'x.com'].includes(host) && parts[1] === 'status' && /^\d+$/.test(parts[2])) {
        return 'https://platform.twitter.com/embed/Tweet.html?id=' + parts[2];
    }
    if (host === 'instagram.com' && ['p', 'reel'].includes(parts[0]) && /^[\w-]+$/.test(parts[1] || '')) {
        return 'https://www.instagram.com/' + parts[0] + '/' + parts[1] + '/embed/';
    }
    return null;
}

export function enhanceArticle(root, {translate: t = key => key} = {}) {
    if (root.querySelector("pre code,[data-le=equation]")) import(new URL("./laika-render.js",import.meta.url).href).then(module=>module.decorate(root)).catch(()=>{});
    for (const table of root.querySelectorAll('table')) {
        if (table.querySelector('colgroup') || !table.querySelector('[colwidth]')) continue;
        const group = document.createElement('colgroup');
        for (const cell of table.rows[0]?.cells || []) {
            const widths = (cell.getAttribute('colwidth') || '').split(',');
            for (let i = 0; i < cell.colSpan; i++) {
                const col = document.createElement('col');
                if (Number(widths[i]) > 0) col.style.width = Number(widths[i]) + 'px';
                group.append(col);
            }
        }
        table.style.tableLayout = 'fixed';
        table.prepend(group);
    }
    const make = (tag, text = '') => {
        const el = document.createElement(tag);
        if (tag === 'button') el.type = 'button';
        el.textContent = text;
        return el;
    };
    const notes = [...root.querySelectorAll('sup[data-note]:not([data-ready])')];
    if (notes.length) {
        const list = make('ol');
        const section = make('section');
        section.className = 'le-references';
        section.append(make('strong', t('Notes and references')), list);
        notes.forEach((note, i) => {
            const text = note.textContent;
            const jump = make('button', '[' + (i + 1) + ']');
            jump.title = text;
            const back = make('button', '↩');
            back.setAttribute('aria-label', t('Back to note') + ' ' + (i + 1));
            const item = make('li', (note.dataset.note === 'reference' ? t('Source') + ' · ' : '') + text + ' ');
            item.append(back);
            list.append(item);
            jump.onclick = () => back.focus();
            back.onclick = () => jump.focus();
            note.dataset.ready = '1';
            note.replaceChildren(jump);
        });
        root.append(section);
    }
    for (const table of root.querySelectorAll('table[data-layout]:not([data-ready])')) {
        table.dataset.ready = '1';
        const first = table.rows[0];
        if (!first) continue;
        const hasHeader = [...first.cells].every(c => c.tagName === 'TH');
        if (hasHeader) first.classList.add('le-labels');
        for (const row of table.rows) {
            for (const cell of row.cells) {
                cell.dataset.label = (hasHeader && first.cells[cell.cellIndex]?.textContent.trim()) || t('Column') + ' ' + (cell.cellIndex+1);
            }
        }
        const wrap = make('div');
        wrap.className = 'le-responsive';
        table.before(wrap);
        wrap.append(table);
    }
    for (const img of root.querySelectorAll('img:not([data-zoom])')) {
        if (img.closest('a,button,[data-le=comparison]')) continue;
        img.dataset.zoom = '1';
        img.tabIndex = 0;
        img.setAttribute('role', 'button');
        img.setAttribute('aria-label', t('Zoom') + ' ' + (img.alt || img.title || t('image')));
        img.onkeydown = e => {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); img.click(); }
        };
        img.onclick = () => {
            const dialog = make('dialog');
            dialog.className = 'le-lightbox';
            dialog.setAttribute('aria-label', img.alt || t('Image preview'));
            const photo = make('img');
            photo.src = img.src;
            photo.alt = img.alt;
            const stage = make('div'), zoom = make('button',t('Zoom in')), close = make('button',t('Close'));
            zoom.onclick = photo.onclick = () => {
                zoom.textContent = stage.classList.toggle('le-zoomed') ? t('Fit image') : t('Zoom in');
            };
            close.onclick = () => dialog.close();
            dialog.onclose = () => dialog.remove();
            stage.append(photo);
            dialog.append(stage, zoom, close);
            document.body.append(dialog);
            dialog.showModal();
        };
    }
    for (const node of root.querySelectorAll('[data-le]')) {
        if (node.dataset.ready) continue;
        node.dataset.ready = '1';
        const kind = node.dataset.le;
        const link = node.querySelector('a[href]');
        if (kind === 'accordion') {
            const details = make('details');
            details.append(make('summary', node.firstElementChild?.textContent || t('Details')), ...[...node.children].slice(1));
            node.replaceChildren(details);
        } else if (kind === 'tabs') {
            const panels = [...node.children].filter(el => el.dataset.le === 'panel');
            const nav = make('div');
            for (const pane of panels) {
                const tab = make('button', pane.firstElementChild?.textContent || t('Tab'));
                tab.onclick = () => panels.forEach((p, i) => {
                    p.hidden = p !== pane;
                    nav.children[i].setAttribute('aria-pressed', String(p === pane));
                });
                nav.append(tab);
            }
            node.prepend(nav);
            nav.firstChild?.click();
        } else if (kind === 'contents') {
            const list = make('ol');
            for (const heading of root.querySelectorAll('h1,h2,h3,h4,h5,h6')) {
                const entry = make('li');
                const jump = make('button', heading.textContent);
                jump.onclick = () => heading.scrollIntoView({ block: 'center' });
                entry.append(jump);
                list.append(entry);
            }
            node.append(list);
        } else if (kind === 'comparison') {
            const images = [...node.querySelectorAll('img')];
            if (images.length !== 2) continue;
            const stage = make('div'), control = make('input');
            stage.className = 'le-compare';
            const copies = images.map(img => {
                const copy = make('img');
                copy.src = img.src;
                copy.alt = img.alt;
                return copy;
            });
            stage.append(...copies);
            control.type = 'range';
            control.setAttribute('aria-label',t('Before and after divider'));
            control.oninput = () => stage.style.setProperty('--split',control.value + '%');
            const labels = make('div');
            labels.append(make('span',images[0].alt || t('Before')),make('span',images[1].alt || t('After')));
            node.replaceChildren(stage, control, labels);
        } else if (kind === 'slider') {
            const rail = make('div');
            rail.append(...node.children);
            const prev = make('button', t('← Previous')), next = make('button', t('Next →'));
            prev.onclick = () => rail.scrollBy({left: -rail.clientWidth, behavior: 'smooth'});
            next.onclick = () => rail.scrollBy({left: rail.clientWidth, behavior: 'smooth'});
            node.append(rail, prev, next);
        } else if (kind === 'embed' && link) {
            const src = embedSource(link.href);
            if (!src) continue;
            const load = make('button', t('Load from') + ' ' + new URL(src).hostname);
            load.onclick = () => {
                const frame = make('iframe');
                frame.title = link.textContent;
                frame.referrerPolicy = 'no-referrer';
                frame.allowFullscreen = true;
                frame.src = src;
                load.replaceWith(frame);
            };
            node.prepend(load);
        } else if (['video', 'audio'].includes(kind) && link && link.origin === location.origin) {
            const player = make(kind);
            player.controls = true;
            player.preload = 'none';
            player.src = link.href;
            node.prepend(player);
        }
    }
}
