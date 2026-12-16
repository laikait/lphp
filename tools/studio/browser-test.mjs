import { chromium } from '../editor/node_modules/playwright/index.mjs';
import { execFileSync, spawn } from 'node:child_process';

import { cpSync, mkdtempSync, mkdirSync, rmSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, basename } from 'node:path';
import assert from 'node:assert/strict';

const root = mkdtempSync(join(tmpdir(), 'lphp-studio-'));
const project = process.cwd();
mkdirSync(root + '/modules');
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
let browser, page;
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
    browser = await chromium.launch();
    page = await browser.newPage({ viewport: { width: 1400, height: 940 } });
    page.setDefaultTimeout(7000);
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('response', async (res) => {
        if (!res.ok()) errors.push(await res.text());
    });
    await page.goto(url);
    await page.waitForSelector('.cards');
    await page.click('#new');
    for (const width of [390, 820, 1400]) {
        await page.setViewportSize({ width, height: 940 });
        const [preset, database, zip] = await page
            .locator('.preset-row > *')
            .evaluateAll((controls) => controls.map((control) => control.getBoundingClientRect().toJSON()));
        assert.equal(database.top, zip.top);
        assert.equal(database.bottom, zip.bottom);
        if (width === 390) {
            assert.ok(database.top > preset.bottom);
            assert.equal(database.left, preset.left);
            assert.equal(zip.right, preset.right);
        } else {
            assert.equal(database.top, preset.top);
            assert.equal(database.bottom, preset.bottom);
        }
    }
    await page.selectOption('#preset', 'Catalog template');
    await page.locator('#fields button').filter({ hasText: 'Edit' }).first().click();
    await page.getByLabel('Minimum length').fill('2');
    await page.click('#done');
    await page.check('#generateTest');
    await page.check('#sample');
    await page.check('#split');
    await page.fill('#grantRole', 'product.editor');
    async function apply() {
        await page.click('#preview');
        await page.click('#apply');
        await page.waitForSelector('#editor');
        await page.waitForFunction(() => document.getElementById('status').textContent.includes('Applied'));
    }
    await apply();
    await page.click('#properties');
    await page.getByLabel('description', { exact: true }).fill('Catalog products');
    await page.locator('#settings button').click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    await page.click('#code .cm-content');
    await page.keyboard.press('Control+End');
    await page.keyboard.type('// Browser test');
    await page.keyboard.press('Control+s');
    await page.waitForSelector('.cm-mergeView');
    await page.click('#apply');
    await page.waitForFunction(() => document.getElementById('status').textContent.includes('Backup'));
    assert.match(readFileSync(root + '/modules/Product/module.php', 'utf8'), /Browser test/);
    await page.click('#regenerate');
    await page.click('#addField');
    await page.locator('[aria-label=Column]').last().fill('description');
    await apply();
    assert.match(readFileSync(root + '/modules/Product/Http/Records.php', 'utf8'), /description/);
    await page.click('#add');
    await page.selectOption('#kind', 'route');
    await page.fill('#name', 'products.show');
    await page.getByLabel('Group prefix (optional)').fill('/api/v1');
    await apply();
    await page.click('[data-tool="Routes"]');
    await page.getByText('products.show', { exact: true }).waitFor();
    await page.getByText('/api/v1/products/{id}', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Edit', exact: true }).click();
    await page.getByLabel('Path', { exact: true }).fill('/api/v2/products/{id}');
    await apply();
    await page.click('[data-tool="Routes"]');
    await page.getByText('/api/v2/products/{id}', { exact: true }).waitFor();
    await page.click('[data-tool="Inspector"]');
    await page.getByText('Runtime registry').waitFor();
    await page.click('[data-tool="Database"]');
    await page.getByText('No tables on the default connection.').waitFor();
    page.on('dialog', (dialog) => dialog.accept());
    await page.click('[data-tool="Commands"]');
    const command = page.locator('#panel select').first();
    for (const name of ['migrate --pretend', 'migrate', 'db:seed']) {
        await command.selectOption(name);
        const finished = page.waitForResponse(
            (res) => res.url().endsWith('/api') && res.request().postDataJSON().command === name
        );
        await page.getByRole('button', { name: 'Run', exact: true }).click();
        const result = await (await finished).json();
        assert.equal(result.exit, 0, result.output || result.error);
    }
    await page.click('[data-tool="Database"]');
    await page.getByLabel('sqlite · table').selectOption('products');
    await page.getByRole('button', { name: 'Browse records' }).click();
    await page.getByText('Example name', { exact: true }).waitFor();
    const header = page.locator('.diagramHandle').filter({ hasText: /^products$/ });
    await header.focus();
    const start = (await header.boundingBox()).x;
    await header.press('ArrowRight');
    assert.equal((await header.boundingBox()).x, start + 15);
    await page.getByRole('button', { name: 'Alter table', exact: true }).click();
    await page.fill('#oldColumn', 'name');
    await page.fill('#target', 'title');
    await page.click('#preview');
    await page.waitForSelector('#apply');
    await page.click('#cancel');
    await page.click('[data-tool="Database"]');
    await page.getByLabel('Parent table').selectOption('products');
    await page.getByText('Draft migration', { exact: true }).click();
    await page.fill('#table', 'reviews');
    await page.click('#preview');
    await page.waitForSelector('#apply');
    await page.keyboard.press('Escape');
    await page.click('[data-tool="API client"]');
    await page.getByRole('button', { name: 'Send request' }).click();
    await page.getByText('0 queries', { exact: true }).waitFor();
    await page.keyboard.press('Control+p');
    await page.fill('#find', 'Records.php');
    await page.keyboard.press('Enter');
    await page.waitForSelector('#code .cm-content');
    await page.click('#theme');
    await page.click('#files button:has-text("module.php")');
    await page.click('[data-tool="Translations"]');
    await page.getByRole('button', { name: 'Add key' }).click();
    await page.getByLabel('Key', { exact: true }).fill('title');
    await page.getByLabel('Translation', { exact: true }).fill('Catalog');
    await page.getByRole('button', { name: 'Review translation' }).click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    assert.match(readFileSync(root + '/modules/Product/lang/en.php', 'utf8'), /Catalog/);
    for (const path of ['Billing/Invoice', 'Europe/Accounting/Invoice', 'Billing/Automation']) {
        await page.click('#new');
        await page.selectOption('#preset', 'Standard');
        await page.fill('#module', path);
        if (path.startsWith('Europe')) {
            assert.equal(await page.isChecked('#qualified'), true);
            await page.getByText(/Module ID Europe_Accounting_Invoice/).waitFor();
        }
        if (path.endsWith('Automation')) {
            await page.getByText('Module information and dependencies').click();
            await page.fill('#requires', 'Invoice\nEurope_Accounting_Invoice');
        }
        await page.check('#http');
        await apply();
    }
    await page.click('[data-tool="Routes"]');
    await page.getByText('invoice.index', { exact: true }).waitFor();
    await page.getByText('europe-accounting-invoice.index', { exact: true }).waitFor();
    const laika = (...args) =>
        execFileSync('php', ['laika', ...args], {
            cwd: root,
            encoding: 'utf8',
            env: { ...process.env, APP_ENV: 'testing' },
        });
    assert.match(laika('module:make', 'Billing/Recurring/Order', '--qualified'), /Billing_Recurring_Order/);
    mkdirSync(root + '/modules/Legacy/Invoice', { recursive: true });
    writeFileSync(root + '/modules/Legacy/Invoice/module.php', '<?php return static function ($context) {};');
    await page.goto(url);
    await page.reload();
    await page.locator('[data-module="Legacy/Invoice"]').click();
    await page.click('#properties');
    await page.getByText('Review ID change to Legacy_Invoice').click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    await page.waitForFunction(() => document.querySelector('#status').textContent.includes('Applied'));
    assert.match(laika('module:list'), /Legacy_Invoice/);
    await page.locator('#modules').getByText('Product', { exact: true }).click();
    await page.waitForFunction(() => document.getElementById('title').textContent === 'Product');
    await page.click('#renameModule');
    await page.getByLabel('Module path under modules/').fill('Shop/Catalog');
    await page.getByLabel('Runtime ID', { exact: true }).fill('CatalogItem');
    await page.getByText('Preview rename', { exact: true }).click();
    await page.getByLabel('Type CatalogItem to confirm').fill('CatalogItem');
    await page.click('#apply');
    await page.getByText(/Verified CatalogItem/).waitFor();
    const identity = JSON.parse(readFileSync(root + '/modules/Shop/Catalog/module.identity.json', 'utf8'));
    assert.deepEqual(identity.aliases, ['Product']);
    assert.match(laika('migrate:status'), /CatalogItem/);
    await page.click('#regenerate');
    await page.click('#addField');
    await page.locator('[aria-label=Column]').last().fill('new_notes');
    await apply();
    await page.click('#designView');
    await page.getByText('Invoice layout', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('Invoice INV-204', { exact: true }).waitFor();
    await page.getByLabel('View name', { exact: true }).fill('invoice');
    await page.getByLabel('Optional new GET page').fill('/billing/summary');
    await page.getByLabel('Content', { exact: true }).fill('Receipt {{number}}');
    await page.locator('.viewCanvas').getByText('Receipt INV-204', { exact: true }).waitFor();
    await page.getByText('Review PHP view', { exact: true }).click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    const viewFile = root + '/modules/Shop/Catalog/Templates/invoice.php';
    assert.match(readFileSync(viewFile, 'utf8'), /Receipt/);
    assert.match(laika('route:list'), /billing\/summary/);
    assert.match(
        readFileSync(root + '/modules/Shop/Catalog/Http/ShowInvoicePage.php', 'utf8'),
        /@CatalogItem\/invoice/
    );
    await page.click('#designView');
    await page.getByLabel('Content', { exact: true }).fill('Updated {{number}}');
    await page.getByText('Review PHP view', { exact: true }).click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    assert.match(readFileSync(viewFile, 'utf8'), /Updated/);
    await page.click('[data-tool="Backups"]');
    await page.getByText('Restore now', { exact: true }).first().click();
    await page.getByText(/Recovery backup/).waitFor();
    assert.match(readFileSync(viewFile, 'utf8'), /Receipt/);
    execFileSync('git', ['add', 'modules/Shop/Catalog'], { cwd: root });
    await page.click('[data-tool="Dependencies"]');
    await page.getByLabel('Requires', { exact: true }).selectOption('Invoice');
    await page.getByText('Review requirement', { exact: true }).click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    assert.match(readFileSync(root + '/modules/Shop/Catalog/module.php', 'utf8'), /requires\('Invoice'/);
    await page.click('[data-tool="Git"]');
    await page
        .locator('.gitPatch')
        .getByText(/Invoice/)
        .first()
        .waitFor();
    await page.locator('[data-module="Shop/Catalog"]').dragTo(
        page
            .locator('#modules summary')
            .filter({ hasText: /^Billing$/ })
            .first()
    );
    await page.waitForSelector('#preferences[open]');
    assert.equal(await page.getByLabel('Module path under modules/').inputValue(), 'Billing/Catalog');
    await page.click('#done');
    await page.click('#new');
    await page.selectOption('#preset', 'Catalog template');
    await page.click('#savePreset');
    await page.getByLabel('Template name', { exact: true }).fill('Stock');
    await page.getByText('Save current settings', { exact: true }).click();
    await page.selectOption('#preset', 'saved:Stock');
    assert.equal(await page.locator('#fields tr').count(), 3);
    assert.equal(await page.inputValue('#module'), '');
    assert.deepEqual(errors, []);
    console.log('Browser checks passed');
} catch (error) {
    console.error(
        await page?.evaluate(() => [
            document.querySelector('#status')?.textContent,
            document.querySelector('#error')?.textContent,
            document.body.innerText.slice(-340),
        ])
    );
    throw error;
} finally {
    await browser?.close();
    if (server.exitCode === null) process.kill(-server.pid, 'SIGTERM');
    rmSync(root, { recursive: true, force: true });
}
