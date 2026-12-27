// Optional behaviors for server-rendered tables. Keep cell contents as text.
import { initTemporal } from './laika-temporal.js';

const node = (tag, text, props = {}) => {
    const el = document.createElement(tag);
    if (text != null) el.textContent = text;
    return Object.assign(el, props);
};
const button = (text, onclick, title = text) => node('button', text, {type:'button', onclick, title});
const paths = {
    search:'M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0Zm-2 5 6 6',
    apply:'M4 12h16m-6-6 6 6-6 6',
    columns:'M3 4h18v16H3zM9 4v16m6-16v16',
    density:'M4 5h16M4 12h16M4 19h16',
    print:'M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6z',
    download:'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5',
    expand:'M4 10V4h6m4 0h6v6m0 4v6h-6m-4 0H4v-6',
    share:'M14 4h6v6M20 4 9 15m1-10H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-5',
    filter:'M3 5h18l-7 8v6l-4 2v-8Z',
    sort:'M7 20V4m-4 4 4-4 4 4m6-4v16m-4-4 4 4 4-4',
    bookmark:'M6 3h12v18l-6-4-6 4Z',
    more:'M5 11a1 1 0 1 0 0 2 1 1 0 1 0 0-2m7 0a1 1 0 1 0 0 2 1 1 0 1 0 0-2m7 0a1 1 0 1 0 0 2 1 1 0 1 0 0-2'
};
function glyph(icon) {
    const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
    svg.setAttribute('viewBox','0 0 24 24');
    svg.setAttribute('aria-hidden','true');
    const path=document.createElementNS(svg.namespaceURI,'path');
    path.setAttribute('d',paths[icon]);
    svg.append(path);
    return svg;
}
function iconControl(control,icon,label=control.textContent.trim()) {
    control.title=label;
    control.ariaLabel=label;
    control.replaceChildren(glyph(icon));
    control.classList.add('laika-tool');
    return control;
}
function tool(icon,label,onclick) {
    return iconControl(button('',onclick),icon,label);
}

function toolbar(tools) {
    const form=tools.querySelector('[data-laika-search]');
    if (form) {
        const search=form.querySelector('input[name=search]');
        if (search) {
            const label=search.closest('label');
            search.placeholder=label.textContent.trim();
            search.ariaLabel=search.placeholder;
            label.classList.add('laika-query');
            label.replaceChildren(glyph('search'),search);
        }
        const apply=form.querySelector('button[type=submit]');
        if (apply && form.querySelector('input:not([type=hidden]),select')) iconControl(apply,'apply');
        else form.hidden=true;
    }
    const columns=tools.querySelector('[data-customize] summary');
    if (columns) iconControl(columns,'columns');
    const print=tools.querySelector('[data-print]');
    if (print) iconControl(print,'print');
    for (const link of all(tools,'a[href*="export="]')) {
        link.classList.add('laika-tool');
        link.prepend(glyph('download'));
    }
}
const input = (label, value = '', type = 'text') => node('input', null, {type, value, placeholder:label, ariaLabel:label});
const select = (label, choices, value) => {
    const el = node('select', null, {ariaLabel:label});
    for (const choice of choices) el.add(new Option(choice, choice, false, choice === value));
    return el;
};
const all = (root, selector) => [...root.querySelectorAll(selector)];
const records = root => all(root, '.laika-scroll > table > tbody > tr[data-key]');
const headers = root => all(root, 'th[data-col]');
const cell = (row, name) => [...row.cells].find(c => c.dataset.col === name);
const read = (s, fallback) => { try { return JSON.parse(s) ?? fallback; } catch { return fallback; } };

function dialog(root, title, apply, accept) {
    const box = node('dialog', null, {className:'laika-sheet',ariaLabel:title});
    const body = node('div');
    const footer = node('footer');
    const cancel = button(root.dataset.cancel || 'Cancel', () => box.close());
    footer.append(cancel, button(apply, async () => {
        if (await accept(body) !== false) box.close();
    }));
    box.append(node('h3', title), body, footer);
    root.append(box);
    box.onclose = () => box.remove();
    box.showModal();
    return body;
}

export function confirmAction(target, accept) {
    const root = target.closest('[data-laika-table]');
    dialog(root, target.dataset.confirm, target.textContent.trim() || root.dataset.confirm || 'Confirm', accept);
}

function paint(td) {
    const {visual:type, value:v, scale} = td.dataset;
    const n = +scale;
    const edit = td.querySelector('[data-inline]');
    let item;
    if (['image','link','file'].includes(type)) {
        let url;
        try { url = new URL(v, location.href); } catch { return; }
        if (!v || !['http:','https:'].includes(url.protocol)) return;
        if (type === 'image') item = node('img', null, {src:url.href, alt:'', loading:'lazy', width:Math.min(n,512)});
        else {
            item = node('a', type === 'file' ? '↓ ' + url.pathname.split('/').pop() : v, {href:url.href});
            if (type === 'file') item.download = '';
        }
    } else if (type === 'avatar') {
        item = node('span', v.trim().split(/\s+/).slice(0,2).map(part=>part[0]).join('').toUpperCase(), {title:v});
    } else if (type === 'copyable') {
        item = button(v + ' ⧉', async () => {
            try { await navigator.clipboard.writeText(v); item.textContent = v + ' ✓'; }
            catch { item.focus(); window.getSelection()?.selectAllChildren(item); }
        });
    } else if (type === 'tags') {
        item = node('div');
        for (const part of v.split(',')) item.append(node('span',part.trim()));
    } else if (type === 'color' && /^#[a-f0-9]{6}$/i.test(v)) {
        item = node('span',v);
        item.style.borderLeft = '1.6rem solid ' + v;
    } else if (type === 'boolean' || type === 'toggle') {
        const active = ['1','true','yes'].includes(v.toLowerCase());
        item = node('span',active ? '✓' : '−', {ariaLabel:String(active)});
        if (type === 'toggle') {
            item = input(td.dataset.label,'1','checkbox');
            item.checked = active;
            item.disabled = !edit;
            if (edit) {
                edit.hidden = true;
                item.onchange = () => {
                    edit.querySelector('input[name="' + td.dataset.col + '"]').value = item.checked ? '1' : '0';
                    edit.querySelector('form').requestSubmit();
                };
            }
        }
    } else if (type === 'rating') {
        const max = Math.min(20,n), rating = Math.max(0,Math.min(max,Math.round(+v)||0));
        item = node('span','★'.repeat(rating)+'☆'.repeat(max-rating),{title:v});
    } else if (type === 'progress' && Number.isFinite(+v)) {
        item = node('div');
        item.append(node('progress',v,{max:n,value:+v}), ' '+v);
    } else if (type === 'relativeTime' && Number.isFinite(Date.parse(v))) {
        const seconds = (Date.parse(v)-Date.now())/1000;
        const [unit, divisor] = [['day',86400],['hour',3600],['minute',60],['second',1]].find(([,d])=>Math.abs(seconds)>=d || d===1);
        item = node('time',new Intl.RelativeTimeFormat(document.documentElement.lang || 'en',{numeric:'auto'}).format(Math.round(seconds/divisor),unit),{title:v});
    } else if (type === 'sparkline') {
        const values = v.split(',').slice(0,200).map(Number);
        if (!values.every(Number.isFinite)) return;
        const low = Math.min(...values), span = Math.max(...values)-low || 1;
        item = node('canvas',v,{width:96,height:32,title:v});
        const ctx = item.getContext('2d');
        ctx.strokeStyle='#239a85';
        ctx.lineWidth=2;
        values.forEach((value,i)=>ctx.lineTo(1+94*i/(values.length-1||1),30-28*(value-low)/span));
        ctx.stroke();
    } else if (type === 'qrCode' && v.length <= 2000) {
        item = node('img',null,{width:Math.min(n,512),alt:v});
        import('./laika-qr.js').then(({encode})=>{ item.src=encode(v); }).catch(()=>item.replaceWith(v));
    }
    if (item) td.replaceChildren(item,...(edit ? [edit] : []));
}

function criteria(root, cfg, tools, url, go, t) {
    const params = url.searchParams;
    const get = (key, fallback=[])=>read(params.get(key),fallback);
    function editor(sort) {
        const key = sort ? 'order' : 'rules';
        const body = dialog(root,t(sort?'Sort':'Filters'),t('Apply'),()=>{
            const list = all(body,'.condition').map(row=>all(row,'input,select').map(el=>el.value));
            if (sort && new Set(list.map(([name])=>name)).size !== list.length) {
                body.querySelector('output').textContent=t('Choose distinct columns');
                return false;
            }
            const changes = {[key]:list, ...(sort ? {sort:'',direction:''} : {})};
            if (!sort) {
                changes.facets = Object.fromEntries(all(body,'fieldset').map(group=>[group.dataset.name,all(group,'input:checked').map(c=>c.value)]));
                changes.custom = Object.fromEntries(all(body,'[data-plugin]').filter(i=>i.value).map(i=>[i.dataset.plugin,i.value]));
                for (const date of all(body,'input[type=date]')) changes[date.name]=date.value;
            }
            go(changes);
        });
        const rows = node('div');
        const add = values => {
            if (rows.children.length>=20) return;
            const row = node('div',null,{className:'condition'});
            if (sort) row.append(select(t('Column'),cfg.sortable,values[0]),select(t('Direction'),['asc','desc'],values[1]));
            else {
                const op = select(t('Operator'),['equals','not','contains','between','empty','gt','lt'],values[2]);
                const value = input(t('Value'),values[3]), end = input(t('End'),values[4]);
                op.onchange = ()=>{value.hidden=op.value==='empty';end.hidden=op.value!=='between';};
                op.onchange();
                row.append(select(t('Join'),['and','or'],values[0]), select(t('Column'),cfg.columns,values[1]),op,value,end);
            }
            row.append(button('×',()=>row.remove(),t('Remove')));
            if (cfg.labels) for (const option of all(row,'select option')) option.textContent=t(option.value);
            rows.append(row);
        };
        if (sort || cfg.advancedFilters) {
            body.append(rows,button('+ '+t(sort?'Sort':'Condition'),()=>add([])),node('output'));
            Object.values(get(key)).forEach(add);
        }
        if (sort) return;
        for (const [name,groups] of Object.entries(cfg.groups || {})) {
            const group=node('fieldset'), search=input(t('Search'),'','search');
            group.dataset.name=name;
            group.append(node('legend',name),search);
            for (const [heading,items] of Object.entries(groups)) {
                group.append(node('strong',heading));
                for (const v of items) {
                    const label=node('label'), box=input(v,v,'checkbox');
                    box.checked=get('facets',{})[name]?.includes(v) || false;
                    label.append(box,' '+v);
                    group.append(label);
                }
            }
            search.oninput=()=>all(group,'label').forEach(label=>label.hidden=!label.textContent.toLowerCase().includes(search.value.toLowerCase()));
            const dropdown=node('details');
            dropdown.append(node('summary',name),group);
            dropdown.ontoggle=()=>{if(dropdown.open) search.focus();};
            body.append(dropdown);
        }
        for (const name of cfg.plugins || []) {
            const field=input(name,get('custom',{})[name]);
            field.dataset.plugin=name;
            body.append(field);
        }
        for (const name of cfg.dates) {
            const dates=['from','to'].map(side=>{
                const key=side+'['+name+']';
                return Object.assign(input(key,params.get(key)||'','date'),{name:key});
            });
            body.append(node('strong',name),...dates);
            dates.forEach(initTemporal);
            for (const [i,label] of ['Today','Yesterday','Last month'].entries()) body.append(button(t(label),()=>{
                const day=new Date(), y=day.getFullYear(), m=day.getMonth();
                dates.forEach((field,index)=>{
                    const d=i===2 ? new Date(y,m+index-1,index?new Date(y,m,0).getDate():1) : new Date(y,m,day.getDate()-i);
                    field.value=new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,10);
                });
            }));
        }
    }
    for (const [label,rules] of Object.entries(cfg.presets || {})) tools.append(button(label,()=>go({rules})));
    if (cfg.multiSort) tools.append(tool('sort',t('Sort'),()=>editor(true)));
    if (cfg.advancedFilters || cfg.groups || cfg.plugins) tools.append(tool('filter',t('Filters'),()=>editor(false)));
    for (const key of ['rules','order']) Object.values(get(key)).forEach((parts,i)=>{
        tools.append(button(parts.join(' ')+' ×',()=>go({[key]:Object.values(get(key)).filter((_,j)=>j!==i)})));
    });
    for (const key of ['facets','custom']) for (const [name,value] of Object.entries(get(key,{}))) {
        if (value.length) tools.append(button(name+' · '+value+' ×',()=>{
            const next=get(key,{}); delete next[name]; go({[key]:next});
        }));
    }
    for (const [name,value] of params) if (value && /^(search$|(?:filter|from|to|column)\[)/.test(name)) {
        tools.append(button(value+' ×',()=>go({[name]:''})));
    }
}

function layout(root,cfg,t) {
    const options=root.querySelector('[data-customize]');
    const pins={...cfg.freeze};
    const pin=()=>{
        for (const side of ['left','right']) {
            let offset=0;
            const cols=headers(root);
            for (const col of side==='left'?cols:cols.reverse()) {
                const name=col.dataset.col;
                if (pins[name]!==side || col.hidden) continue;
                for (const c of all(root,'[data-col="'+name+'"]')) {
                    c.dataset.pin=side;
                    c.style[side]=offset+'px';
                }
                offset+=col.offsetWidth;
            }
        }
    };
    pin();
    if (!cfg.resize || !options) return;
    let dragged;
    const choice=name=>options.querySelector('[data-choice="'+name+'"]');
    for (const head of headers(root)) {
        const name=head.dataset.col, field=choice(name);
        const side=select(t('Pin')+' '+name,['—','left','right'],pins[name]);
        field.append(side);
        side.onchange=()=>{
            pins[name]=side.value;
            for (const c of all(root,'[data-col="'+name+'"]')) {
                delete c.dataset.pin;
                c.style.left=c.style.right='';
            }
            pin();
        };
        head.draggable=true;
        head.ondragstart=e=>{ dragged=name; e.dataTransfer.setData('text/plain',name); };
        head.ondragend=()=>{ dragged=null; };
        head.ondragover=e=>e.preventDefault();
        head.ondrop=e=>{
            e.preventDefault();
            if (!dragged || dragged===name) return;
            const from=choice(dragged);
            if (from.compareDocumentPosition(field)&Node.DOCUMENT_POSITION_FOLLOWING) field.after(from);
            else field.before(from);
            options.dispatchEvent(new Event('input'));
        };
        const grip=node('span',null,{className:'laika-grip',title:t('Width')});
        grip.onpointerdown=e=>{
            e.preventDefault();
            head.draggable=false;
            const start=e.clientX, width=head.offsetWidth, range=field.querySelector('[type=range]');
            grip.setPointerCapture(e.pointerId);
            grip.onpointermove=ev=>{
                range.value=width+ev.clientX-start;
                range.dispatchEvent(new Event('input',{bubbles:true}));
            };
            grip.onlostpointercapture=()=>{head.draggable=true;grip.onpointermove=null;};
        };
        head.append(grip);
    }
    options.addEventListener('input',pin);
    options.addEventListener('click',pin);
}

function viewSettings(root) {
    return {density:root.dataset.density, columns:all(root,'[data-choice]').map(el=>({
        name:el.dataset.choice, visible:el.querySelector('input').checked,
        width:el.querySelector('[data-sized]')?.value, pin:el.querySelector('select')?.value
    }))};
}
function applySettings(root,settings) {
    if (!settings) return;
    const options=root.querySelector('[data-customize]');
    if (settings.density) root.dataset.density=settings.density;
    if (!options) return;
    for (const item of settings.columns || []) {
        const el=all(options,'[data-choice]').find(e=>e.dataset.choice===item.name);
        if (!el) continue;
        el.querySelector('input').checked=item.visible;
        const range=el.querySelector('[type=range]');
        if (item.width) { range.value=item.width; range.dataset.sized=''; }
        const pin=el.querySelector('select');
        if (pin && item.pin) {pin.value=item.pin;pin.onchange();}
        options.append(el);
    }
    options.dispatchEvent(new Event('input'));
}

async function views(root,cfg,tools,url,go,t) {
    const key='laika:views:'+cfg.views+':'+root.dataset.laikaTable;
    const remote=async data=>{
        const body=new FormData();
        const token=root.querySelector('[data-grid-token] input');
        body.append(token.name,token.value);
        body.append('table',root.dataset.laikaTable);
        if (data) body.append('views',JSON.stringify(data));
        const response=await fetch(cfg.store,{method:'POST',mode:'same-origin',body,headers:{Accept:'application/json'}});
        if (!response.ok) throw Error();
        return response.json();
    };
    const error=()=>{root.querySelector('output').textContent=t('Views unavailable');};
    let items;
    try {items=cfg.store ? await remote() : read(localStorage.getItem(key),[]);}
    catch {error();return;}
    async function save(next) {
        try {
            if (cfg.store) await remote(next);
            else localStorage.setItem(key,JSON.stringify(next));
            items=next;
        } catch {error();return false;}
    }
    tools.append(tool('bookmark',t('Views'),()=>{
        const name=input(t('View name'));
        name.maxLength=64;
        const body=dialog(root,t('Views'),t('Save'),()=>{
            if (!name.value.trim()) {name.focus();return false;}
            return save([...items.filter(v=>v.name!==name.value),{name:name.value,query:url.search,layout:viewSettings(root)}]);
        });
        body.append(name);
        for (const v of items) {
            const row=node('div');
            row.append(button(v.name,()=>{
                root.savedLayout=v.layout;
                body.closest('dialog').close();
                go({},v.query);
            }),button('×',async()=>{if(await save(items.filter(x=>x!==v))!==false) row.remove();},t('Remove')));
            body.append(row);
        }
    }));
}

function analytics(root,cfg,rows) {
    if (!cfg.pivot && !cfg.chart) return;
    const [x,y,metric]=cfg.pivot || [cfg.chart[0],null,cfg.chart[1]];
    const values=new Map(), keys=new Set();
    for (const row of rows) {
        const name=cell(row,x).textContent, key=y ? cell(row,y).textContent : metric;
        keys.add(key);
        if (!values.has(name)) values.set(name,new Map());
        const group=values.get(name);
        group.set(key,(group.get(key)||0)+(Number(cell(row,metric).dataset.measure)||0));
    }
    const chart=node('table',null,{className:'laika-pivot'});
    const label=key=>cell(rows[0],key).dataset.label;
    if (!rows.length) return;
    chart.createCaption().textContent=label(metric)+' · '+label(x)+(y ? ' × '+label(y) : '');
    chart.insertRow().append(node('th',label(x)),...[...keys].map(k=>node('th',k)));
    const max=Math.max(1,...[...values.values()].flatMap(g=>[...g.values()]));
    for (const [name,group] of values) {
        const row=chart.insertRow();
        row.append(node('th',name));
        for (const k of keys) {
            const v=group.get(k)||0;
            row.insertCell().append(node('meter',null,{max,value:v}), ' '+v);
        }
    }
    const box=node('div',null,{className:'laika-chart'});
    box.append(chart);
    root.querySelector('.laika-scroll').before(box);
}

function decorate(root,cfg,rows,previous,url,t) {
    const prior=new Map(previous ? records(previous).map(r=>[r.dataset.key,r.dataset.snapshot]) : []);
    const search=url.searchParams.get('search');
    const children=new Map();
    let dragged;
    for (const [i,row] of rows.entries()) {
        row.dataset.snapshot=row.textContent;
        if (cfg.highlightChanges && previous && prior.get(row.dataset.key)!==row.textContent) row.classList.add('laika-changed');
        for (const td of all(row,'td[data-col]')) {
            td.tabIndex=0;
            if (td.dataset.visual) paint(td);
            else if (search && td.firstChild?.nodeType===3) {
                const text=td.firstChild, index=text.data.toLowerCase().indexOf(search.toLowerCase());
                if (index>=0) {
                    const match=text.splitText(index);
                    match.splitText(search.length);
                    match.replaceWith(node('mark',match.data));
                }
            }
        }
        const first=cell(row,cfg.columns[0]);
        if (cfg.numbers) first.prepend(node('small',((+url.searchParams.get('page')-1)*+url.searchParams.get('size')+i+1)+' · '));
        if (cfg.tree && row.dataset.parent) {
            if (!children.has(row.dataset.parent)) children.set(row.dataset.parent,[]);
            children.get(row.dataset.parent).push(row);
        }
        if (cfg.move && !url.searchParams.get('sort') && !url.searchParams.get('order')) {
            const handle=button('⠿',null,t('Move'));
            handle.draggable=true;
            first.prepend(handle);
            handle.ondragstart=e=>{dragged=row;e.dataTransfer.setData('text/plain',row.dataset.key);};
            handle.ondragend=()=>{dragged=null;};
            row.ondragover=e=>e.preventDefault();
            row.ondrop=e=>{
                e.preventDefault();
                if (!dragged || dragged===row) return;
                if (dragged.rowIndex<row.rowIndex) row.after(dragged);
                else row.before(dragged);
                const form=node('form',null,{method:'post',action:cfg.move});
                form.append(root.querySelector('[data-grid-token] input').cloneNode());
                for (const r of records(root)) form.append(Object.assign(input('',r.dataset.key,'hidden'),{name:'order[]'}));
                root.append(form);
                form.requestSubmit();
            };
        }
        if (cfg.actionMenu) {
            const menu=row.querySelector('.laika-actions');
            if (!menu?.children.length) continue;
            menu.popover='auto';
            const trigger=tool('more',t('Actions'),()=>open());
            const open=event=>{
                const rect=trigger.getBoundingClientRect();
                menu.showPopover();
                menu.style.left=Math.max(0,Math.min(event?.clientX??rect.left,innerWidth-menu.offsetWidth-10))+'px';
                menu.style.top=Math.max(0,Math.min(event?.clientY??rect.bottom,innerHeight-menu.offsetHeight-10))+'px';
            };
            menu.before(trigger);
            row.oncontextmenu=e=>{e.preventDefault();open(e);};
            for (const action of all(menu,'a,button')) if (!action.querySelector('svg')) {
                const icon=({Duplicate:'⧉',Archive:'⇩',Restore:'↶'})[action.textContent.trim()] || '↗';
                action.prepend(node('span',icon,{ariaHidden:'true'}),' ');
            }
        }
    }
    if (cfg.tree) {
        const byKey=new Map(rows.map(row=>[row.dataset.key,row]));
        // With one level of parents, a child's value sits right under its parent's.
        const nested=rows.some(row=>children.has(row.dataset.key) && byKey.has(row.dataset.parent));
        for (const row of rows) {
            const seen=new Set([row]);
            let parent=byKey.get(row.dataset.parent);
            while (parent && !seen.has(parent)) {
                seen.add(parent);
                parent=byKey.get(parent.dataset.parent);
            }
            const first=cell(row,cfg.columns[0]);
            first.classList.add('laika-tree');
            const depth=seen.size-1;
            first.style.setProperty('--depth',nested?depth:0);
            // One flex line keeps the marker, value and Details together at any width.
            const value=node('span',null,{className:'laika-value'}), line=node('div',null,{className:'laika-line'});
            const details=[...first.children].filter(el=>el.matches('[data-row-detail]'));
            value.append(...first.childNodes);
            line.append(value,...details);
            if (!children.has(row.dataset.key)) line.prepend(node('span',null,{className:depth?'laika-branch laika-child':'laika-branch',ariaHidden:'true'}));
            first.append(line);
        }
    }
    for (const row of rows) {
        if (!children.has(row.dataset.key)) continue;
        const expand=button('▸',()=>toggle(row,row.ariaExpanded!=='true'),t('Expand'));
        expand.className='laika-twist';
        const first=cell(row,cfg.columns[0]);
        (first.querySelector('.laika-line') || first).prepend(expand);
        function toggle(parent,show,seen=new Set()) {
            if (seen.has(parent)) return;
            seen.add(parent);
            parent.ariaExpanded=String(show);
            if (parent===row) expand.textContent=show?'▾':'▸';
            for (const child of children.get(parent.dataset.key)||[]) {
                child.hidden=!show;
                if (!show) toggle(child,false,seen);
            }
        }
        toggle(row,false);
    }
}

function scrolling(root,cfg,url,t) {
    const box=root.querySelector('.laika-scroll'), body=box.querySelector('tbody');
    const nav=root.querySelector('.laika-pages');
    const chunk=page=>({
        rows:records(page),
        prev:page.querySelector('[data-previous]')?.cloneNode(true),
        next:page.querySelector('[data-next]')?.cloneNode(true),
        label:page.querySelector('.laika-pages span').textContent
    });
    const pages=[chunk(root)];
    const size=pages[0].rows[0]?.getBoundingClientRect().height || 46;
    const controller=new AbortController();
    root.addEventListener('laika:dispose',()=>controller.abort(),{once:true});
    let busy=false, last=-1, previousTop=0;
    let rows=pages[0].rows;
    function render(top=box.scrollTop) {
        if (cfg.virtualScroll && rows.length>40) {
            const start=Math.max(0,Math.floor(top/size)-10);
            const end=Math.min(rows.length,start+Math.ceil(box.clientHeight/size)+25);
            if (last!==start) {
                const spacer=count=>node('tr',null,{ariaHidden:'true',style:'height:'+count*size+'px'});
                body.replaceChildren(spacer(start),...rows.slice(start,end),spacer(rows.length-end));
                last=start;
            }
        } else if (last===-1) {
            body.replaceChildren(...rows);
            last=0;
        }
    }
    async function more(reverse=false) {
        const link=reverse ? pages[0].prev : pages.at(-1).next;
        if (!link || busy || !root.isConnected) return;
        busy=true;
        try {
            const target=new URL(link.href,location.href);
            const response=await fetch(target,{mode:'same-origin',signal:controller.signal,headers:{'X-Requested-With':'XMLHttpRequest'}});
            if (!response.ok) throw Error();
            const doc=new DOMParser().parseFromString(await response.text(),'text/html');
            const page=all(doc,'[data-laika-table]').find(el=>el.dataset.laikaTable===root.dataset.laikaTable);
            if (!page) throw Error();
            const added=chunk(page);
            if (!added.rows.length) {
                if (reverse) pages[0].prev=null;
                else pages.at(-1).next=null;
            } else {
                decorate(root,cfg,added.rows,null,target,t);
                // Keep the visible record anchored as the opposite end is evicted.
                let top=box.scrollTop;
                if (!cfg.virtualScroll) {
                    if (reverse) body.prepend(...added.rows);
                    else body.append(...added.rows);
                    pages[0][reverse?'prev':'next']=reverse?added.prev:added.next;
                    pages[0].label=added.label;
                } else {
                    if (reverse) {
                        pages.unshift(added);
                        top+=size*added.rows.length;
                    } else pages.push(added);
                    if (pages.length>cfg.virtualScroll) {
                        if (reverse) pages.pop();
                        else top=Math.max(0,top-pages.shift().rows.length*size);
                    }
                    rows=pages.flatMap(part=>part.rows);
                    last=-1;
                    render(top);
                    box.scrollTop=previousTop=top;
                }
            }
            const label=node('span',added.label);
            nav.replaceChildren(...[label,pages[0].prev,pages.at(-1).next].filter(Boolean));
            root.dispatchEvent(new CustomEvent('laika:page',{bubbles:true,detail:{reverse,retainedPages:pages.length}}));
            if (!reverse && box.scrollHeight<=box.clientHeight && pages.length<(cfg.virtualScroll||Infinity)) requestAnimationFrame(()=>more());
        } catch {
            if (!controller.signal.aborted) root.querySelector('output').textContent=root.dataset.laikaError;
        } finally {busy=false;}
    }
    nav.onclick=e=>{
        const link=e.target.closest('[data-next],[data-previous]');
        if (!link || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        more(link.hasAttribute('data-previous'));
    };
    box.addEventListener('scroll',()=>{
        const top=box.scrollTop;
        const up=top<previousTop;
        previousTop=top;
        if (cfg.virtualScroll) render();
        if (up && top<160) more(true);
        else if (!up && top+box.clientHeight>=box.scrollHeight-160) more();
    });
    requestAnimationFrame(()=>{
        if (cfg.virtualScroll) render();
        if (box.scrollHeight<=box.clientHeight) more();
    });
}

export function enhanceTable(root,previous,request,updateBulk) {
    const cfg=JSON.parse(root.dataset.grid);
    const t=key=>cfg.labels?.[key] || key;
    root.dataset.cancel=t('Cancel');
    root.addEventListener('change', e=>{
        if (e.target.matches('[name=all_matching]')) root.toggleAttribute('data-all-matching',e.target.checked);
    });
    const tools=root.querySelector('.laika-tools');
    toolbar(tools);
    const url=new URL(root.dataset.current,location.href);
    const go=(changes,query=url.search)=>{
        const target=new URL(url);
        target.search=query;
        target.searchParams.delete('after');
        target.searchParams.delete('before');
        target.searchParams.delete('page');
        for (const [key,value] of Object.entries(changes)) {
            if (!value) target.searchParams.delete(key);
            else target.searchParams.set(key,typeof value==='string'?value:JSON.stringify(value));
        }
        if (root.hasAttribute('data-laika-ajax')) request(root,target);
        else location.assign(target);
    };
    const rows=records(root);
    root.toggleAttribute('data-cards',!!cfg.responsive && !cfg.virtualScroll);
    root.toggleAttribute('data-stream',!!cfg.infiniteScroll);
    root.toggleAttribute('data-expanded',!!previous?.hasAttribute('data-expanded'));
    const saved=previous?.savedLayout || (previous && viewSettings(previous));
    root.dataset.density=saved?.density||cfg.density||'comfortable';
    if (cfg.density && !cfg.virtualScroll) {
        const density=select(t('Density'),['compact','comfortable','spacious'],root.dataset.density);
        density.onchange=()=>root.dataset.density=density.value;
        const wrapper=node('label',null,{className:'laika-density',title:t('Density')});
        wrapper.append(glyph('density'),density);
        tools.append(wrapper);
    }
    if (cfg.fullscreen) {
        tools.append(tool('expand',t('Fullscreen'),()=>root.toggleAttribute('data-expanded')));
    }
    if (cfg.views || cfg.advancedFilters) tools.append(tool('share',t('Share'),async()=>{
        try {await navigator.clipboard.writeText(url.href);root.querySelector('output').textContent=t('Link copied');}
        catch { dialog(root,t('Share'),'OK',()=>true).append(input('URL',url.href)); }
    }));
    if (cfg.views) views(root,cfg,tools,url,go,t);
    criteria(root,cfg,tools,url,go,t);
    analytics(root,cfg,rows);
    decorate(root,cfg,rows,previous,url,t);
    layout(root,cfg,t);
    applySettings(root,saved);
    if (cfg.selectAllMatching) {
        const bulk=root.querySelector('[data-laika-bulk]');
        if (bulk) {
            const label=node('label'), box=input(t('All matching'),'1','checkbox');
            box.name='all_matching';
            label.append(box,' '+t('All matching'));
            bulk.prepend(label);
            box.onchange=()=>{
                for (const item of all(root,'[data-laika-allowed], [data-laika-all]')) {
                    if (box.checked) {
                        item.dataset.beforeAll=item.disabled?'disabled':'enabled';
                        item.disabled=true;
                    } else item.disabled=item.dataset.beforeAll==='disabled';
                }
                updateBulk(root);
            };
            for (const submit of all(bulk,'[formaction]')) {
                const dest=new URL(submit.formAction);
                for (const [k,v] of url.searchParams) if (!dest.searchParams.has(k)) dest.searchParams.set(k,v);
                submit.formAction=dest;
            }
        }
    }
    if (cfg.selectableExports) {
        if (!root.querySelector('[data-laika-all]')) {
            const th=node('th'), toggle=input(t('Select all rows'),'','checkbox');
            th.append(toggle);
            headers(root)[0].before(th);
            for (const row of rows) {
                const td=node('td');
                td.append(Object.assign(input(t('Select row'),row.dataset.key,'checkbox'),{name:'ids[]'}));
                row.prepend(td);
            }
            toggle.onchange=()=>all(root,'[name="ids[]"]').forEach(b=>b.checked=toggle.checked);
        }
        for (const link of all(tools,'a[href*="export="]')) {
            const base=link.href;
            link.onclick=e=>{
                const target=new URL(base);
                const visible=headers(root).filter(h=>!h.hidden);
                if (!visible.length) return e.preventDefault();
                for (const head of visible) target.searchParams.append('columns[]',head.dataset.col);
                for (const box of all(root,'[name="ids[]"]:checked,[data-saved]')) target.searchParams.append('ids[]',box.value);
                link.href=target;
            };
        }
    }
    root.addEventListener('keydown',event=>{
        if (event.key==='Escape' && !root.querySelector('dialog[open]')) root.removeAttribute('data-expanded');
        if (!event.target.matches('td[data-col]')) return;
        const td=event.target, tr=td.parentNode;
        const list=records(root).filter(r=>!r.hidden), index=list.indexOf(tr);
        const cells=[...tr.cells].filter(c=>!c.hidden && c.dataset.col);
        const next=({ArrowLeft:cells[cells.indexOf(td)-1],ArrowRight:cells[cells.indexOf(td)+1],
            ArrowUp:list[index-1]?.cells[td.cellIndex],ArrowDown:list[index+1]?.cells[td.cellIndex]})[event.key];
        if (next) {event.preventDefault();next.focus();}
        if (event.key==='Enter') td.querySelector('summary,button,a')?.click();
    });
    if (cfg.labels) for (const option of all(root,'.laika-tools > select[aria-label] option, [data-choice] select option')) {
        option.textContent=t(option.value);
    }
    if (cfg.infiniteScroll) scrolling(root,cfg,url,t);
    if (cfg.socket) {
        const socket=new WebSocket(cfg.socket[0]);
        socket.onopen=()=>socket.send(cfg.socket[1]);
        socket.onmessage=e=>{
            if (e.data==='refresh' && !root.querySelector('details[open],dialog[open]') && !root.contains(document.activeElement)) request(root,url);
        };
        root.addEventListener('laika:publish',()=>{if (socket.readyState===1) socket.send('refresh');});
        root.addEventListener('laika:dispose',()=>socket.close(),{once:true});
    }
}
