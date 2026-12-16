import { build } from 'esbuild';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
const output = await build({
    entryPoints: ['editor-src.js'],
    bundle: true,
    minify: true,
    outfile: 'editor.bundle.js',
    metafile: true,
    legalComments: 'inline',
});
const packages = new Set(
    Object.keys(output.metafile.inputs)
        .map((name) => name.match(/^node_modules\/((?:@[^/]+\/)?[^/]+)/)?.[1])
        .filter(Boolean)
);
const notices = [];
for (const name of [...packages].sort()) {
    const dir = 'node_modules/' + name;
    const path = ['LICENSE', 'LICENSE.md', 'LICENSE.txt', 'LICENSE-MIT']
        .map((f) => dir + '/' + f)
        .find(existsSync);
    if (!path) throw new Error('Missing license for ' + name);
    notices.push(
        name +
            ' ' +
            JSON.parse(readFileSync(dir + '/package.json')).version +
            '\n' +
            readFileSync(path, 'utf8').trim()
    );
}
writeFileSync('editor.LICENSE.txt', notices.join('\n\n') + '\n');
