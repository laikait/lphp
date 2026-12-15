// Run the shared smoke page in Apple's Safari on a macOS runner.
import { spawn } from 'node:child_process';
import { setTimeout as delay } from 'node:timers/promises';

const driver = spawn('/usr/bin/safaridriver',['-p','4444'],{stdio:'inherit'});
let session;
async function send(path, data) {
    const response = await fetch('http://127.0.0.1:4444'+path,{
        method:data ? 'POST' : 'DELETE',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)
    });
    const {value} = await response.json();
    if (!response.ok) throw Error(value.message);
    return value;
}
async function close() {
    try {
        if (session) await send('/session/'+session);
    } finally {
        driver.kill();
    }
}
process.once('SIGTERM',close);
try {
    for (let attempt=0; ; attempt++) {
        try {
            await fetch('http://127.0.0.1:4444/status');
            break;
        } catch (error) {
            if (attempt===40) throw error;
            await delay(200);
        }
    }
    const result = await send('/session',{capabilities:{alwaysMatch:{browserName:'safari'}}});
    session = result.sessionId;
    await send('/session/'+session+'/url',{url:process.argv[2]});
} catch (error) {
    await close();
    throw error;
}
