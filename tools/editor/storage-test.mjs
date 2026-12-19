import { createRequire } from 'node:module';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';

const S3rver = createRequire(import.meta.url)('s3rver');
const base = await mkdtemp(tmpdir()+'/laika-storage-');
const server = new S3rver({
    address:'127.0.0.1', port:0, silent:true, directory:base+'/objects',
    configureBuckets:[{name:'editor'}]
});
try {
    const {port} = await server.run();
    const test = fileURLToPath(new URL('storage-test.php',import.meta.url));
    const result = await promisify(execFile)('php',[test,base,String(port)],{timeout:30000});
    console.log(result.stdout.trim());
} finally {
    await server.close();
    await rm(base,{recursive:true,force:true});
}
