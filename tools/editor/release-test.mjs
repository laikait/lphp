import {listen} from './broker.mjs';
import {unzipSync,strFromU8} from 'fflate';
import { check } from './smoke.mjs';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';
import { chromium, firefox, webkit, devices } from 'playwright';

const engine = process.argv[2] || 'chromium';
const browser = await ({chromium, firefox, webkit})[engine].launch();
const dir = mkdtempSync(tmpdir()+'/laika-release-');
const fixture = fileURLToPath(new URL('endpoint-test.php',import.meta.url));
const errors = [];
let broker;
const html = `<!doctype html><html lang="en"><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>Article</title>
<style>[hidden]{display:none!important}</style><link rel="stylesheet" href="/css/laika-editor.css" data-laika-editor>
<main><h1>Article</h1><form data-laika-form="article"><label for="story">Story</label>
<textarea id="story" name="story">&lt;p&gt;First paragraph&lt;/p&gt;&lt;p&gt;Last paragraph&lt;/p&gt;</textarea></form></main>
<script type="module">
import {mountEditor} from '/js/laika-editor.js';
const actor = location.search.slice(1);
const field = document.querySelector('textarea');
if (actor==='smoke') document.forms[0].replaceChildren();
else if (actor) field.dataset.editor = JSON.stringify({collaboration:'/team/'+actor,document:'article:1',live:1,socket:'ws://127.0.0.1:BROKER_PORT'});
if (actor!=='smoke') mountEditor(field);
</script></html>`;
const assets = new Map([['/', ['text/html',html]]]);
for (const [path,type] of [['/js/laika-editor.js','text/javascript'],['/js/laika-render.js','text/javascript'],['/js/laika-transfers.js','text/javascript'],['/css/laika-editor.css','text/css']]) {
    assets.set(path,[type,readFileSync(new URL('../../public/assets'+path,import.meta.url))]);
}
for (const name of ['ui','table','temporal','color','select']) {
    const path = '/js/laika-'+name+'.js';
    assets.set(path,['text/javascript',readFileSync(new URL('../../public/assets'+path,import.meta.url))]);
}
assets.set('/css/laika-ui.css',['text/css',readFileSync(new URL('../../public/assets/css/laika-ui.css',import.meta.url))]);
assets.set('/pixel.png',['image/png',Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')]);
function endpoint(actor, method, data) {
    return JSON.parse(execFileSync('php',[fixture,dir+'/test.db',actor,method],{input:JSON.stringify(data)}));
}
const server = createServer(async(req,res)=>{
    try {
        const url = new URL(req.url,'http://localhost');
        const match = url.pathname.match(/^\/team\/(Asha|Rafi)$/);
        if (match) {
            const params = req.method === 'GET' ? url.searchParams :
                await new Response(req,{headers:{'Content-Type':req.headers['content-type']}}).formData();
            const [status,result] = endpoint(match[1],req.method,Object.fromEntries(params));
            return res.writeHead(status,{'Content-Type':'application/json'}).end(JSON.stringify(result));
        }
        const asset = assets.get(url.pathname);
        if (!asset) return res.writeHead(404).end();
        res.writeHead(200,{'Content-Type':asset[0]}).end(asset[1]);
    } catch (error) {
        errors.push(String(error));
        res.writeHead(500).end();
    }
});
async function pageFor(query = '', options = {}) {
    const page = await browser.newPage(options);
    page.on('pageerror', error=>errors.push(error.message));
    page.setDefaultTimeout(12000);
    await page.goto('http://127.0.0.1:'+server.address().port+'/?'+query);
    if (query!=='smoke') await page.locator('.ProseMirror').waitFor();
    return page;
}

async function audit(page) {
    const failures = await page.evaluate(async()=>{
        const {violations} = await axe.run(document,{runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21a','wcag21aa']}});
        return violations.map(v=>[v.id,v.nodes.map(n=>n.target)]);
    });
    assert.deepEqual(failures,[]);
}
async function accessibility() {
    const page = await pageFor();
    await page.addScriptTag({path:fileURLToPath(import.meta.resolve("axe-core"))});
    await audit(page);
    for (const name of ['Link','Image','Insert table','All commands']) {
        await auditDialog(page,name);
    }
    await page.emulateMedia({colorScheme:'dark'});
    await audit(page);
    await page.close();
}
async function auditDialog(page,name) {
    const link = page.getByRole('button',{name,exact:true});
    await link.focus();
    await page.keyboard.press('Enter');
    await page.locator('dialog[open]').waitFor();
    await audit(page);
    await page.keyboard.press('Escape');
    await page.locator('dialog').waitFor({state:'detached'});
    assert.ok(await link.evaluate(el=>el===document.activeElement),name+' should regain focus');
}
async function mobile(device) {
    const page = await pageFor('',devices[device]);
    await page.getByRole('button',{name:'Preview',exact:true}).tap();
    await page.locator('.le-preview').waitFor();
    await page.getByRole('button',{name:'Write',exact:true}).tap();
    await page.locator('.ProseMirror').tap();
    await page.keyboard.insertText('Touch');
    await page.waitForFunction(()=>document.querySelector('textarea').value.includes('Touch'));
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await page.close();
}
async function passwords() {
    const page = await pageFor('smoke');
    await page.addStyleTag({url:'/css/laika-ui.css'});
    await page.evaluate(async()=>{
        const form = document.forms[0];
        form.className = 'laika-form laika-native';
        form.innerHTML = '<div class="laika-field"><label for="pass">Password</label><input class="laika-input" type="password" id="pass" name="pass"></div>'+
            '<input type="password" name="confirm"><input type="password" disabled>';
        form.onsubmit = event=>{ event.preventDefault(); window.submitted = new FormData(form).get('pass'); };
        await import('/js/laika-ui.js');
    });
    const input = page.locator('#pass');
    const toggle = page.locator('button[aria-controls="pass"]');
    assert.equal(await page.getByRole('button',{name:'Show password'}).count(),2);
    await input.fill('sample');
    await toggle.click();
    assert.equal(await toggle.getAttribute('aria-label'),'Hide password');
    assert.equal(await input.getAttribute('type'),'text');
    assert.equal(await page.locator('[name=confirm]').getAttribute('type'),'password');
    assert.equal(await page.evaluate(()=>window.submitted),undefined);
    await toggle.focus();
    await toggle.press('Space');
    assert.equal(await input.getAttribute('type'),'password');
    assert.equal(await input.inputValue(),'sample');
    await toggle.press('Enter');
    await page.evaluate(()=>document.forms[0].requestSubmit());
    assert.equal(await page.evaluate(()=>window.submitted),'sample');
    assert.equal(await input.getAttribute('type'),'password');
    await toggle.click();
    await page.evaluate(()=>document.forms[0].reset());
    assert.equal(await input.getAttribute('type'),'password');
    await page.close();
}

async function publishing() {
    const page = await pageFor('smoke');
    await page.evaluate(async()=>{
        const {mountEditor} = await import('/js/laika-editor.js');
        const input = document.createElement('textarea');
        input.id = 'independent';
        input.value = '<h2>One &amp; two</h2><pre><code>const sum = 42;</code></pre><p><a href="/news">End</a></p><img src="/pixel.png" alt="photo">';
        document.body.append(input);
        window.instance = mountEditor(input,{preset:'document',mediaProvider:async({data})=>{
            if (data) {
                window.uploaded = data.get('image').size;
                return {name:'edited.png',src:'/edited.png'};
            }
            window.called = true;
            return {images:[]};
        }});
    });
    const choose = async label=>{
        await page.locator('[data-le-command="All commands"]').click();
        await page.locator('.le-command-list').getByText(label,{exact:true}).click();
    };
    await page.locator('pre .hljs-keyword').first().waitFor();
    await choose('Equation');
    await page.locator('dialog math').waitFor();
    await page.locator('dialog[open] button[type=submit]').click();
    await page.locator('[data-le-command="Preview"]').click();
    await page.locator('.le-preview math').waitFor();
    await page.locator('[data-le-command="Write"]').click();
    await choose('Block library');
    await page.locator('.le-library button').first().click();
    await page.locator('[data-le="columns-2"]').waitFor();
    await choose('Page layout');
    await page.locator('dialog[open] button[type=submit]').click();
    await page.locator('[data-le="page-a4-portrait-normal"]').waitFor();
    const download = page.waitForEvent('download');
    await choose('Export Word (.docx)');
    const zip = unzipSync(readFileSync(await (await download).path()));
    const xml = strFromU8(zip['word/document.xml']);
    assert.ok(zip['word/media/2.png'] || zip['word/media/1.png']);
    assert.match(xml,/w:hyperlink/);
    assert.match(xml,/One &amp; two/);
    assert.equal(await page.evaluate(value=>new DOMParser().parseFromString(value,'application/xml').querySelector('parsererror')===null,xml),true);
    await page.evaluate(()=>{
        const {editor} = window.instance;
        editor.state.doc.descendants((node,pos)=>{
            if (node.type.name === 'image') editor.commands.setNodeSelection(pos);
        });
    });
    await page.locator('[data-le-command="Crop & rotate"]').click();
    await page.locator('dialog[open] select[name=filter]').selectOption('sepia');
    await page.locator('dialog[open] button[type=submit]').click();
    await page.waitForFunction(()=>window.uploaded > 0 && document.querySelector('#independent').value.includes('/edited.png'));
    await page.locator('[data-le-command="Image"]').first().click();
    await page.waitForFunction(()=>window.called);
    await page.keyboard.press('Escape');
    assert.equal(await page.evaluate(()=>{window.instance.destroy();return document.querySelector('#independent').parentNode === document.body;}),true);
    await page.close();
}
async function collaborate() {
    execFileSync('php',[fixture,dir+'/test.db','setup']);
    let hints = 0;
    broker.on('connection',peer=>peer.on('message',data=>{if (String(data)==='refresh') hints++;}));
    const [first,second] = await Promise.all([pageFor('Asha'),pageFor('Rafi')]);
    await first.locator('.le-live').filter({hasText:'Rafi'}).waitFor();
    await second.locator('.le-live').filter({hasText:'Asha'}).waitFor();
    async function edit(page, paragraph, value) {
        const text = page.locator('.ProseMirror p').nth(paragraph);
        await text.evaluate(p=>{
            p.closest('[contenteditable]').focus();
            const range = document.createRange();
            range.selectNodeContents(p);
            const selection = getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        });
        await page.keyboard.insertText(value);
    }
    await Promise.all([edit(first,0,'Asha edited'),edit(second,1,'Rafi edited')]);
    const expected = '<p>Asha edited</p><p>Rafi edited</p>';
    for (const page of [first,second]) {
        await page.waitForFunction(value=>document.querySelector('textarea').value===value,expected);
    }
    const [,state] = endpoint('Asha','GET',{document:'article:1'});
    const [,saved] = endpoint('Rafi','GET',{document:'article:1',id:state.revisions[0].id});
    assert.equal(saved.content,expected);
    assert.equal(broker.clients.size,2);
    assert.ok(hints > 0);
    await first.context().setOffline(true);
    await first.locator('.le-live').filter({hasText:'Offline'}).waitFor();
    await edit(first,0,'Offline changes');
    await first.context().setOffline(false);
    await second.waitForFunction(()=>document.querySelector('textarea').value.includes('Offline changes'));

}
try {
    server.listen(0,'127.0.0.1');
    await once(server,'listening');
    broker = listen(0,'http://127.0.0.1:'+server.address().port);
    await once(broker,'listening');
    assets.set('/', ['text/html',html.replace('BROKER_PORT',broker.address().port)]);
    const labels = JSON.parse(execFileSync('php',['-r',String.raw`require 'vendor/autoload.php'; echo json_encode(App\Engine\Presentation\EditorLabels::BENGALI);`],{cwd:new URL('../../',import.meta.url)}));
    const smoke = await pageFor('smoke');
    console.log(engine,await smoke.evaluate(check,labels));
    await smoke.close();
    await passwords();
    await publishing();
    await accessibility();
    if (engine==='chromium') await mobile('Pixel 7');
    if (engine==='webkit') await mobile('iPhone 13');
    await collaborate();
    assert.deepEqual(errors,[]);
    console.log(engine+' release checks passed');
} finally {
    await browser.close();
    broker?.close();
    server.close();
    rmSync(dir,{recursive:true,force:true});
    if (errors.length) console.error(errors);
}
