import { execFileSync, spawn } from 'node:child_process';
import { cpSync, mkdtempSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, basename } from 'node:path';

export async function studioFixture() {
    const root = mkdtempSync(join(tmpdir(), 'lphp-studio-'));
    const project = process.cwd();
    mkdirSync(root + '/modules');
    mkdirSync(root + '/public/assets/images', { recursive: true });
    writeFileSync(
        root + '/public/assets/images/sample.png',
        Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            'base64'
        )
    );
    execFileSync('git', ['init', '-q'], { cwd: root });
    mkdirSync(root + '/vendor');
    cpSync('tools/studio', root + '/tools/studio', {
        recursive: true,
        filter: (path) => basename(path) !== 'node_modules',
    });
    writeFileSync(
        root + '/vendor/autoload.php',
        `<?php $loader = require '${project}/vendor/autoload.php'; $loader->addPsr4('App\\\\Modules\\\\', dirname(__DIR__).'/modules',true); return $loader;`
    );
    mkdirSync(root + '/engine');
    for (const file of ['engine/bootstrap.php', 'laika']) cpSync(project + '/' + file, root + '/' + file);
    mkdirSync(root + '/config');
    writeFileSync(root + '/config/modules.php', "<?php return ['paths'=>['modules/**']];");
    writeFileSync(
        root + '/config/database.php',
        `<?php return ['default'=>'default','connections'=>['default'=>['dsn'=>'sqlite:${root}/test.db']]];`
    );
    mkdirSync(root + '/modules/Broken');
    writeFileSync(root + '/modules/Broken/module.php', '<?php syntax error !');
    const server = spawn(
        'php',
        ['laika', 'studio:serve', '--port=' + String(20000 + Math.floor(Math.random() * 20000))],
        {
            detached: true,
            cwd: root,
            env: { ...process.env, APP_ENV: 'testing' },
        }
    );
    function close() {
        if (server.exitCode === null) process.kill(-server.pid, 'SIGTERM');
        rmSync(root, { recursive: true, force: true });
    }
    try {
        server.stderr.on('data', (chunk) => {
            if (chunk.toString().includes('Fatal error')) console.error(chunk.toString());
        });
        let line = '';
        for await (const chunk of server.stdout) {
            line += chunk;
            if (line.includes('#')) break;
        }
        rmSync(root + '/modules/Broken', { recursive: true });
        const url = line.toString().match(/http:\/\/\S+/)[0];
        // Studio prints its URL before PHP starts listening. A warm browser can get there first.
        const asset = new URL('/amount.js', url);
        const deadline = Date.now() + 5000;
        while (server.exitCode === null && Date.now() < deadline) {
            try {
                const response = await fetch(asset, { signal: AbortSignal.timeout(1000), redirect: 'error' });
                if (response.ok && (await response.text()).includes('function screenAmount'))
                    return { root, url, close };
            } catch (error) {
                if (error.cause?.code !== 'ECONNREFUSED' && error.name !== 'TimeoutError') throw error;
            }
            await new Promise((resolve) => setTimeout(resolve, 50));
        }
        throw new Error('The Studio fixture did not start listening within five seconds.');
    } catch (error) {
        close();
        throw error;
    }
}
