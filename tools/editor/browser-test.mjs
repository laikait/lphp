import { fileURLToPath } from 'node:url';
import { check } from './smoke.mjs';
// Exercise the shipped bundle in a fresh browser profile, without an application or DB.
import { createServer } from 'node:http';
import { spawn, execFileSync } from 'node:child_process';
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
const profile = mkdtempSync(tmpdir()+'/laika-editor-');
const browser = safari ? spawn(process.execPath,[fileURLToPath(new URL('safari.mjs', import.meta.url)),url],{stdio:'inherit'}) :
    spawn(process.env.BROWSER_BIN || (webkit ? 'MiniBrowser' : firefox ? 'firefox' : 'google-chrome'),webkit ? ['--private',url] : firefox ?
    ['--headless','--no-remote','--profile',profile,url] :
    ['--headless','--no-first-run','--disable-background-networking','--user-data-dir='+profile,url], {stdio:'inherit'});
const done = once(browser,'exit');
// SafariDriver can spend a full launch timeout on each session attempt.
const timeout = setTimeout(()=>browser.kill(),safari ? 180000 : 45000);
try {
    const [body] = await Promise.race([once(server,'result'),done.then(()=>{throw Error('Browser exited before completing checks');})]);
    console.log(body);
    if (JSON.parse(body).error) process.exitCode = 1;
} finally {
    clearTimeout(timeout);
    server.close();
    browser.kill();
    await done;
    rmSync(profile,{recursive:true,force:true,maxRetries:3});
}
