import { check } from './smoke.mjs';
// Exercise the shipped bundle on a loopback origin, without an application or DB.
import { createServer } from 'node:http';
import { spawn, execFile, execFileSync } from 'node:child_process';
import { promisify } from 'node:util';
import { readFileSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { once } from 'node:events';

const safari = process.argv[2] === 'safari';
const webkit = process.argv[2] === 'webkit';
const firefox = process.argv[2] === 'firefox';
const labels = execFileSync('php',['-r',String.raw`require 'vendor/autoload.php'; echo json_encode(App\Engine\Presentation\EditorLabels::BENGALI);`],{cwd:new URL('../../',import.meta.url)});
const page = `<!doctype html><meta charset="utf-8"><style>[hidden]{display:none!important}</style>
<link rel="stylesheet" data-laika-editor href="/css/laika-editor.css"><form data-laika-form="test"></form>
<script type="module">
(${check})(${labels}).catch(e=>({error:String(e), stack:e.stack})).then(result=>fetch('/result',{method:'POST',body:JSON.stringify(result)}));
</script>`;
const files = new Map([['/', ['text/html',page]]]);
for (const [file,type] of [['/js/laika-editor.js','text/javascript'],['/js/laika-render.js','text/javascript'],['/js/laika-transfers.js','text/javascript'],['/css/laika-editor.css','text/css']]) {
    files.set(file, [type,readFileSync(new URL('../../public/assets'+file,import.meta.url))]);
}
const server = createServer((req,res) => {
    if (safari && req.url === '/') console.log('Smoke page requested by',req.headers['user-agent']);
    if (req.url === '/result' && req.method === 'POST') {
        let body = '';
        req.on('data',chunk=>body+=chunk);
        req.on('end',()=>{ res.end(); server.emit('result',body); });
        return;
    }
    const file = files.get(req.url);
    if (!file) return res.writeHead(404).end();
    res.writeHead(200,{'Content-Type':file[0]}).end(file[1]);
});
server.listen(0,'127.0.0.1');
await once(server,'listening');
const url = 'http://127.0.0.1:' + server.address().port;
async function runSafari() {
    // macOS open exits after handing off the URL. Only the page can report success.
    if (process.platform !== 'darwin') throw Error('Native Safari requires macOS');
    const result = once(server,'result');
    await promisify(execFile)('/usr/bin/open',['-a','Safari',url],{timeout:15000});
    let timeout;
    try {
        return await Promise.race([result,new Promise((_,reject)=>{
            timeout = setTimeout(()=>reject(Error('Safari did not report editor results within 60 seconds')),60000);
        })]);
    } finally {
        clearTimeout(timeout);
    }
}

async function runBrowser() {
    const profile = mkdtempSync(tmpdir()+'/laika-editor-');
    const browser = spawn(process.env.BROWSER_BIN || (webkit ? 'MiniBrowser' : firefox ? 'firefox' : 'google-chrome'),webkit ? ['--private',url] : firefox ?
    ['--headless','--no-remote','--profile',profile,url] :
    ['--headless','--no-first-run','--disable-background-networking','--user-data-dir='+profile,url], {stdio:'inherit'});
    const done = once(browser,'exit');
    const timeout = setTimeout(()=>browser.kill(),45000);
    try {
        return await Promise.race([once(server,'result'),done.then(()=>{throw Error('Browser exited before completing checks');})]);
    } finally {
        clearTimeout(timeout);
        browser.kill();
        await done;
        rmSync(profile,{recursive:true,force:true,maxRetries:3});
    }
}

try {
    const [body] = await (safari ? runSafari() : runBrowser());
    console.log(body);
    if (JSON.parse(body).error) process.exitCode = 1;
} finally {
    server.close();
    server.closeAllConnections();
}
