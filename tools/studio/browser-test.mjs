import { chromium, firefox, webkit } from '../editor/node_modules/playwright/index.mjs';
import { execFileSync, spawn } from 'node:child_process';

import { existsSync, cpSync, mkdtempSync, mkdirSync, rmSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, basename } from 'node:path';
import assert from 'node:assert/strict';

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
    const engine = process.argv[2] || 'chromium';
    browser = await { chromium, firefox, webkit }[engine].launch();
    page = await browser.newPage({ viewport: { width: 1400, height: 940 } });
    page.setDefaultTimeout(15000);
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('response', async (res) => {
        if (!res.ok()) errors.push(await res.text());
    });
    await page.goto(url);
    await page.waitForSelector('.cards');
    await page.click('[data-tool="Application builder"]');
    await page.getByLabel('Approval roles in order').last().fill('manager,director');
    await page.getByText('Review application', { exact: true }).click();
    await page.waitForSelector('#apply');
    assert.match(await page.locator('#diff').innerText(), /Orders/);
    await page.click('#cancel');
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
    await page.getByText('Review changes', { exact: true }).click();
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
    if (engine === 'chromium') {
        const issues = [];
        for (const name of await page
            .locator('[data-tool]')
            .evaluateAll((items) => items.map((el) => el.dataset.tool))) {
            await page.evaluate((name) => tool(name), name);
            for (const width of [390, 820, 1400]) {
                await page.setViewportSize({ width, height: 940 });
                const problems = await page.locator('#panel').evaluate((panel) => {
                    const result = [];
                    if (panel.scrollWidth > panel.clientWidth + 2)
                        result.push('Overflow ' + panel.scrollWidth + ' / ' + panel.clientWidth);
                    for (const input of panel.querySelectorAll('input,select,textarea,button')) {
                        if (
                            !input.getClientRects().length ||
                            input.getAttribute('aria-label') ||
                            input.labels?.length ||
                            input.title ||
                            input.getAttribute('aria-labelledby') ||
                            (input.tagName === 'BUTTON' && input.textContent.trim())
                        )
                            continue;
                        result.push(input.outerHTML.slice(0, 100));
                    }
                    return [...new Set(result)];
                });
                if (problems.length) issues.push({ name, width, problems });
            }
        }
        assert.deepEqual(issues, []);
    }
    await page.click('[data-tool="Query builder"]');
    await page.getByLabel('Base table').selectOption('products');
    await page.getByLabel('Presentation').selectOption('KPI');
    await page.getByText('Pin to dashboard', { exact: true }).click();
    await page.locator('.studioWidgets meter, .studioWidgets h2').first().waitFor();
    await page.click('[data-tool="Application pages"]');
    await page.getByText('Load journey simulator', { exact: true }).click();
    await page.getByText('Simulate workflow', { exact: true }).click();
    await page.getByRole('columnheader', { name: 'permission', exact: true }).waitFor();
    await page.getByLabel('Login endpoint').fill('/accounts/sign-in');
    await page.getByLabel('Publish widget').check();
    await page.getByText('Add logic step', { exact: true }).click();
    await page.getByText('Simulate dashboard', { exact: true }).click();
    await page.getByText('Access granted', { exact: true }).waitFor();
    await page.getByText('Review application module', { exact: true }).click();
    await page.waitForSelector('#apply');
    assert.match(await page.locator('#diff').innerText(), /PortalLogic/);
    await page.click('#apply');
    await page.getByText('Application module created', { exact: true }).waitFor();
    const [publicPage, privatePage] = await page.evaluate(async () => {
        const visit = (path) => api('request', { path, method: 'GET', confirm: 'request', html: true });
        return [await visit('/overview/account'), await visit('/overview')];
    });
    assert.equal(publicPage.status, 200, publicPage.exception || publicPage.body.slice(0, 200));
    assert.match(publicPage.body, /Overview/);
    assert.match(publicPage.body, /accounts\/sign-in/);
    assert.ok([302, 303, 401, 403].includes(privatePage.status), String(privatePage.status));
    await page.click('[data-tool="Live dashboard"]');
    await page.locator('.studioWidgets').getByText('Remove', { exact: true }).click();
    await page.getByText('Pin a query to add the first widget.').waitFor();
    await page.click('[data-tool="Release preparation"]');
    await page.getByText('Run readiness checks', { exact: true }).click();
    await page.getByText('Build release ZIP', { exact: true }).waitFor();
    await page.click('[data-tool="Database"]');
    await page.getByLabel('sqlite · table').selectOption('products');
    await page.getByRole('button', { name: 'Browse records' }).click();
    await page.getByText('Example name', { exact: true }).waitFor();
    const header = page.locator('.diagramHandle').filter({ hasText: /^products$/ });
    await header.focus();
    const start = (await header.boundingBox()).x;
    await header.press('ArrowRight');
    assert.equal((await header.boundingBox()).x, start + 15);
    // Exercise the MySQL relationship controls without mutating the SQLite fixture.
    await page.evaluate(() => {
        const host = document.createElement('section');
        host.id = 'mysql-demo';
        document.querySelector('#panel').prepend(host);
        const id = { name: 'id', sql: 'bigint' };
        schemaTools(
            host,
            {
                driver: 'mysql',
                tables: {
                    orders: [id, { name: 'number', sql: 'int' }, { name: 'customer_id', sql: 'bigint' }],
                    customers: [id],
                },
            },
            { value: 'Example' },
            { value: 'orders' }
        );
    });
    const fk = page.locator('#mysql-demo');
    await fk.locator('summary').click();
    await fk
        .getByText('orders.customer_id', { exact: true })
        .dragTo(fk.getByText('customers.id', { exact: true }));
    assert.equal(await fk.getByLabel('Foreign key column').inputValue(), 'customer_id');
    assert.equal(await fk.getByLabel('References table').inputValue(), 'customers');
    await fk.evaluate((el) => el.remove());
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
    for (const width of [390, 1400]) {
        await page.setViewportSize({ width, height: 940 });
        const [preview, done] = await page
            .locator('#settingsActions button')
            .evaluateAll((buttons) => buttons.map((button) => button.getBoundingClientRect().toJSON()));
        assert.equal(preview.top, done.top);
        assert.equal(preview.height, done.height);
        assert.ok(done.left - preview.right >= 8 && done.right <= width);
    }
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
    await page.getByText('Review Twig view', { exact: true }).click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    const viewFile = root + '/modules/Shop/Catalog/Templates/invoice.twig';
    assert.match(readFileSync(viewFile, 'utf8'), /Receipt/);
    await page.locator('#code .studio-twig-output').first().waitFor();
    await page.click('#validateTwig');
    await page.getByText(/Twig syntax is valid/).waitFor();
    assert.match(laika('route:list'), /billing\/summary/);
    assert.match(
        readFileSync(root + '/modules/Shop/Catalog/Http/ShowInvoicePage.php', 'utf8'),
        /@CatalogItem\/invoice/
    );
    await page.click('#designView');
    await page.getByLabel('Content', { exact: true }).fill('Updated {{number}}');
    await page.getByText('Review Twig view', { exact: true }).click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    assert.match(readFileSync(viewFile, 'utf8'), /Updated/);
    await page.click('[data-tool="Backups"]');
    await page.getByText('Restore now', { exact: true }).first().click();
    await page.getByText(/Recovery backup/).waitFor();
    assert.match(readFileSync(viewFile, 'utf8'), /Receipt/);
    execFileSync('git', ['add', 'modules/Shop/Catalog'], { cwd: root });
    await page.click('[data-tool="Dependencies"]');
    const requirement = page.getByLabel('Requires', { exact: true });
    await requirement.waitFor();
    const rects = await requirement
        .locator('../..')
        .evaluate((row) =>
            [...row.querySelectorAll('select,input,button')].map((el) => el.getBoundingClientRect().toJSON())
        );
    assert.equal(new Set(rects.map((el) => el.bottom)).size, 1);
    assert.equal(new Set(rects.map((el) => el.height)).size, 1);
    await requirement.selectOption('Invoice');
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
    await page.click('[data-tool="Templates"]');
    const destination = page.getByLabel('Destination', { exact: true });
    assert.equal(await destination.inputValue(), '@templates');
    for (const width of [390, 820, 1400]) {
        await page.setViewportSize({ width, height: 940 });
        const controls = await page
            .locator('#panel article:first-child > .bar')
            .first()
            .evaluate((row) =>
                [...row.querySelectorAll('button,select,input')].map((el) =>
                    el.getBoundingClientRect().toJSON()
                )
            );
        assert.ok(controls.every((el) => el.height === 42 && el.right <= width));
        if (width === 1400) assert.equal(new Set(controls.map((el) => el.bottom)).size, 1);
    }
    await page.getByLabel('Folder', { exact: true }).fill('admin/dark');
    await page.getByLabel('View name', { exact: true }).fill('orders');
    await page.getByText('Blank page', { exact: true }).click();
    await page.getByLabel('Insert block').selectOption('Component');
    await page.getByText('＋ Add block', { exact: true }).click();
    await page.getByLabel('Template or component').selectOption('@CatalogItem/invoice');
    await page.locator('.viewCanvas').getByText('Receipt INV-204', { exact: true }).waitFor();
    await page.getByText('Review Twig view', { exact: true }).click();
    await page.click('#apply');
    await page.getByText(/Applied project templates change/).waitFor();
    assert.match(readFileSync(root + '/templates/admin/dark/orders.twig', 'utf8'), /@CatalogItem\/invoice/);
    assert.equal(await page.getByLabel('Design', { exact: true }).inputValue(), 'admin/dark/orders');
    await page.getByLabel('View engine').selectOption('php');
    await page.getByText('Convert to PHP', { exact: true }).click();
    await page.click('#apply');
    await page.getByText('Review PHP view', { exact: true }).waitFor();
    assert.equal(existsSync(root + '/templates/admin/dark/orders.twig'), false);
    assert.match(readFileSync(root + '/templates/admin/dark/orders.php', 'utf8'), /@CatalogItem\/invoice/);
    await page.getByText('Use a saved view in a module', { exact: true }).click();
    await page.getByLabel('Saved view').selectOption('admin/dark/orders');
    await page.locator('#panel').getByLabel('Module', { exact: true }).selectOption('Shop/Catalog');
    await page.getByLabel('New signed-in GET path').fill('/dashboard/orders');
    await page.getByText('Review page', { exact: true }).click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    assert.match(
        readFileSync(root + '/modules/Shop/Catalog/Http/ShowAdminDarkOrdersPage.php', 'utf8'),
        /admin\/dark\/orders/
    );
    await page.click('[data-tool="Templates"]');
    await page.getByText('Model fields', { exact: true }).click();
    await page.getByLabel('Source model').selectOption('Shop/Catalog/Product');
    await page.locator('.viewStudio').getByLabel('name', { exact: true }).check();
    await page.getByText('Insert selected fields', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('name · Sample name', { exact: true }).waitFor();
    await page.getByText('New template set', { exact: true }).click();
    await page.getByLabel('Folder under templates/').fill('client/sky');
    await page.getByLabel('Site title').fill('Sky Studio');
    await page.getByText('Review template set', { exact: true }).click();
    await page.click('#apply');
    await page.getByText(/Applied project templates change/).waitFor();
    await page.locator('.viewCanvas').getByText('Sky Studio', { exact: true }).waitFor();
    assert.equal(await page.getByLabel('Extend layout').inputValue(), 'client/sky/layout');
    await page.getByText('Full preview', { exact: true }).click();
    const full = page.getByRole('dialog', { name: 'Full preview' });
    await full.getByText('Sky Studio', { exact: true }).waitFor();
    await full.getByText('© Sky Studio', { exact: true }).waitFor();
    await full.getByLabel('Viewport').selectOption('Mobile');
    assert.equal(await full.locator('.viewCanvas').evaluate((el) => el.style.maxWidth), '360px');
    await full.getByText('Close preview').click();
    await page.getByLabel('Design', { exact: true }).selectOption('client/sky/layout');
    await page.getByLabel('Block name').waitFor();
    assert.equal(await page.getByLabel('Header view').inputValue(), 'client/sky/components/header');
    await page.getByLabel('Insert block').selectOption('Block');
    await page.getByText('＋ Add block', { exact: true }).click();
    await page.getByLabel('Block name').fill('banner');
    await page.getByLabel('Fallback content').fill('News');
    await page.locator('.viewCanvas').getByText('News', { exact: true }).waitFor();
    await page.getByText('Review Twig view', { exact: true }).click();
    const oldBoard = await page.locator('.viewStudio').elementHandle();
    await page.click('#apply');
    await oldBoard.waitForElementState('hidden');
    await page.getByLabel('Block name').waitFor();
    await page.getByLabel('Design', { exact: true }).selectOption('client/sky/home');
    await page.getByLabel('Layout block').selectOption('banner');
    await page.getByLabel('Insert block').selectOption('Require');
    await page.getByText('＋ Add block', { exact: true }).click();
    await page.getByLabel('Template or component').selectOption('@CatalogItem/invoice');
    await page.locator('.viewCanvas').getByText('Receipt INV-204', { exact: true }).waitFor();
    assert.match(readFileSync(root + '/templates/client/sky/home.twig', 'utf8'), /record'\]\['name'\]/);
    await page.click('[data-tool="Backups"]');
    await page.locator('#panel').getByLabel('Module', { exact: true }).selectOption('@templates');
    await page
        .locator('#panel p')
        .filter({ hasText: /client\/sky\/home.twig/ })
        .first()
        .waitFor();
    await page.click('[data-tool="Visual builder"]');
    const builder = page.locator('#panel');
    await builder.getByLabel('Start with').selectOption('Support tickets');
    await builder.getByLabel('Group folder').fill('Service');
    await builder.getByLabel('New field').fill('Due date');
    await builder.getByLabel('Field type').selectOption('Date');
    await builder.getByText('Add field', { exact: true }).click();
    await builder.getByText('Validation and visibility', { exact: true }).click();
    await builder.getByLabel('Show only when').selectOption('status');
    await builder.getByLabel('Equals').fill('Pending');
    const preview = builder.locator('.screenPreview');
    await preview.getByLabel('Status').selectOption('Open');
    assert.equal(await preview.getByLabel('Due date').isVisible(), false);
    await preview.getByLabel('Status').selectOption('Pending');
    assert.equal(await preview.getByLabel('Due date').isVisible(), true);
    await builder.getByLabel('Form section').fill('Timing');
    await builder.getByLabel('Form layout').selectOption('tabs');
    await builder.getByLabel('Page layout').selectOption('client/sky/layout');
    await builder.getByText('© Sky Studio', { exact: true }).waitFor();
    await builder.getByLabel('Show records table').check();
    await builder.getByLabel('Field width').selectOption('Half');
    await builder.getByLabel('Table badge').check();
    assert.equal(await preview.locator('tbody tr').count(), 3);
    await builder.getByLabel('Preview records').selectOption('Empty');
    await preview.getByText('No records found.').waitFor();
    await builder.getByLabel('Preview records').selectOption('Example');
    await builder.getByText('API and permissions', { exact: true }).click();
    await builder.getByLabel('Reader role').fill('tickets.reader');
    await builder.getByLabel('DELETE · delete').uncheck();
    const [specFile] = await Promise.all([
        page.waitForEvent('download'),
        builder.getByText('Export OpenAPI', { exact: true }).click(),
    ]);
    const spec = JSON.parse(readFileSync(await specFile.path(), 'utf8'));
    const routes = spec.paths['/service-support-tickets'];
    assert.deepEqual(Object.keys(routes), ['get', 'post', 'put']);
    assert.equal(routes.get['x-capability'], 'service_support_tickets.view');
    assert.ok(routes.post.requestBody.content['multipart/form-data'].schema.properties.subject);

    await builder.getByLabel('Order by').selectOption('due_date');
    await builder.getByLabel('Rows per page').selectOption('10');
    await builder.getByLabel('Template above the form').selectOption('client/sky/components/header');
    await builder.locator('.screenPreview').getByText('Sky Studio', { exact: true }).waitFor();
    await builder.getByText('Review module', { exact: true }).click();
    await page.click('#apply');
    await builder.getByText('Module files saved').waitFor();
    const ticketRoot = root + '/modules/Service/SupportTickets/';
    const ticketPlan = () => JSON.parse(readFileSync(ticketRoot + 'builder.json', 'utf8'));
    assert.equal(ticketPlan().table, 'service_support_tickets');
    assert.equal(ticketPlan().screen.sort, 'due_date');
    assert.equal(ticketPlan().screen.grid, true);
    assert.equal(ticketPlan().methods.includes('delete'), false);
    assert.match(readFileSync(ticketRoot + 'module.php', 'utf8'), /tickets.reader/);
    assert.doesNotMatch(readFileSync(ticketRoot + 'Templates/index.twig', 'utf8'), />Delete</);
    assert.match(
        readFileSync(ticketRoot + 'Templates/index.twig', 'utf8'),
        /client\/sky\/components\/header/
    );
    assert.match(laika('route:list'), /service-support-tickets/);
    await page.click('[data-tool="Visual builder"]');
    await builder.getByLabel('Module to edit').selectOption('Service/SupportTickets');
    await builder.getByText('Edit Service/SupportTickets', { exact: true }).waitFor();
    assert.equal(await builder.getByLabel('Form engine').inputValue(), 'twig');
    await builder.getByLabel('Form engine').selectOption('php');
    await builder.getByLabel('Screen title').fill('Service desk');
    await builder.getByText('API and permissions', { exact: true }).click();
    await builder.getByLabel('DELETE · delete').check();
    await builder.getByLabel('Reader role').fill('service.reader');
    await builder.getByLabel('New field').fill('Internal note');
    await builder.getByText('Add field', { exact: true }).click();
    await builder.getByLabel('Template above the form').selectOption(':summary');
    await builder.locator('.screenPreview').getByText('Page 1 · 3 records', { exact: true }).waitFor();
    await builder.getByText('Review updates', { exact: true }).click();
    await page.click('#apply');
    await builder.getByText('Module files saved').waitFor();
    assert.equal(ticketPlan().fields.at(-1).name, 'internal_note');
    assert.equal(ticketPlan().screen.pageSize, 10);
    assert.equal(ticketPlan().methods.includes('delete'), true);
    assert.match(readFileSync(ticketRoot + 'module.php', 'utf8'), /service.reader/);
    assert.match(readFileSync(ticketRoot + 'Templates/index.php', 'utf8'), />Delete</);
    assert.match(readFileSync(ticketRoot + 'Templates/index.php', 'utf8'), /Service desk/);
    assert.equal(ticketPlan().screen.view, '@SupportTickets/record_summary');
    await builder.getByText('Customize summary', { exact: true }).click();
    await page.locator('.blockList').getByText('2 · Table', { exact: true }).waitFor();
    await page.click('[data-tool="Visual builder"]');
    await builder.getByLabel('Start with').selectOption('Orders');
    await builder.getByText('Execution order', { exact: true }).waitFor();
    await preview.getByText('Try create', { exact: true }).click();
    await preview.getByRole('cell', { name: 'Match', exact: true }).first().waitFor();
    assert.equal(await preview.getByLabel('Status').inputValue(), 'Pending');
    await preview.getByText('Fulfill order', { exact: true }).click();
    assert.equal(await preview.getByLabel('Status').inputValue(), 'Fulfilled');
    await builder.getByLabel('Start with').selectOption('Inventory');
    const addVisualField = async (label, type) => {
        await builder.getByLabel('New field', { exact: true }).fill(label);
        await builder.getByLabel('Field type').selectOption(type);
        await builder.getByText('Add field', { exact: true }).click();
    };
    await addVisualField('Featured', 'Checkbox');
    const available = preview.getByRole('switch', { name: 'Available' });
    const featured = preview.getByRole('checkbox', { name: 'Featured' });
    assert.ok(await available.evaluate((input) => input.offsetWidth > input.offsetHeight));
    await available.press('Space');
    assert.ok(await available.isChecked());
    assert.ok(!(await featured.isChecked()));
    await featured.check();
    await available.uncheck();
    assert.ok(await featured.isChecked());
    await addVisualField('Customer', 'Related record');
    await builder.getByLabel('Related module').selectOption('Service/SupportTickets');
    await builder.getByLabel('Display field', { exact: true }).selectOption('subject');
    await addVisualField('Total', 'Calculated amount');
    await builder.getByLabel('First value').selectOption('unit_price');
    await builder.getByLabel('Second value').selectOption('quantity');
    await preview.getByLabel('Unit price').fill('4.25');
    await preview.getByLabel('Quantity').fill('3');
    assert.equal(await preview.getByLabel('Total').inputValue(), '12.75');
    await builder.getByText('Add workflow', { exact: true }).click();
    await builder.getByLabel('If field').selectOption('quantity');
    await builder.getByLabel('Comparison').selectOption('below');
    await builder.getByLabel('Matches').fill('5');
    await builder.getByLabel('To value').selectOption('0');
    await builder.getByText('Add action button', { exact: true }).click();
    await builder.getByLabel('Button label').fill('Restock');
    await builder.getByLabel('To value').last().selectOption('1');
    await builder.getByText('Review module', { exact: true }).click();
    await page.click('#apply');
    await builder.getByText('Module files saved').waitFor();
    const inventory = JSON.parse(readFileSync(root + '/modules/Inventory/builder.json', 'utf8'));
    assert.equal(inventory.screen.rules.length, 2);
    assert.equal(inventory.fields.at(-1).formula.op, '*');
    assert.equal(inventory.fields.at(-2).references, 'service_support_tickets');
    assert.match(readFileSync(root + '/modules/Inventory/module.php', 'utf8'), /requires\('SupportTickets'/);
    await builder.getByText('Edit visually', { exact: true }).click();
    assert.equal(await builder.getByLabel('Button label').inputValue(), 'Restock');
    await builder.locator('.screenFields').getByText('Featured', { exact: true }).click();
    await builder.getByLabel('Control type').selectOption('Switch');
    assert.equal(await preview.getByRole('switch').count(), 2);
    await builder.getByLabel('Button label').fill('Mark available');
    await builder.getByText('Review updates', { exact: true }).click();
    await page.click('#apply');
    await builder.getByText('Module files saved').waitFor();
    assert.match(readFileSync(root + '/modules/Inventory/Http/Records.php', 'utf8'), /Mark available/);
    await page.click('#studioSettings');
    await page.getByLabel('Default template engine').selectOption('php');
    await page.getByText('Save settings', { exact: true }).click();
    await page.click('[data-tool="Templates"]');
    assert.equal(await page.getByLabel('View engine').inputValue(), 'php');
    await page.getByText('Blank page', { exact: true }).click();
    const addBlock = async (type) => {
        await page.getByLabel('Insert block').selectOption(type);
        await page.getByText('＋ Add block', { exact: true }).click();
    };
    await addBlock('Container');
    await addBlock('Text');
    const layers = page.locator('.blockList button');
    await layers.nth(1).dragTo(layers.first());
    await page.getByText('Up one level', { exact: true }).waitFor();
    const recordDetails = page.getByText('Record data and dependencies', { exact: true });
    await recordDetails.focus();
    if (!(await page.getByLabel('Record source').isVisible())) await recordDetails.press('Enter');
    await page.getByLabel('Record source').selectOption('Inventory');
    await page.getByText('Generate sample rows', { exact: true }).click();
    await page.getByLabel('Bind field').selectOption('product_name');
    await page.locator('.viewCanvas').getByText('product name 1', { exact: true }).waitFor();
    await addBlock('Chart');
    await page.getByLabel('Chart label field').fill('product_name');
    await page.getByLabel('Chart value field').fill('unit_price');
    await page.locator('.viewCanvas meter').first().waitFor();
    assert.equal(await page.locator('.viewCanvas meter').count(), 3);
    await page.getByText('Layer styling', { exact: true }).click();
    await page.getByLabel('Padding', { exact: true }).fill('19');
    await page.getByText('Generated source', { exact: true }).click();
    await page.locator('.viewStudio pre').filter({ hasText: 'padding:19px' }).waitFor();
    await page.getByText('Edit design JSON', { exact: true }).click();
    const json = page.getByLabel('Design JSON');
    const design = JSON.parse(await json.inputValue());
    assert.equal(design.blocks[0].children.length, 2);
    design.blocks[0].children[0].text = 'Synchronized';
    await json.fill(JSON.stringify(design));
    await page.getByText('Update canvas', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('Synchronized', { exact: true }).waitFor();
    await page.getByText('Drafts and presets', { exact: true }).click();
    await page.getByLabel('Preset name', { exact: true }).fill('Team dashboard');
    await page.getByText('Save preset', { exact: true }).click();
    await page.getByText('Blank page', { exact: true }).click();
    await page.getByLabel('Local history').selectOption({ label: 'Team dashboard' });
    await page.getByText('Restore selected', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('Synchronized', { exact: true }).waitFor();
    await addBlock('Image');
    await page.getByText('Browse images', { exact: true }).click();
    const library = page.getByRole('dialog', { name: 'Browse images' });
    await library.getByText('☆ Favorite', { exact: true }).click();
    await library.getByLabel('Favorites only').check();
    await library.getByText('/assets/core/images/sample.png', { exact: true }).click();
    await page.locator('.viewCanvas img').waitFor();
    await page.getByLabel('View name', { exact: true }).fill('Recovered');
    await page.click('[data-tool="Dashboard"]');
    await page.click('[data-tool="Templates"]');
    await page.getByText('Drafts and presets', { exact: true }).click();
    await page.getByText('Restore selected', { exact: true }).click();
    assert.equal(await page.getByLabel('View name', { exact: true }).inputValue(), 'Recovered');
    await page.locator('.viewCanvas img').waitFor();
    await page.getByText('Blank page', { exact: true }).click();
    await page.locator('.viewCanvas [data-block]').first().waitFor({ state: 'detached' });
    await addBlock('Text');
    const textBlock = page.locator('.viewCanvas [data-block="0"] p');
    await textBlock.dblclick();
    const editable = page.locator('.viewCanvas [contenteditable]');
    await editable.press('Control+a');
    await page.keyboard.insertText('Inline heading');
    assert.equal(await editable.innerText(), 'Inline heading');
    await page.locator('.viewCanvas [contenteditable]').press('Enter');
    await page.getByLabel('Content', { exact: true }).filter({ visible: true }).first().waitFor();
    assert.equal(
        await page.locator('.viewStudio').getByLabel('Content', { exact: true }).inputValue(),
        'Inline heading'
    );
    await page
        .locator('.viewCanvas')
        .getByRole('button', { name: 'Resize selected layer' })
        .press('ArrowLeft');
    await page.getByText('Layer styling', { exact: true }).click();
    assert.equal(await page.getByLabel('Width %', { exact: true }).inputValue(), '95');
    await page.getByLabel('Preview', { exact: true }).selectOption('Mobile');
    await page.getByLabel('Resize grid').selectOption('4 columns');
    await page
        .locator('.viewCanvas')
        .getByRole('button', { name: 'Resize selected layer' })
        .press('ArrowLeft');
    await page.getByText('Layer styling', { exact: true }).click();
    await page.getByLabel('Style scope').selectOption('Mobile');
    assert.equal(await page.getByLabel('Width %', { exact: true }).inputValue(), '75');
    await page.getByLabel('Font size', { exact: true }).fill('22');
    await page.waitForFunction(
        () =>
            getComputedStyle(document.querySelector('.viewCanvas').shadowRoot.querySelector('[data-block]'))
                .fontSize === '22px'
    );
    await page.getByLabel('Preview', { exact: true }).selectOption('Desktop');
    await page.waitForFunction(
        () =>
            getComputedStyle(document.querySelector('.viewCanvas').shadowRoot.querySelector('[data-block]'))
                .fontSize !== '22px'
    );
    await addBlock('Menu');
    await page.getByText('Add link', { exact: true }).click();
    await page.getByLabel('Link label').last().fill('Customers');
    await page.getByLabel('Link path').last().fill('/customers');
    await page.locator('.viewCanvas').getByText('Customers', { exact: true }).waitFor();
    await page.getByLabel('Design', { exact: true }).selectOption('client/sky/home');
    await page.locator('.viewCanvas').getByText('Sky Studio', { exact: true }).waitFor();
    await page.getByText('Template packages', { exact: true }).click();
    const [bundleFile] = await Promise.all([
        page.waitForEvent('download'),
        page.getByText('Export saved design', { exact: true }).click(),
    ]);
    const bundle = JSON.parse(readFileSync(await bundleFile.path(), 'utf8'));
    assert.equal(bundle.views.length, 4);
    await page.click('[data-tool="Database"]');
    await page.getByLabel('sqlite · table').selectOption('products');
    await page.getByText('Import into visual builder', { exact: true }).click();
    await page
        .locator('#settings')
        .getByLabel(/^name ·/i)
        .check();
    await page.getByText('Open visual builder', { exact: true }).click();
    await builder.getByText('Record pages', { exact: true }).click();
    await builder.getByText('Load preview records', { exact: true }).click();
    await preview.getByText('Example name', { exact: true }).waitFor();
    await builder.getByLabel('Design page').selectOption('detail');
    await preview.getByText(/name · Example name/).waitFor();
    await builder
        .getByLabel('Page heading', { exact: true })
        .filter({ visible: true })
        .fill('Product profile');
    await preview.getByText('Product profile', { exact: true }).waitFor();
    await builder.getByLabel('Screen title').fill('Product Directory');
    await builder.getByText('Review module', { exact: true }).click();
    await page.locator('#apply').waitFor();
    assert.doesNotMatch(await page.locator('#diff').innerText(), /Database\/Migrations/);
    await page.click('#cancel');
    await page.click('[data-tool="Media"]');
    await page.getByLabel('Library image').selectOption('/assets/core/images/sample.png');
    await page.getByText('1 × 1', { exact: true }).waitFor();
    await page.getByLabel('Save under').fill('icons/tiny.webp');
    await page.getByText('Save optimized copy', { exact: true }).click();
    await page.getByText('Saved /assets/core/studio/icons/tiny.webp', { exact: true }).waitFor();
    await page.click('[data-tool="Integrations"]');
    await page.getByLabel('Report source', { exact: true }).selectOption('Inventory');
    await page.getByText('Review scheduled job', { exact: true }).click();
    await page.locator('#apply').waitFor();
    assert.match(await page.locator('#diff').innerText(), /InventoryReport/);
    await page.click('#cancel');
    await page.getByLabel('Records module', { exact: true }).selectOption('Inventory');
    await page.getByLabel('JSON key for product_name', { exact: true }).fill('productTitle');
    await page.getByText('Review endpoint', { exact: true }).click();
    await page.locator('#apply').waitFor();
    assert.match(await page.locator('#diff').innerText(), /productTitle/);
    await page.click('#cancel');
    await page.click('[data-tool="API client"]');
    mkdirSync(root + '/modules/PreviewPage');
    writeFileSync(
        root + '/modules/PreviewPage/module.php',
        String.raw`<?php return static function ($module) {
        $module->routes(static function ($routes) {
            $routes->get('/health', static fn() => (new \App\Engine\Http\Response('<h1>Healthy</h1>'))->withContentType('text/html'));
        });
    };`
    );
    await page.getByText('Render guest GET', { exact: true }).click();
    await page
        .getByText(/200 · .*ms/)
        .first()
        .waitFor();
    await page.frameLocator('iframe[title="Guest application response"]').getByText('Healthy').waitFor();
    await page.click('[data-tool="Templates"]');
    await page.getByText('Blank page', { exact: true }).click();
    await page.getByText('Theme and breakpoints', { exact: true }).click();
    await page.getByLabel('Theme mode').selectOption('Dark');
    await addBlock('Container');
    await page.getByLabel('Container layout').selectOption('Free');
    await page.getByText('Edit children', { exact: true }).click();
    await addBlock('Text');
    await page.locator('.viewCanvas [data-block="0.0"]').waitFor();
    const movable = page.locator('.viewCanvas [data-block="0.0"]');
    await movable.scrollIntoViewIfNeeded();
    const rect = await movable.boundingBox();
    await page.mouse.move(rect.x + 7, rect.y + 5);
    await page.mouse.down();
    await page.mouse.move(rect.x + 58, rect.y + 65, { steps: 8 });
    await page.mouse.up();
    await page.waitForFunction(
        () =>
            parseFloat(
                document.querySelector('.viewCanvas').shadowRoot.querySelector('[data-block="0.0"]').style.top
            ) > 0
    );
    await page.getByText('Copy layer', { exact: true }).click();
    await page.getByText('Paste layer', { exact: true }).click();
    await page.locator('.viewCanvas [data-block="0.1"]').waitFor();
    assert.equal(
        await page.locator('.viewCanvas [data-block="0.1"]').evaluate((el) => getComputedStyle(el).position),
        'absolute'
    );
    await page.getByLabel('Hide layer', { exact: true }).check();
    await page.locator('.viewCanvas [data-block="0.1"]').waitFor({ state: 'hidden' });
    const sheet = await browser.newPage();
    await sheet.setContent(
        '<div data-table-tools data-url="/items" data-methods="get"></div><div><table><thead><tr><th>ID</th><th data-key="title">Title</th></tr></thead><tbody><tr><td>7</td><td data-cell="A,B">A,B</td></tr></tbody></table></div>'
    );
    await sheet.addScriptTag({ path: 'tools/studio/table-tools.js' });
    for (const label of ['Export CSV', 'Export Excel XML']) {
        const [exported] = await Promise.all([
            sheet.waitForEvent('download'),
            sheet.getByText(label, { exact: true }).click(),
        ]);
        const content = readFileSync(await exported.path(), 'utf8');
        assert.deepEqual(await sheet.evaluate((s) => parseRecords(s.replace(/^\uFEFF/, '')), content), [
            ['id', 'title'],
            ['7', 'A,B'],
        ]);
    }
    await sheet.setContent(
        `<form data-options='{"city":{"parent":"region","values":{"A":"West","B":"East"}},"items":{"columns":["title","amount"]}}'><select name="region"><option>West</option><option>East</option></select><select name="city"><option></option><option>A</option><option>B</option></select><label>Lines<input name="items"></label></form>`
    );
    await sheet.addScriptTag({ path: 'tools/studio/field-options.js' });
    assert.equal(await sheet.locator('[name="city"] option').last().isDisabled(), true);
    await sheet.locator('[name="region"]').selectOption('East');
    assert.equal(await sheet.locator('[name="city"] option').last().isDisabled(), false);
    await sheet.getByText('Add row').click();
    await sheet.getByLabel('title 1').fill('Book');
    assert.deepEqual(JSON.parse(await sheet.locator('[name="items"]').inputValue()), [
        { title: 'Book', amount: '' },
    ]);
    await sheet.close();
    mkdirSync(root + '/tools/studio-extensions', { recursive: true });
    writeFileSync(
        root + '/tools/studio-extensions/example.json',
        JSON.stringify({
            version: 2,
            type: 'module',
            title: 'Authors',
            items: [{ type: 'Email', label: 'Contact' }],
        })
    );
    await page.click('[data-tool="Extensions"]');
    await page.getByText('Open starter', { exact: true }).click();
    assert.equal(await builder.getByLabel('Screen title').inputValue(), 'Authors');
    await builder.getByText('Drafts and presets', { exact: true }).click();
    await builder.getByLabel('Shared draft name').fill('Team example');
    await builder.getByText('Share snapshot', { exact: true }).click();
    await builder.getByLabel('Project drafts').locator('option').first().waitFor({ state: 'attached' });
    await builder.getByLabel('Screen title').fill('Modified');
    await builder.getByText('Load snapshot', { exact: true }).click();
    await page.waitForFunction(() =>
        [...document.querySelectorAll('#panel input')].some((i) => i.value === 'Authors')
    );
    await page.click('[data-tool="Project settings"]');
    await builder.getByLabel('Default module folder').fill('Billing');
    await builder.getByLabel('Default form layout').selectOption('steps');
    await builder.getByText('Save project defaults', { exact: true }).click();
    await page.getByText('Saved defaults for this checkout.', { exact: true }).waitFor();
    await page.click('[data-tool="Visual builder"]');
    assert.equal(await builder.getByLabel('Group folder').inputValue(), 'Billing');
    assert.equal(await builder.getByLabel('Form layout').inputValue(), 'steps');
    await page.click('[data-tool="Workflow runs"]');
    await builder.getByText('Refresh', { exact: true }).waitFor();
    await page.click('[data-tool="Backups"]');
    await builder.getByLabel('Module', { exact: true }).selectOption('@templates');
    await builder.getByLabel('Timeline file').selectOption('client/sky/layout.twig');
    await builder.getByLabel('Compare snapshot').locator('option').first().waitFor({ state: 'attached' });
    await builder.getByText('Compare versions', { exact: true }).click();
    await page.getByText('Close comparison', { exact: true }).click();
    for (const width of [390, 820, 1400]) {
        await page.setViewportSize({ width, height: 940 });
        await page.click('[data-tool="Extensions"]');
        await builder.getByText('Open starter', { exact: true }).waitFor();
        assert.equal(await builder.evaluate((el) => el.scrollWidth <= el.clientWidth + 1), true);
    }
    await page.click('[data-tool="Documentation"]');
    await builder.getByText('Download Markdown', { exact: true }).waitFor();
    await builder.getByLabel('Module', { exact: true }).selectOption('Service/SupportTickets');
    await builder.locator('pre').filter({ hasText: 'internal_note' }).waitFor();
    await page.click('[data-tool="Permissions"]');
    await builder.getByLabel('New role name').fill('studio.reviewer');
    await builder.locator('table input[type=checkbox]').first().check();
    await builder.getByLabel('Module', { exact: true }).selectOption('Inventory');
    await builder.getByText('Review role grants', { exact: true }).click();
    await page.click('#apply');
    await builder
        .getByLabel('Source role')
        .locator('option[value="studio.reviewer"]')
        .waitFor({ state: 'attached' });
    await builder.getByLabel('Edit existing role').check();
    await builder.getByLabel('Source role').selectOption('studio.reviewer');
    await builder.locator('table input[type=checkbox]').first().uncheck();
    await builder.locator('table input[type=checkbox]').nth(1).check();
    await builder.getByText('Review role grants', { exact: true }).click();
    await page.waitForSelector('#apply');
    await page.keyboard.press('Escape');
    await page.click('[data-tool="Dependencies"]');
    await builder.getByText(/^Impact of changing/).waitFor();
    await page.click('[data-tool="API client"]');
    await builder.getByText('Send request', { exact: true }).click();
    await builder.getByText(/Peak memory/).waitFor();
    await page.click('[data-tool="Test studio"]');
    await builder.getByLabel('Label or text').fill('Healthy');
    await builder.getByText('Run guest check', { exact: true }).click();
    await builder.getByText(/Passed · HTTP 200/).waitFor();
    await builder.getByLabel('Test type').selectOption('Workflow');
    await builder.getByLabel('Label or text').first().fill('Approve');
    await builder.getByLabel('Label or text').last().fill('Approved');
    const [scenario] = await Promise.all([
        page.waitForEvent('download'),
        builder.getByText('Download browser test', { exact: true }).click(),
    ]);
    const scenarioPath = await scenario.path();
    assert.match(readFileSync(scenarioPath, 'utf8'), /Approved/);
    execFileSync(process.execPath, ['--check', '--input-type=module'], { input: readFileSync(scenarioPath) });
    await page.click('[data-tool="Documents"]');
    await builder.getByLabel('Document type').selectOption('Report');
    await builder.getByText('Preview document', { exact: true }).click();
    await builder.getByText('Subscription', { exact: true }).waitFor();
    await builder.getByText('Review project template', { exact: true }).click();
    await page.waitForSelector('#apply');
    await page.click('#cancel');
    await page.click('[data-tool="Operations"]');
    await builder.getByLabel('Samples', { exact: true }).selectOption('1');
    await builder.getByText('Profile requests', { exact: true }).click();
    await builder.getByText(/median .*p95/).waitFor();
    await page.click('[data-tool="Integrations"]');
    await builder.getByText('Preview mapping', { exact: true }).click();
    await builder.getByRole('cell', { name: 'Example', exact: true }).first().waitFor();
    await page.click('[data-tool="Visual builder"]');
    await builder.getByLabel('Start with').selectOption('Quotations');
    await builder.getByText('Review module', { exact: true }).first().click();
    await page.waitForSelector('#apply');
    await page.click('#cancel');
    if (engine === 'chromium') {
        const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8' }).trim();
        git('config', 'user.name', 'Studio Fixture');
        git('config', 'user.email', 'studio@example.invalid');
        git('config', 'commit.gpgSign', 'false');
        git('add', 'modules/Reports/Overview');
        git('commit', '-qm', 'Fixture');
        const one = 'modules/Reports/Overview/module.php',
            two = 'modules/Reports/Overview/Http/Portal.php';
        for (const path of [one, two])
            writeFileSync(root + '/' + path, readFileSync(root + '/' + path, 'utf8') + '\n// Local change\n');
        git('add', two);
        const result = await page.evaluate(async (one) => {
            const data = { module: 'Reports/Overview', selected: [one], message: 'Review product metadata' };
            const { apply } = await api('selectCommit', data);
            return api('selectCommit', { ...data, apply });
        }, one);
        assert.match(result.output, /Review product metadata/);
        assert.equal(git('diff', '--cached', '--name-only'), two);
        assert.equal(git('show', '--format=', '--name-only', 'HEAD'), one);
        await page.evaluate(async () => {
            await openModule('Reports/Overview', 'module.php', 0, true);
            code.value += '\n// Browser draft';
        });
        await page.reload();
        await page.waitForSelector('.cards');
        assert.ok(
            await page.evaluate(async () => {
                await openModule('Reports/Overview', 'module.php');
                return code.value.endsWith('// Browser draft');
            })
        );
    }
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
