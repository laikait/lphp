import { chromium, firefox, webkit } from '../editor/node_modules/playwright/index.mjs';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { studioFixture } from './browser-fixture.mjs';

const { root, url, close } = await studioFixture();
let browser, page;
try {
    const engine = process.argv[2] || 'chromium';
    browser = await { chromium, firefox, webkit }[engine].launch();
    page = await browser.newPage({ viewport: { width: 1400, height: 940 } });
    page.setDefaultTimeout(15000);
    const errors = [];
    async function assertAligned(...controls) {
        const rects = await Promise.all(controls.map((control) => control.boundingBox()));
        for (const [i, rect] of rects.entries()) {
            assert.ok(rect && rect.width && rect.height, 'Expected visible control ' + controls[i]);
            assert.ok(Math.abs(rect.y - rects[0].y) < 1, 'Top edge of ' + controls[i]);
            assert.ok(Math.abs(rect.height - rects[0].height) < 1, 'Height of ' + controls[i]);
            if (i) assert.ok(rect.x >= rects[i - 1].x + rects[i - 1].width + 5, 'Gap before ' + controls[i]);
        }
    }
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('response', async (res) => {
        if (!res.ok()) errors.push(await res.text());
    });
    await page.goto(url);
    await page.waitForSelector('.cards');
    await page.click('#sidebarToggle');
    assert.equal(await page.locator('aside').isVisible(), false);
    await page.click('#studioSettings');
    await page.getByLabel('Studio accent').selectOption('Forest');
    await page.getByLabel('Interface density').selectOption('Compact');
    await page.getByText('Save settings', { exact: true }).click();
    await page.reload();
    await page.waitForSelector('.cards');
    assert.equal(await page.locator('html').getAttribute('data-accent'), 'Forest');
    assert.equal(await page.locator('html').getAttribute('data-density'), 'Compact');
    assert.equal(await page.locator('aside').isVisible(), false);
    await page.click('#sidebarToggle');
    await page.click('#studioSettings');
    await page.getByLabel('Studio accent').selectOption('Indigo');
    await page.getByLabel('Interface density').selectOption('Comfortable');
    await page.getByText('Save settings', { exact: true }).click();
    await page.evaluate(() => {
        const host = article('Table fixture');
        host.id = 'tableFixture';
        grid(
            host,
            Array.from({ length: 27 }, (_, i) => ({
                Item: 'Item ' + (27 - i),
                Note: 'Hidden ' + i,
                Action: node('button', 'Edit'),
            }))
        );
    });
    const fixture = page.locator('#tableFixture');
    await fixture.getByRole('button', { name: 'Item', exact: true }).click();
    assert.equal(await fixture.locator('tbody tr').count(), 25);
    assert.equal(await fixture.locator('tbody tr').first().locator('td').nth(1).innerText(), 'Item 1');
    await fixture.getByText('Columns', { exact: true }).click();
    await fixture.getByLabel('Show column Note').uncheck();
    await fixture.getByLabel('Select row 27', { exact: true }).check();
    await fixture.getByLabel('Next results page').click();
    await fixture.getByLabel('Select page').check();
    const selection = page.waitForEvent('download');
    await fixture.getByText('Export selected').click();
    const exported = JSON.parse(readFileSync(await (await selection).path(), 'utf8'));
    assert.deepEqual(exported, [{ Item: 'Item 1' }, { Item: 'Item 26' }, { Item: 'Item 27' }]);
    await fixture.getByLabel('Filter entries').fill('Item 5');
    assert.equal(await fixture.getByText('Export selected').isVisible(), false);
    await fixture.evaluate((el) => el.remove());
    await page.click('[data-tool="Application builder"]');
    await page.getByText('Test application', { exact: true }).click();
    const sandbox = page
        .locator('section')
        .filter({ has: page.getByText('Application sandbox', { exact: true }) })
        .last();
    await sandbox.getByLabel('Validate writes in SQLite').check();
    await sandbox.getByLabel('Full name', { exact: true }).fill('Sample buyer');
    await sandbox.getByText('Add test record', { exact: true }).click();
    await sandbox.getByText(/Temporary SQLite checks passed/).waitFor();
    await sandbox.getByLabel('Test access').selectOption('Reader');
    assert.equal(await sandbox.getByText('Add test record', { exact: true }).count(), 0);
    assert.match(await sandbox.innerText(), /Sample buyer/);
    await sandbox.getByText('Close sandbox', { exact: true }).click();
    await page.getByText('Application wizard', { exact: true }).click();
    page.once('dialog', (d) => d.accept());
    await page.getByText('Build linked screens', { exact: true }).click();
    await page.getByText('2 modules · 1 record link', { exact: true }).waitFor();
    await page.getByText('Undo across builders', { exact: true }).click();
    assert.equal(await page.getByLabel('Module name', { exact: true }).first().inputValue(), 'Contacts');
    await page.getByText('Redo across builders', { exact: true }).click();
    assert.equal(await page.getByLabel('Module name', { exact: true }).first().inputValue(), 'Customers');
    await page.getByLabel('Approval roles in order').last().fill('manager,director');
    await page.getByText('Review application', { exact: true }).click();
    await page.waitForSelector('#apply');
    assert.match(await page.locator('#diff').innerText(), /Orders/);
    await page.click('#cancel');
    page.once('dialog', (d) => d.accept());
    await page.getByText('Billing starter', { exact: true }).click();
    const billingFolder = page.getByLabel('Application folder', { exact: true });
    await billingFolder.fill('Store/Billing');
    assert.equal(
        await page.getByLabel('Overview access role').inputValue(),
        'store_billing_customers.editor'
    );
    await billingFolder.fill('Billing');
    await page.getByText('Review application', { exact: true }).click();
    await page.waitForSelector('#apply');
    assert.match(await page.locator('#diff').innerText(), /Payments/);
    await page.click('#cancel');
    page.once('dialog', (d) => d.accept());
    await page.getByRole('button', { name: 'Service desk starter' }).click();
    await page.getByText('3 modules · 2 record links', { exact: true }).waitFor();
    await page.getByText('Review application', { exact: true }).click();
    await page.locator('#apply').waitFor();
    assert.match(await page.locator('#diff').innerText(), /Appointments/);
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
    await page.click('#wizardToggle');
    await page.click('#wizardNext');
    assert.equal(await page.locator('#module').getAttribute('aria-invalid'), 'true');
    await page.selectOption('#preset', 'Catalog template');
    await page.fill('#module', 'Billing/Invoice');
    await page.click('#wizardNext');
    await page.click('#wizardNext');
    const firstColumn = page.locator('#fields tr').first();
    await firstColumn.getByLabel('Type', { exact: true }).selectOption('bigInteger');
    await firstColumn.getByLabel('Referenced table').fill('customers');
    await page.click('#wizardNext');
    assert.match(await page.locator('#planBody').innerText(), /customers.id/);
    await page.click('#wizardBack');
    await page.click('#wizardToggle');
    await page.selectOption('#preset', 'Standard');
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
    await page.getByText('Command line', { exact: true }).click();
    const terminal = page.getByLabel('php laika', { exact: true });
    await terminal.fill('migrate:sta');
    await terminal.press('Tab');
    assert.equal(await terminal.inputValue(), 'migrate:status');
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
                    for (const row of panel.querySelectorAll('.bar:has(> label), .actionGroup')) {
                        const controls = row.querySelectorAll(
                            ':scope > button, :scope > .actionGroup > button, :scope > label.option, ' +
                                ':scope > label > :is(select, input:not([type=checkbox]))'
                        );
                        let previous;
                        for (const control of controls) {
                            const rect = control.getBoundingClientRect();
                            if (!rect.width || !rect.height) continue;
                            if (previous && rect.top < previous.bottom && rect.bottom > previous.top) {
                                if (Math.abs(rect.bottom - previous.bottom) > 1)
                                    result.push('Misaligned row · ' + row.innerText.slice(0, 90));
                            }
                            previous = rect;
                        }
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
    await page.getByLabel('Presentation').selectOption('Line');
    await page.getByText('Run query', { exact: true }).click();
    await page.locator('#panel svg[role="img"] circle').first().waitFor();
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
    await page.getByLabel('Iterations', { exact: true }).fill('3');
    await page.getByLabel('Run when', { exact: true }).selectOption({ index: 1 });
    await page.getByLabel('Equals text', { exact: true }).fill('1');
    await page.getByText('Simulate dashboard', { exact: true }).click();
    await page.getByText('Access granted', { exact: true }).waitFor();
    await page.getByLabel('Application viewport').selectOption('Phone');
    await page.getByText('Preview guest', { exact: true }).click();
    await page
        .frameLocator('iframe[title="Application page preview"]')
        .getByText('Login', { exact: true })
        .waitFor();
    assert.equal(await page.locator('.applicationFrame').evaluate((el) => el.style.width), '390px');
    await page.getByText('Preview member', { exact: true }).click();
    await page
        .frameLocator('iframe[title="Application page preview"]')
        .getByText('Account', { exact: true })
        .waitFor();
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
    await page.click('[data-tool="Application pages"]');
    await page.getByLabel('Edit published page').selectOption('Reports/Overview');
    await page.waitForFunction(
        () =>
            document.querySelector('input[value="Overview"]') ||
            [...document.querySelectorAll('#panel input')].some((x) => x.value === 'Overview')
    );
    assert.equal(await page.getByLabel('Publish widget').count(), 1);
    assert.ok(await page.getByLabel('Publish widget').isChecked());
    await page.getByLabel('Page title', { exact: true }).fill('Overview edited');
    await page.click('#pinBuilder');
    await page.click('[data-tool="Projects"]');
    await page.getByText('Application projects', { exact: true }).waitFor();
    await page.locator('#pinnedTools button').first().click();
    assert.equal(await page.getByLabel('Page title', { exact: true }).inputValue(), 'Overview edited');
    await page.getByLabel('Unpin Application pages').click();
    await page.getByText('Review application module', { exact: true }).click();
    await page.waitForSelector('#apply');
    await page.click('#apply');
    await page.getByText('Application module updated', { exact: true }).waitFor();
    await page.click('[data-tool="Versions"]');
    await page.getByLabel('Source directory').selectOption('Reports/Overview');
    await page.getByLabel('Snapshot name').fill('Checkpoint');
    await page.getByText('Capture version', { exact: true }).click();
    await page.getByText('Checkpoint', { exact: true }).waitFor();
    await page.getByText('Review notes', { exact: true }).click();
    await page.getByLabel('Reviewer name').fill('Morgan');
    await page.getByLabel('Review comment').fill('Verify date formats');
    await page.getByText('Post review note', { exact: true }).click();
    await page.getByText(/Comment · Morgan/).click();
    await page.getByText('Verify date formats', { exact: true }).waitFor();
    await page.click('[data-tool="Live dashboard"]');
    await page.locator('.studioWidgets').getByText('Remove', { exact: true }).click();
    await page.getByText('Pin a query to add the first widget.').waitFor();
    await page.click('[data-tool="Release preparation"]');
    await page.getByText('Check entire project', { exact: true }).click();
    await page.getByText('Download checks', { exact: true }).waitFor();
    await page.getByText('Target runtime compatibility', { exact: true }).click();
    const [probe] = await Promise.all([
        page.waitForEvent('download'),
        page.getByText('Download runtime probe', { exact: true }).click(),
    ]);
    const report = execFileSync('php', [await probe.path()]);
    await page
        .getByLabel('Target runtime JSON')
        .setInputFiles({ name: 'runtime.json', mimeType: 'application/json', buffer: report });
    await page.getByText('Compare target', { exact: true }).click();
    await page.getByText('Base requirements met', { exact: true }).waitFor();
    await page.getByText('Performance budgets', { exact: true }).click();
    await page.getByLabel('Query budget', { exact: true }).fill('100');
    await page.getByLabel('Required config files').fill('database.php');
    await page.getByText('Save release profile', { exact: true }).click();
    await page.getByText('Saved local checks and deployment settings.').waitFor();
    await page.getByLabel('Required config files').fill('');
    await page.getByText('Load release profile', { exact: true }).click();
    await page.waitForFunction(() =>
        [...document.querySelectorAll('#panel input')].some((el) => el.value === 'database.php')
    );
    await page.getByLabel('Guest smoke checks').fill('/studio-missing-check=404');
    await page.getByText('Run readiness checks', { exact: true }).click();
    await page.getByText('Expected 404 · received 404').waitFor();
    await page.getByText('Build release ZIP', { exact: true }).waitFor();
    await page.click('[data-tool="Config manager"]');
    const createConfig = page.getByRole('button', { name: 'Create config', exact: true });
    const reloadConfig = page.getByRole('button', { name: 'Reload config', exact: true });
    await createConfig.waitFor();
    for (const width of [390, 990, 1400]) {
        await page.setViewportSize({ width, height: 940 });
        await assertAligned(createConfig, reloadConfig);
    }
    await assertAligned(page.getByLabel('New config file'), createConfig, reloadConfig);
    await page.getByLabel('New config file').fill('features.txt');
    await createConfig.click();
    assert.equal(await page.getByLabel('New config file').getAttribute('aria-invalid'), 'true');
    await page.getByLabel('New config file').fill('features.php');
    await page.getByText('Create config', { exact: true }).click();
    await page.getByText('Apply configuration', { exact: true }).click();
    await page.getByText('Saved config/features.php', { exact: true }).waitFor();
    await page.getByText('Add setting', { exact: true }).click();
    await page.getByLabel('Setting name').fill('enabled');
    await page.getByLabel('Value type', { exact: true }).selectOption('boolean');
    await page.getByLabel('Boolean value').selectOption('true');
    await page.getByText('Review setting', { exact: true }).click();
    await page.getByText('Apply configuration', { exact: true }).click();
    await page.locator('#panel td').getByText('enabled', { exact: true }).waitFor();
    assert.match(readFileSync(root + '/config/features.php', 'utf8'), /'enabled' => true/);
    await page.locator('#panel tr').filter({ hasText: 'enabled' }).getByText('Edit', { exact: true }).click();
    await page.getByLabel('Boolean value').selectOption('false');
    await page.getByText('Queue value', { exact: true }).click();
    await page.getByText('Review batch (1)', { exact: true }).click();
    await page.getByText('Apply configuration', { exact: true }).click();
    await page.locator('#panel td').getByText('false', { exact: true }).waitFor();
    await page.click('[data-tool="Environment manager"]');
    await page.getByText('New variable', { exact: true }).click();
    await page.getByLabel('Variable name', { exact: true }).fill('STUDIO_EXAMPLE');
    await page.getByLabel('Replacement value', { exact: true }).fill('private-sample');
    await page.getByText('Review variable', { exact: true }).click();
    await page.getByText('Updated .env', { exact: true }).waitFor();
    assert.match(readFileSync(root + '/.env', 'utf8'), /STUDIO_EXAMPLE="private-sample"/);
    assert.ok(!(await page.locator('#panel').textContent()).includes('private-sample'));
    await page.click('[data-tool="Database"]');
    await page.getByLabel('sqlite · table').selectOption('products');
    await page.getByRole('button', { name: 'Browse records' }).click();
    await page.getByText('Example name', { exact: true }).waitFor();
    const productCard = page
        .locator('.diagramTable')
        .filter({ has: page.locator('.diagramHandle', { hasText: /^products$/ }) });
    await productCard.getByText('name', { exact: true }).dragTo(productCard.getByText('id', { exact: true }));
    assert.equal(await page.getByLabel('Connect column', { exact: true }).inputValue(), 'products.name');
    assert.equal(await page.getByLabel('Connect to ID', { exact: true }).inputValue(), 'products.id');
    assert.ok(await page.getByRole('button', { name: 'Review connection', exact: true }).isDisabled());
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
    await page.click('#simulateMigration');
    await page.locator('#settings pre').first().filter({ hasText: 'title' }).waitFor();
    await page.click('#done');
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
    await page.waitForFunction(() => document.getElementById('path').textContent === 'module.php');
    const originalBuffer = await page.evaluate(() => code.value);
    await page.evaluate(() => (code.value = 'start\n<<<<<<< HEAD\none\n=======\ntwo\n>>>>>>> other\nend'));
    await page.getByText('Resolve markers', { exact: true }).click();
    await page.getByLabel('Resolution 1').selectOption('Both');
    await page.getByText('Update editor buffer', { exact: true }).click();
    assert.equal(await page.evaluate(() => code.value), 'start\none\ntwo\nend');
    await page.evaluate((source) => (code.value = source), originalBuffer);
    await page.getByText('Snippets', { exact: true }).click();
    await page.getByLabel('Snippet name').fill('sampleLabel');
    await page.getByLabel('Snippet source').fill('Sample code');
    await page.getByText('Save snippet', { exact: true }).click();
    await page.getByText('sampleLabel', { exact: true }).waitFor();
    await page.click('#done');
    await page.click('[data-tool="Translations"]');
    await page.getByRole('button', { name: 'Add key' }).click();
    await page.getByLabel('Key', { exact: true }).fill('title');
    await page.getByLabel('Translation', { exact: true }).fill('Catalog');
    await page.getByText('Compare translations', { exact: true }).click();
    await page.getByText('Missing reference', { exact: true }).waitFor();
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
    await page.waitForSelector('#preferences[open]');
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
    await page.getByLabel('Layout & routing', { exact: true }).click();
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
    const iconScope = page.locator('.designHeader .designIcon, .designerReady .designIcon');
    assert.ok(
        await iconScope.evaluateAll(
            (controls) =>
                controls.length >= 20 &&
                controls.every(
                    (control) =>
                        control.getAttribute('aria-label') &&
                        control.querySelector('svg[aria-hidden="true"] path')?.getAttribute('d')
                )
        )
    );
    const tablet = page.getByRole('button', { name: 'Preview tablet', exact: true });
    await tablet.focus();
    await page.locator('.designTooltip').filter({ hasText: 'Preview tablet' }).waitFor();
    await tablet.press('Enter');
    assert.equal(await tablet.getAttribute('aria-pressed'), 'true');
    assert.equal(await page.locator('.artboard .viewCanvas').getAttribute('data-device'), 'Tablet');
    await page.getByRole('button', { name: 'Preview desktop', exact: true }).click();
    assert.equal(await tablet.getAttribute('aria-pressed'), 'false');
    const firstLayer = page.locator('.blockList [data-path="0"]');
    const secondLayer = page.locator('.blockList [data-path="1"]');
    await firstLayer.click();
    await page.getByText('Shared sections and logic', { exact: true }).click();
    await page.getByLabel('Library name', { exact: true }).fill('Hero example');
    await page.getByRole('button', { name: 'Save section', exact: true }).click();
    await page.waitForFunction(() =>
        document
            .querySelector('[aria-label="Saved version"]')
            ?.selectedOptions[0]?.text.includes('Hero example')
    );
    await page.getByText('Shared sections and logic', { exact: true }).click();
    await secondLayer.click({ modifiers: ['Shift'] });
    await page.getByRole('button', { name: 'Group selected layers' }).click();
    const fold = page.getByRole('button', { name: 'Toggle children of 1', exact: true });
    await fold.click();
    assert.equal(await page.locator('.blockList [data-path="0.1"]').count(), 0);
    await fold.click();
    await page.locator('.blockList [data-path="0.1"]').waitFor();
    await page.getByRole('button', { name: 'Ungroup', exact: true }).click();
    await firstLayer.click();
    await page.getByRole('button', { name: 'Quick styling', exact: true }).click();
    await page.getByLabel('Quick Size', { exact: true }).fill('25');
    await page.waitForFunction(
        () =>
            getComputedStyle(
                document.querySelector('.viewCanvas').shadowRoot.querySelector('[data-block="0"]')
            ).fontSize === '25px'
    );
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    const checks = page.getByText('Responsive regression checks', { exact: true });
    await checks.focus();
    await checks.press('Enter');
    await page.getByText('Save layout baseline', { exact: true }).click();
    await page.getByText('Layout baseline saved', { exact: true }).waitFor();
    await page.getByText('Layer styling', { exact: true }).click();
    await page.getByText('Edge spacing', { exact: true }).click();
    await page.getByLabel('padding left', { exact: true }).fill('28');
    await page.waitForFunction(
        () =>
            getComputedStyle(
                document.querySelector('.viewCanvas').shadowRoot.querySelector('[data-block="0"]')
            ).paddingLeft === '28px'
    );
    await page.getByText('Check responsive layout', { exact: true }).click();
    await page.getByText(/^[1-9][0-9]* changed layer measurements/).waitFor();
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await page.getByText('Check responsive layout', { exact: true }).click();
    await page.getByText('0 changed layer measurements', { exact: true }).waitFor();
    await page.getByLabel('Template navigator', { exact: true }).click();
    const navDialog = page.getByRole('dialog', { name: 'Template navigator' });
    await navDialog.getByLabel('Filter templates').fill('@CatalogItem/invoice');
    await navDialog.getByText('Insert linked', { exact: true }).click();
    await page.getByText('Edit linked original', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await firstLayer.click();
    const stage = page.locator('.artboard');
    const originalStage = await stage.boundingBox();
    for (const side of ['layers', 'inspector']) {
        const grip = page.getByRole('separator', { name: 'Resize ' + side + ' panel' });
        await grip.press(side === 'layers' ? 'ArrowRight' : 'ArrowLeft');
        assert.equal((await stage.boundingBox()).width, originalStage.width - 8);
        await grip.dblclick();
        assert.equal((await stage.boundingBox()).width, originalStage.width);
    }
    const nestedRow = page.locator('.blockList [data-path="2.0.0"]');
    await nestedRow.click();
    await page.locator('.viewCanvas [data-block="2.0.0"].chosen').waitFor();
    await page.getByLabel('Content', { exact: true }).fill('Total due');
    assert.equal(await nestedRow.getAttribute('data-caption'), 'Total due');
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await page.locator('.blockList [data-path="0"]').click();
    await page.getByLabel('Content', { exact: true }).fill('From ');
    await page.getByLabel('Insert binding into Content').focus();
    await page.getByLabel('Insert binding into Content').selectOption('customer.name');
    await page.locator('.viewCanvas').getByText('From Northwind Studio', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await page.locator('.viewCanvas').getByText('Invoice INV-204', { exact: true }).waitFor();
    const toggleLayers = page.getByLabel('Toggle layers panel');
    await toggleLayers.click();
    assert.ok((await stage.boundingBox()).width > originalStage.width);
    await toggleLayers.click();
    assert.ok((await stage.boundingBox()).y < 400);
    await page.getByLabel('Zoom', { exact: true }).selectOption('75%');
    await page.getByLabel('Zoom', { exact: true }).selectOption('100%');
    await page.getByLabel('Find a block', { exact: true }).fill('Image');
    async function dragLayer(source, target) {
        // WebKit can coalesce the last pointer moves. Wait for the real insertion marker.
        await source.hover();
        await page.mouse.down();
        try {
            await target.hover({ force: true });
            const rect = await target.boundingBox();
            await page.mouse.move(rect.x + rect.width / 2 + 2, rect.y + rect.height / 2);
            await target.and(page.locator('[data-drop]')).waitFor();
        } finally {
            await page.mouse.up();
        }
    }
    await dragLayer(
        page.getByRole('button', { name: 'Insert Image', exact: true }),
        page.locator('.blockList button').first()
    );
    await page.getByLabel('Find a block', { exact: true }).fill('');
    await page
        .locator('.blockList')
        .getByText(/· Image/)
        .waitFor();
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await page.getByText('Page sections', { exact: true }).click();
    await page.getByRole('button', { name: 'Insert Hero', exact: true }).click();
    await page.locator('.viewCanvas').getByText('A new page', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await page.getByText('Page sections', { exact: true }).click();
    await page.getByLabel('Import layers', { exact: true }).click();
    await page
        .getByLabel('Markup to import')
        .fill('<h1>Hi <?= $customer["name"] ?></h1><p>Amount {{total}}</p>');
    await page.getByText('Inspect layers', { exact: true }).click();
    await page.getByText('Replace selected layer', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('Hi Northwind Studio', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await page.locator('.viewCanvas').getByText('Invoice INV-204', { exact: true }).waitFor();
    await page.getByLabel('Folder', { exact: true }).fill('admin/dark');
    await page.getByLabel('View name', { exact: true }).fill('orders');
    await page.getByText('Blank page', { exact: true }).click();
    await page.getByText('Linked components', { exact: true }).click();
    await page.getByLabel('Component source', { exact: true }).selectOption('Modules');
    await page.getByLabel('Search templates and modules').fill('CatalogItem/invoice');
    await page.locator('.linkedResults button').first().click();
    await page.locator('.viewCanvas').getByText('Receipt INV-204', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Undo', exact: true }).first().click();
    await page.getByText('Linked components', { exact: true }).click();
    await page.getByLabel('Insert block').selectOption('Component');
    await page.getByRole('button', { name: 'Add block', exact: true }).click();
    await page.getByLabel('Template or component').selectOption('@CatalogItem/invoice');
    await page.locator('.viewCanvas').getByText('Receipt INV-204', { exact: true }).waitFor();
    await page.getByText('Component properties', { exact: true }).click();
    await page.getByText('Add property', { exact: true }).click();
    await page.getByLabel('Property name', { exact: true }).fill('number');
    const pendingProperty = page.getByText(
        'Enter a name and a source such as customer.name to update the preview.'
    );
    await pendingProperty.waitFor();
    assert(!(await page.locator('.viewCanvas').getByText('Receipt INV-204', { exact: true }).isHidden()));
    await page.getByLabel('Source binding', { exact: true }).fill('customer.name');
    await pendingProperty.waitFor({ state: 'hidden' });
    await page.locator('.viewCanvas').getByText('Receipt Northwind Studio', { exact: true }).waitFor();
    await page.getByText('Remove property', { exact: true }).click();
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
    await page.getByLabel('Layout & routing', { exact: true }).click();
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
    await page.waitForSelector('.designerReady');
    // The first preview renders after the designer is ready and moves the panels below it, so a click can miss.
    await page.locator('.viewStudio .viewCanvas[aria-busy="false"]').waitFor();
    await page.getByText('Model fields', { exact: true }).press('Enter');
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
    await page.getByRole('button', { name: 'Full preview', exact: true }).click();
    const full = page.getByRole('dialog', { name: 'Full preview' });
    await full.getByText('Sky Studio', { exact: true }).waitFor();
    await full.getByText('© Sky Studio', { exact: true }).waitFor();
    await full.getByLabel('Preview width (px)').fill('412');
    assert.equal(await full.locator('.viewCanvas').evaluate((el) => el.offsetWidth), 412);
    await full.getByLabel('Viewport').selectOption('Mobile');
    assert.equal(await full.locator('.viewCanvas').evaluate((el) => el.style.maxWidth), '360px');
    await full.getByText('Close preview').click();
    await page.getByLabel('Design', { exact: true }).selectOption('client/sky/layout');
    await page.getByLabel('Block name').waitFor();
    assert.equal(await page.getByLabel('Header view').inputValue(), 'client/sky/components/header');
    await page.getByLabel('Insert block').selectOption('Block');
    await page.getByRole('button', { name: 'Add block', exact: true }).click();
    await page.getByLabel('Block name').fill('banner');
    await page.getByLabel('Fallback content', { exact: true }).fill('News');
    await page.locator('.viewCanvas').getByText('News', { exact: true }).waitFor();
    await page.getByText('Review Twig view', { exact: true }).click();
    const oldBoard = await page.locator('.viewStudio').elementHandle();
    await page.click('#apply');
    await oldBoard.waitForElementState('hidden');
    await page.getByLabel('Block name').waitFor();
    await page.getByLabel('Design', { exact: true }).selectOption('client/sky/home');
    await page.getByLabel('Layout block').selectOption('banner');
    await page.getByLabel('Insert block').selectOption('Require');
    await page.getByRole('button', { name: 'Add block', exact: true }).click();
    await page.getByLabel('Template or component').selectOption('@CatalogItem/invoice');
    await page.locator('.viewCanvas').getByText('Receipt INV-204', { exact: true }).waitFor();
    assert.match(readFileSync(root + '/templates/client/sky/home.twig', 'utf8'), /record'\]\['name'\]/);
    await page.getByRole('button', { name: 'Duplicate', exact: true }).click();
    await page.getByText('Sync 1 other instance', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('Receipt INV-204', { exact: true }).nth(1).waitFor();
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
    await builder.getByText('Form steps and dependencies', { exact: true }).click();
    await builder.getByLabel('New step name').fill('Timing');
    await builder.getByText('Split before selection', { exact: true }).click();
    assert.equal(await builder.getByLabel('Form layout').inputValue(), 'steps');
    assert.equal(await builder.getByLabel('Form section').inputValue(), 'Timing');
    await builder.getByText('Merge into previous', { exact: true }).last().click();
    await builder.getByText('Form steps and dependencies', { exact: true }).click();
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
    await builder.getByText('Workflow debugger and regression cases', { exact: true }).click();
    await builder.getByText('Suggest branch cases', { exact: true }).click();
    const suggested = JSON.parse(await builder.getByLabel('Suggested workflow cases').inputValue());
    assert.deepEqual(suggested[0], { input: { status: 'Draft' }, expected: { status: 'Pending' } });
    await builder.getByText('Use suggested cases', { exact: true }).click();
    await builder.getByText('Run cases', { exact: true }).click();
    await builder.getByText(/2 \/ 2 branches reached/).waitFor();
    await builder.getByLabel('Workflow test cases').fill(
        JSON.stringify([
            { input: { status: 'Draft' }, expected: { status: 'Pending' } },
            { input: { status: 'Fulfilled' }, expected: { status: 'Fulfilled' } },
        ])
    );
    await builder.getByText('Single step', { exact: true }).click();
    await builder.getByText(/paused before rule 1/).waitFor();
    await builder.getByText('Continue', { exact: true }).click();
    await builder.getByText(/2 \/ 2 cases passed/).waitFor();
    await preview.getByText('Try create', { exact: true }).click();
    await preview.getByRole('cell', { name: 'Match', exact: true }).first().waitFor();
    assert.equal(await preview.getByLabel('Status').inputValue(), 'Pending');
    await preview.getByText('Fulfill order', { exact: true }).click();
    assert.equal(await preview.getByLabel('Status').inputValue(), 'Fulfilled');
    await builder.getByText('State transitions', { exact: true }).click();
    await builder.getByLabel('Current state', { exact: true }).selectOption('Fulfilled');
    await builder.getByLabel('Next state', { exact: true }).selectOption('Draft');
    await builder.getByLabel('Action caption').fill('Reopen order');
    await builder.getByText('Add transition', { exact: true }).click();
    await preview.getByText('Reopen order', { exact: true }).click();
    assert.equal(await preview.getByLabel('Status').inputValue(), 'Draft');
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
    await builder.getByText('Add operation', { exact: true }).click();
    await builder.getByLabel('Operand number').fill('2.00');
    await preview.getByLabel('Unit price').fill('4.25');
    await preview.getByLabel('Quantity').fill('3');
    assert.equal(await preview.getByLabel('Total').inputValue(), '14.75');
    await builder.getByText('Remove operation', { exact: true }).click();
    await builder.getByText('Add workflow', { exact: true }).click();
    await builder.getByText('Arrange workflow', { exact: true }).click();
    const triggerNode = builder.locator('.ruleMap button').first();
    await triggerNode.press('ArrowRight');
    assert.equal(await triggerNode.evaluate((el) => el.style.left), '20px');
    await builder.getByLabel('If field').selectOption('quantity');
    await builder.getByLabel('Comparison').selectOption('below');
    await builder.getByLabel('Matches').fill('5');
    await builder.getByLabel('To value').selectOption('0');
    await builder.getByText('Add condition', { exact: true }).click();
    await builder.getByLabel('Additional field').selectOption('unit_price');
    await builder.getByLabel('Operator', { exact: true }).selectOption('above');
    await builder.getByLabel('Expected value', { exact: true }).fill('2');
    await builder.getByLabel('Match conditions').selectOption('any');
    await builder.getByText('Nested steps and loops', { exact: true }).click();
    await builder.getByText('Add on match', { exact: true }).click();
    await builder.getByLabel('Maximum passes').selectOption('2');
    await builder.getByText('Add action button', { exact: true }).click();
    await builder.getByLabel('Button label').fill('Restock');
    await builder.getByLabel('To value').last().selectOption('1');
    await builder.getByText('Review module', { exact: true }).click();
    await page.click('#apply');
    await builder.getByText('Module files saved').waitFor();
    const inventory = JSON.parse(readFileSync(root + '/modules/Inventory/builder.json', 'utf8'));
    assert.equal(inventory.screen.rules.length, 2);
    assert.equal(inventory.screen.rules[0].branches.passes, 2);
    assert.equal(inventory.screen.rules[0].combine, 'any');
    assert.equal(inventory.screen.rules[0].checks[0].equals, '2');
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
        await page.getByRole('button', { name: 'Add block', exact: true }).click();
    };
    await addBlock('Container');
    await addBlock('Text');
    const layers = page.locator('.blockList [data-path]');
    await dragLayer(layers.nth(1), layers.first());
    await page.getByRole('button', { name: 'Up one level', exact: true }).waitFor();
    const recordDetails = page.getByText('Record data and dependencies', { exact: true });
    await recordDetails.focus();
    if (!(await page.getByLabel('Record source').isVisible())) await recordDetails.press('Enter');
    await page.getByLabel('Record source').selectOption('Inventory');
    await page.getByText('Generate sample rows', { exact: true }).click();
    await page.getByLabel('Bind field').selectOption('product_name');
    await page.locator('.viewCanvas').getByText('product name 1', { exact: true }).waitFor();
    const rowPicker = page.getByLabel('Preview record', { exact: true });
    await rowPicker.selectOption('1');
    await page.locator('.viewCanvas').getByText('product name 2', { exact: true }).waitFor();
    await rowPicker.selectOption('0');
    await addBlock('Chart');
    await page.getByLabel('Chart label field').fill('product_name');
    await page.getByLabel('Chart value field').fill('unit_price');
    await page.locator('.viewCanvas meter').first().waitFor();
    assert.equal(await page.locator('.viewCanvas meter').count(), 3);
    await page.getByText('Layer styling', { exact: true }).click();
    await page.getByLabel('Padding', { exact: true }).fill('19');
    const sourceSummary = page.getByText('Generated source', { exact: true });
    await sourceSummary.focus();
    if (!(await page.getByText('Edit design JSON', { exact: true }).isVisible()))
        await sourceSummary.press('Enter');
    await page.locator('.viewStudio pre').filter({ hasText: 'padding:19px' }).waitFor();
    await page.getByText('Edit design JSON', { exact: true }).click();
    const json = page.getByLabel('Design JSON');
    const design = JSON.parse(await json.inputValue());
    assert.equal(design.blocks[0].children.length, 2);
    design.blocks[0].children[0].text = 'Synchronized';
    await json.fill(JSON.stringify(design));
    await page.getByText('Update canvas', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('Synchronized', { exact: true }).waitFor();
    await page.getByLabel('Drafts and presets', { exact: true }).click();
    await page.getByText('Live editing', { exact: true }).click();
    await assertAligned(
        page.getByLabel('Room name', { exact: true }),
        page.getByText('Join room', { exact: true }),
        page.getByText('Leave room', { exact: true })
    );
    await page.getByLabel('Editor name', { exact: true }).fill('Ada');
    await page.getByLabel('Room name', { exact: true }).fill('Example');
    await page.getByText('Join room', { exact: true }).click();
    await page.getByText('Connected · Ada', { exact: true }).waitFor();
    await page.getByLabel('Room comment', { exact: true }).fill('Check heading');
    await page.getByText('Send comment', { exact: true }).click();
    await page.getByText('Lock item', { exact: true }).click();
    await page.getByText('Ada · Check heading', { exact: true }).waitFor();
    await page.getByText('Ada locked item 1', { exact: true }).waitFor();
    await page.getByText('Leave room', { exact: true }).click();
    await page.getByLabel('Preset name', { exact: true }).fill('Team dashboard');
    await page.getByText('Save preset', { exact: true }).click();
    await page.getByText('Blank page', { exact: true }).click();
    await page.getByLabel('Local history').selectOption({ label: 'Team dashboard' });
    await page.evaluate(() => flushBuilderDraft());
    assert.equal(
        await page.getByLabel('Local history').locator('option:checked').textContent(),
        'Team dashboard'
    );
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
    await page.getByLabel('Drafts and presets', { exact: true }).click();
    await page.getByText('Restore selected', { exact: true }).click();
    assert.equal(await page.getByLabel('View name', { exact: true }).inputValue(), 'Recovered');
    await page.locator('.viewCanvas img').waitFor();
    await page.getByText('Blank page', { exact: true }).click();
    await page.locator('.viewCanvas [data-block]').first().waitFor({ state: 'detached' });
    await addBlock('Text');
    await page.getByText('Page styles', { exact: true }).click();
    await page.getByText('Custom widths', { exact: true }).click();
    await page.getByLabel('Breakpoint name').fill('Laptop');
    await page.getByText('Set breakpoint', { exact: true }).click();
    // The device label changes before the preview replaces its keyboard controls.
    const readyCanvas = page.locator('.viewCanvas[aria-busy="false"]');
    await page.locator('.viewCanvas[data-device="Laptop"][aria-busy="false"]').waitFor();
    await page.getByText('Remove Laptop', { exact: true }).click();
    await page.getByText('Page styles', { exact: true }).click();
    assert.equal(await readyCanvas.getAttribute('data-device'), 'Desktop');
    await readyCanvas.getByLabel('Adjust top spacing').press('ArrowDown');
    const renderedBlock = readyCanvas.locator('[data-block="0"]');
    assert.deepEqual(
        await renderedBlock.evaluate(({ style }) => [
            style.paddingTop,
            style.getPropertyPriority('padding-top'),
        ]),
        ['1px', '']
    );
    const textBlock = renderedBlock.locator('p');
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
    await readyCanvas.getByRole('button', { name: 'Resize selected layer' }).press('ArrowLeft');
    await page.getByText('Layer styling', { exact: true }).click();
    assert.equal(await page.getByLabel('Width %', { exact: true }).inputValue(), '95');
    await page.getByRole('button', { name: 'Preview mobile', exact: true }).click();
    await page.getByText('Canvas settings', { exact: true }).click();
    await page.getByLabel('Follow selected layer').check();
    await page.waitForFunction(() => document.querySelector('.selectionStrip').style.top.endsWith('px'));
    await page.getByLabel('Follow selected layer').uncheck();
    await page.getByText('Responsive preview', { exact: true }).click();
    await page.getByRole('button', { name: '390 px', exact: true }).click();
    assert.equal(await page.getByLabel('Custom width (px)').inputValue(), '390');
    await page.getByRole('button', { name: 'Preview mobile', exact: true }).click();
    await page.getByLabel('Resize grid').selectOption('4 columns');
    await readyCanvas.getByRole('button', { name: 'Resize selected layer' }).press('ArrowLeft');
    await page.getByText('Layer styling', { exact: true }).click();
    assert.equal(await page.getByLabel('Style scope').inputValue(), 'Mobile');
    assert.equal(await page.getByLabel('Width %', { exact: true }).inputValue(), '75');
    await page.getByLabel('Font size', { exact: true }).fill('22');
    await page.getByText('Copy responsive styling', { exact: true }).click();
    await page.getByLabel('Copy styles to').selectOption('Tablet');
    await page.getByText('Copy to breakpoint', { exact: true }).click();
    await page.getByText(/properties to Tablet/).waitFor();
    await page.waitForFunction(
        () =>
            getComputedStyle(document.querySelector('.viewCanvas').shadowRoot.querySelector('[data-block]'))
                .fontSize === '22px'
    );
    await page.getByRole('button', { name: 'Preview desktop', exact: true }).click();
    await page.waitForFunction(
        () =>
            getComputedStyle(document.querySelector('.viewCanvas').shadowRoot.querySelector('[data-block]'))
                .fontSize !== '22px'
    );
    await page.getByLabel('Style scope').selectOption('Hover');
    await page.getByLabel('Font size', { exact: true }).fill('24');
    await page.waitForFunction(
        () =>
            getComputedStyle(document.querySelector('.viewCanvas').shadowRoot.querySelector('[data-block]'))
                .fontSize === '24px'
    );
    await page.getByLabel('Style scope').selectOption('Base');
    await addBlock('Menu');
    await page.getByText('Add link', { exact: true }).click();
    await page.getByLabel('Link label').last().fill('Customers');
    await page.getByLabel('Link path').last().fill('/customers');
    await page.locator('.viewCanvas').getByText('Customers', { exact: true }).waitFor();
    await page.getByLabel('Design', { exact: true }).selectOption('client/sky/home');
    await page.locator('.viewCanvas').getByText('Sky Studio', { exact: true }).waitFor();
    await page.getByLabel('Template packages', { exact: true }).click();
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
    await builder.getByLabel('Design page').selectOption('dashboard');
    await preview.getByText('Records on this page', { exact: true }).waitFor();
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
    await page.getByLabel('Success envelope (optional)').fill('data');
    await page.getByText('Test mapping offline', { exact: true }).click();
    await assertAligned(
        page.getByText('Load example', { exact: true }),
        page.getByRole('button', { name: 'Test mapping', exact: true })
    );
    await page.getByLabel('Mapping sample').fill('[{"product_name":"Paper"}]');
    await page.getByRole('button', { name: 'Test mapping', exact: true }).click();
    await page.locator('pre').filter({ hasText: '"productTitle": "Paper"' }).waitFor();
    await page.getByText('Endpoint access and validation', { exact: true }).click();
    await page.getByLabel('Required endpoint role').fill('inventory.reader');
    await page.getByRole('button', { name: 'Test mapping', exact: true }).click();
    await page.locator('pre').filter({ hasText: 'Missing endpoint role' }).waitFor();
    await page.getByLabel('Simulated endpoint role').fill('inventory.reader');
    await page.getByRole('button', { name: 'Test mapping', exact: true }).click();
    await page.locator('pre').filter({ hasText: '"productTitle": "Paper"' }).waitFor();
    const [apiFile] = await Promise.all([
        page.waitForEvent('download'),
        page.getByText('Download OpenAPI', { exact: true }).click(),
    ]);
    const contract = JSON.parse(readFileSync(await apiFile.path(), 'utf8'));
    assert.equal(contract.openapi, '3.1.0');
    assert.match(JSON.stringify(contract.paths), /productTitle/);
    assert.match(JSON.stringify(contract.paths), /inventory.reader/);
    await page.getByText('Controller and service action', { exact: true }).click();
    await page.getByLabel('Generate a service method').check();
    await page.getByText('Review endpoint', { exact: true }).click();
    await page.locator('#apply').waitFor();
    await page.locator('#diff summary').filter({ hasText: 'Services/ListRecordsApiService.php' }).click();
    assert.match(await page.locator('#diff').innerText(), /productTitle/);
    await page.click('#apply');
    await page.waitForSelector('#editor');
    await page.click('[data-tool="Routes"]');
    await page.getByText('Generate a page controller', { exact: true }).click();
    await builder.getByLabel('Module', { exact: true }).selectOption('Inventory');
    await builder.getByLabel('Saved view').selectOption('admin/dark/orders');
    await builder.getByLabel('Page name', { exact: true }).fill('boundorders');
    await builder.getByLabel('New signed-in GET path').fill('/bound-orders');
    await page.getByText('Controller and access', { exact: true }).click();
    await page.getByText('Load providers', { exact: true }).click();
    await page.getByLabel('Runtime provider').selectOption('ListRecordsApi');
    await page.getByLabel('productTitle', { exact: true }).check();
    await page.getByText('Review page', { exact: true }).click();
    await page.locator('#apply').waitFor();
    assert.match(await page.locator('#diff').innerText(), /ListRecordsApi/);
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
    await page.getByRole('heading', { name: /200 · .*ms/ }).waitFor();
    await page.frameLocator('iframe[title="Guest application response"]').getByText('Healthy').waitFor();
    await page.getByText('Recent requests', { exact: true }).click();
    const replay = page.waitForResponse(
        (res) => res.url().endsWith('/api') && res.request().postDataJSON()?.action === 'request'
    );
    await page.getByRole('button', { name: /^GET \/health · 200/ }).click();
    assert.equal((await (await replay).json()).status, 200);
    await page.click('[data-tool="Templates"]');
    await page.getByText('Blank page', { exact: true }).click();
    await page.getByLabel('Theme and breakpoints', { exact: true }).click();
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
    await page.getByRole('button', { name: 'Copy layer', exact: true }).click();
    await page.getByRole('button', { name: 'Paste layer', exact: true }).click();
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
    await sheet.setContent(`<form data-layout="steps" data-record>
    <fieldset><legend>First</legend><div data-condition=""><select name="mode"><option>No</option><option>Yes</option></select></div></fieldset>
    <fieldset><legend>Conditional</legend><div data-condition="mode=Yes"><input name="note" required></div></fieldset>
    <fieldset><legend>Last</legend><div data-condition=""><input name="end"></div></fieldset><button>Submit</button></form>`);
    await sheet.addScriptTag({ type: 'module', content: readFileSync('tools/studio/controls.stub', 'utf8') });
    await sheet.getByText('Step 1 of 2').waitFor();
    await sheet.getByText('Next').click();
    await sheet.getByText('Last').waitFor();
    await sheet.getByText('Previous').click();
    await sheet.locator('select').selectOption('Yes');
    await sheet.getByText('Step 1 of 3').waitFor();
    await sheet.getByText('Next').click();
    await sheet.getByText('Conditional').waitFor();
    await sheet.getByText('Next').click();
    assert.equal(await sheet.getByText('Submit').isVisible(), false);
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
    await page.evaluate(() =>
        startDefinition({
            type: 'panel',
            title: 'Review',
            items: [{ type: 'check', label: 'Ready to ship' }],
        })
    );
    await page.getByLabel('Ready to ship').check();
    await page.click('#done');
    await page.evaluate(() =>
        startDefinition({
            type: 'panel',
            title: 'Review',
            items: [{ type: 'check', label: 'Ready to ship' }],
        })
    );
    assert.ok(await page.getByLabel('Ready to ship').isChecked());
    await page.click('#done');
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
    await builder.getByText('Role inheritance and simulator', { exact: true }).click();
    await builder.getByLabel('Inherit studio.reviewer', { exact: true }).check();
    await builder.getByLabel('New role name').fill('studio.senior');
    await builder.getByText('Simulate route access', { exact: true }).click();
    await builder.getByText(/Effective grants/).waitFor();
    await builder.getByLabel('Module', { exact: true }).selectOption('Inventory');
    await builder.getByText('Review role grants', { exact: true }).click();
    await page.locator('#apply').waitFor();
    assert.match(await page.locator('#diff').innerText(), /studio.reviewer/);
    await page.click('#cancel');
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
    await builder.getByText('Compare request performance', { exact: true }).click();
    await builder.getByText('Pin baseline', { exact: true }).click();
    // Pinning already renders the metrics. Wait for the next response to replace its controls.
    const createCase = builder.getByRole('button', { name: 'Create regression case', exact: true });
    const baselineButton = await createCase.elementHandle();
    const comparison = page.waitForResponse(
        (res) => res.url().endsWith('/api') && res.request().postDataJSON()?.action === 'request'
    );
    await builder.getByText('Send request', { exact: true }).click();
    const measured = await (await comparison).json();
    await page.waitForFunction((button) => !button.isConnected, baselineButton);
    await builder.getByRole('cell', { name: 'Duration (ms)', exact: true }).waitFor();
    await createCase.click();
    assert.equal(await builder.getByLabel('Request path', { exact: true }).inputValue(), '/health');
    assert.equal(
        await builder.getByLabel('Maximum SQL queries').inputValue(),
        String(measured.queries.length)
    );
    await page.click('[data-tool="Test studio"]');
    await builder.getByLabel('Label or text').fill('Healthy');
    await builder.getByText('Run guest check', { exact: true }).click();
    await builder.getByText(/Passed · HTTP 200/).waitFor();
    await builder.getByText('Add guest case', { exact: true }).click();
    await builder.getByText('Run regression suite', { exact: true }).click();
    await builder.getByText('1 / 1 checks passed', { exact: true }).waitFor();
    await builder.getByText('Performance limits and suite files', { exact: true }).click();
    const [suiteDownload] = await Promise.all([
        page.waitForEvent('download'),
        builder.getByText('Export cases', { exact: true }).click(),
    ]);
    await builder.getByLabel('Guest suite', { exact: true }).setInputFiles(await suiteDownload.path());
    await builder.getByText('Import cases', { exact: true }).click();
    await builder.getByText('Run regression suite', { exact: true }).click();
    await builder.getByText('2 / 2 checks passed', { exact: true }).waitFor();
    await builder.getByText('Generate from routes and forms', { exact: true }).click();
    await builder.getByLabel('Test module', { exact: true }).selectOption('Inventory');
    await builder.getByText('Draft form test', { exact: true }).click();
    await page.waitForFunction(() => document.querySelector('[aria-label="Test type"]').value === 'Form');
    await builder.getByText('Draft workflow test', { exact: true }).click();
    await page.waitForFunction(() => document.querySelector('[aria-label="Test type"]').value === 'Workflow');
    await builder.getByLabel('Test type').selectOption('API');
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
    await builder.getByLabel('Document type').selectOption('Invoice');
    await builder.getByLabel('Unit price', { exact: true }).fill('15.50');
    await builder.getByText('Preview document', { exact: true }).click();
    await builder.getByText('Total due 32.55', { exact: true }).waitFor();
    await builder.getByLabel('Document type').selectOption('Report');
    await builder.getByText('Preview document', { exact: true }).click();
    await builder.getByText('Subscription', { exact: true }).waitFor();
    const [pdf] = await Promise.all([
        page.waitForEvent('download'),
        builder.getByText('Download server PDF', { exact: true }).click(),
    ]);
    assert.equal(
        readFileSync(await pdf.path())
            .subarray(0, 5)
            .toString(),
        '%PDF-'
    );
    await builder.getByText('Review project template', { exact: true }).click();
    await page.waitForSelector('#apply');
    await page.click('#cancel');
    await page.click('[data-tool="Design library"]');
    await page
        .getByLabel('HTML source')
        .fill('<section><h1>Imported heading</h1><script>ignored()</script></section>');
    await page.getByText('Convert to editable layers', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('Imported heading', { exact: true }).waitFor();
    await page.click('[data-tool="Design library"]');
    await page.getByText('Open component in Templates', { exact: true }).click();
    await page.locator('.viewCanvas [data-studio-event="notice.open"]').waitFor();
    await page.getByRole('button', { name: 'Split source', exact: true }).click();
    await page.locator('.viewStudio pre').filter({ hasText: 'notice.open' }).waitFor();
    await page.click('[data-tool="Relationships"]');
    await page.getByText('Connect tables', { exact: true }).click();
    const tiles = page.locator('.builderTiles button');
    await tiles.first().click();
    assert.equal(await page.getByLabel('Assign table to').inputValue(), 'Related');
    await tiles.nth(1).click();
    assert.equal(await page.getByLabel('Assign table to').inputValue(), 'Parent');
    await page.getByText('Trace relationship path', { exact: true }).click();
    await page.locator('.diagramTable').first().waitFor();
    await page.getByText('Trace relationship path', { exact: true }).click();
    await page.getByLabel('Relation type', { exact: true }).selectOption('Self reference');
    await page.getByLabel('New table name', { exact: true }).fill('custom_tree');
    const connection = page.locator('.diagram').getByText('custom_tree.parent_id', { exact: true });
    await connection.focus();
    assert.equal(await page.locator('.diagram .related').count(), 2);
    await page.getByText('Review relationship migration', { exact: true }).click();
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
    await page.evaluate(() => tool('Templates', { module: 'Shop/Catalog', view: 'invoice' }));
    await sourceSummary.focus();
    if (!(await page.getByText('Edit saved source', { exact: true }).isVisible()))
        await sourceSummary.press('Enter');
    await page.locator('.designSurface pre').filter({ hasText: 'Receipt' }).waitFor();
    await page.getByRole('button', { name: 'Edit saved source', exact: true }).press('Enter');
    const inputSource = page.getByLabel('Merged template');
    await inputSource.press('Control+a');
    await page.keyboard.insertText(readFileSync(viewFile, 'utf8').replace('Receipt', 'Adjusted'));
    await page.getByText('Sync text to canvas', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('Adjusted INV-204', { exact: true }).waitFor();
    assert.match(readFileSync(viewFile, 'utf8'), /Receipt/);
    writeFileSync(viewFile, readFileSync(viewFile, 'utf8') + '\n{# Handwritten footer #}\n');
    await page.evaluate(() => tool('Templates', { module: 'Shop/Catalog', view: 'invoice' }));
    await page.getByLabel('Content', { exact: true }).fill('Custom invoice {{number}}');
    await page.getByText('Review Twig view', { exact: true }).click();
    await page.getByText(/Merge custom template/).waitFor();
    const mergedTemplate = page.getByLabel('Merged template');
    await mergedTemplate
        .getByText(/Custom invoice/)
        .first()
        .waitFor();
    await page.getByText('Review merged template', { exact: true }).click();
    await page.click('#cancel');
    await mergedTemplate
        .getByText(/Custom invoice/)
        .first()
        .waitFor();
    await page.getByText('Review merged template', { exact: true }).click();
    await page.click('#apply');
    await page.waitForSelector('#editor');
    const afterMerge = readFileSync(viewFile, 'utf8');
    assert.match(afterMerge, /Handwritten footer/);
    assert.match(afterMerge, /Custom invoice/);
    const external = afterMerge.replace('Custom invoice', 'External heading');
    writeFileSync(viewFile, external);
    await page.evaluate(() => tool('Templates', { module: 'Shop/Catalog', view: 'invoice' }));
    await page.getByLabel('Content', { exact: true }).fill('Local heading {{number}}');
    await page.getByText('Review Twig view', { exact: true }).click();
    await page.getByText('Review merged template', { exact: true }).click();
    await page.getByText(/Resolve the conflicting edits/).waitFor();
    await page.getByText('Use canvas version', { exact: true }).click();
    await mergedTemplate
        .getByText(/Local heading/)
        .first()
        .waitFor();
    await page.getByText('Reset to disk', { exact: true }).click();
    await mergedTemplate
        .getByText(/External heading/)
        .first()
        .waitFor();
    await page.click('#done');
    assert.equal(readFileSync(viewFile, 'utf8'), external);
    await page.getByRole('button', { name: 'Template navigator', exact: true }).click();
    await navDialog.getByLabel('Filter templates').fill('client/sky/home');
    await navDialog.getByText('Open', { exact: true }).click();
    await page.waitForFunction(
        () =>
            document.querySelector('.designerReady') &&
            [...document.querySelectorAll('.designHeader select')].some(
                (el) => el.value === 'client/sky/home'
            )
    );
    await page.getByRole('button', { name: 'Templates · @CatalogItem/invoice', exact: true }).click();
    assert.equal(await page.getByLabel('Content', { exact: true }).inputValue(), 'Local heading {{number}}');
    await page.locator('.viewCanvas').getByText('Local heading INV-204', { exact: true }).waitFor();
    mkdirSync(root + '/modules/FieldDemo');
    writeFileSync(
        root + '/modules/FieldDemo/module.php',
        String.raw`<?php
use App\Engine\Http\Request;
use App\Engine\Http\Response;
return static function ($module) {
    $module->name('FieldDemo')->version('0.1.0');
    $module->routes(static function ($routes) {
        $routes->get('/slow-demo', static function () {
            usleep(20000);
            return new Response('OK');
        });
        $routes->get('/field-demo', static function (Request $request) {
            $valid = $request->header('Authorization') === 'Bearer local-example' && $request->query('filter') === 'test';
            return new Response('{"data":[{"product_title":"Private example"}]}', $valid ? 200 : 403, ['Content-Type'=>'application/json']);
        });
    });
};`
    );
    await page.evaluate(() => tool('API client', { method: 'GET', path: '/field-demo' }));
    await page.getByText('Request options', { exact: true }).click();
    await page.getByLabel('Authentication', { exact: true }).selectOption('Bearer');
    const credential = page.getByLabel('Local bearer token');
    await credential.fill('local-example');
    await page.getByText('Add query parameter', { exact: true }).click();
    await page.getByLabel('Parameter name', { exact: true }).fill('filter');
    await page.getByLabel('Parameter value', { exact: true }).fill('test');
    await page.getByLabel('Expected response status').fill('200');
    await page.getByLabel('JSON field path').fill('data');
    await page.getByText('Send request', { exact: true }).click();
    await page.getByText('Passed · HTTP 200 · JSON data', { exact: true }).waitFor();
    assert.equal(await credential.inputValue(), '');
    await page.getByText('Map template fields', { exact: true }).click();
    await page.getByLabel('product_title', { exact: true }).check();
    await page.getByText('Use in Templates', { exact: true }).click();
    await page.locator('.designerReady').first().waitFor();
    const bindings = page.getByText('Record data and dependencies', { exact: true });
    await bindings.focus();
    if (!(await page.getByLabel('Record source').isVisible())) await bindings.press('Enter');
    await page.getByText('Insert bound grid', { exact: true }).click();
    await page.locator('.viewCanvas').getByText('product_title · product_title 1', { exact: true }).waitFor();
    assert.doesNotMatch(
        await page.getByLabel('Sample data', { exact: true }).inputValue(),
        /Private example/
    );
    await page.evaluate(() => tool('Release preparation'));
    await page.getByText('Performance budgets', { exact: true }).click();
    await page.getByLabel('Maximum duration (ms)', { exact: true }).fill('1');
    await page.getByLabel('Guest smoke checks').fill('/slow-demo=200');
    await page.getByText('Run readiness checks', { exact: true }).click();
    await page.getByText(/Expected 200 · received 200 · Performance budget exceeded/).waitFor();
    assert.equal(await page.getByText('Build release ZIP', { exact: true }).count(), 0);
    assert.deepEqual(errors, []);
    if (engine === 'chromium') await editorAndApplicationChecks(browser);
    console.log('Browser checks passed');
} catch (error) {
    console.error(
        await page
            ?.evaluate(() => [
                document.querySelector('#status')?.textContent,
                document.querySelector('#error')?.textContent,
                document.body.innerText.slice(-340),
            ])
            .catch(() => 'Page unavailable')
    );
    throw error;
} finally {
    await browser?.close();
    close();
}

// Keep the cancellation probe in its own disposable checkout. It replaces the fixture CLI.
async function editorAndApplicationChecks(browser) {
    const { root, url, close } = await studioFixture();
    const page = await browser.newPage();
    page.setDefaultTimeout(15000);
    try {
        await page.goto(url);
        await page.waitForSelector('.cards');
        const query = (input) =>
            page.evaluate((input) => api('generate', { module: 'Demo', ...input }), input);
        for (const request of [
            { kind: 'module', parts: ['templates'] },
            {
                kind: 'permission',
                declare: true,
                permission: 'demo.view',
                role: 'viewer',
                description: 'View records',
            },
        ]) {
            await query({ ...request, ...(await query(request)) });
        }
        mkdirSync(root + '/modules/Demo/Model', { recursive: true });
        writeFileSync(
            root + '/modules/Demo/Model/Article.php',
            '<?php namespace App\\Modules\\Demo\\Model; class Article extends Model {public string $title;}'
        );
        execFileSync(
            'php',
            [
                '-r',
                "(new PDO('sqlite:test.db'))->exec('CREATE TABLE articles(id INTEGER PRIMARY KEY,title TEXT)');",
            ],
            { cwd: root }
        );
        const catalog = await page.evaluate(() => api('routeAccess'));
        assert.ok(catalog.access['demo.view'].includes('viewer'));
        await page.evaluate(async () => {
            await refresh();
            await component('Demo', 'route');
        });
        await page.getByText('Request lifecycle', { exact: true }).click();
        await page.getByText('Load roles and routes', { exact: true }).click();
        await page.getByLabel('Require login', { exact: true }).uncheck();
        await page.getByLabel('Existing permission', { exact: true }).fill('demo.view');
        await page.getByText('401 · Sign in', { exact: true }).waitFor();
        await page.getByLabel('Simulate as', { exact: true }).selectOption('Role · viewer');
        await page.getByText('Dispatch ShowProduct', { exact: true }).waitFor();
        const providers = await page.evaluate(() => api('pageProviders', { module: 'Demo' }));
        assert.ok(providers.models['Demo/Article'].includes('title'));
        const data = {
            kind: 'design',
            name: 'articles',
            page: '/articles',
            design: { blocks: [{ type: 'Text', text: 'Articles' }] },
            permission: 'demo.view',
            provider: '@model',
            model: 'Demo/Article',
            providerTable: 'articles',
            providerFields: ['title'],
        };
        const plan = await query(data);
        assert.match(plan.files['Http/ShowArticlesPage.php'], /LIMIT 25/);
        await query({ ...data, ...plan });

        await page.evaluate(async () => {
            await openModule('Demo', 'module.php');
            await openModule('Demo', 'Http/ShowArticlesPage.php');
        });
        await page.getByText('Split editor', { exact: true }).click();
        await page.waitForSelector('.companion .cm-content');
        await page.evaluate(() => sideEditor.insert(' '));
        assert.equal(
            await page.evaluate(() => tabs.get(splitKey).state.doc.toString() === sideEditor.value),
            true
        );
        await page.locator('.companion > button').click();
        await page.waitForFunction(() => file === 'module.php');
        assert.ok(
            await page.evaluate(
                () => code.value.startsWith(' ') && sideEditor.value.includes('class ShowArticlesPage')
            )
        );

        await page.evaluate(() => tool('Application builder'));
        await page.getByText('Custom fields', { exact: true }).first().click();
        await page.getByText('Add custom field', { exact: true }).first().click();
        await page.getByLabel('Field label', { exact: true }).first().fill('Nickname');
        await page.getByText('Test application', { exact: true }).click();
        await page.getByLabel('Nickname', { exact: true }).waitFor({ timeout: 4000 });
        await page.getByText('Review application', { exact: true }).click();
        await page.waitForSelector('#apply', { timeout: 6000 });
        assert.match(await page.locator('#diff').textContent(), /nickname/);
        await page.click('#cancel');

        writeFileSync(
            root + '/laika',
            `<?php file_put_contents('probe','running');sleep(3);file_put_contents('probe','finished');`
        );
        await page.evaluate(() => {
            window.cancelTest = new AbortController();
            window.runTest = api(
                'command',
                { command: 'about', cancellable: true },
                window.cancelTest.signal
            ).catch((e) => e.name);
        });
        for (let i = 0; i < 60 && !existsSync(root + '/probe'); i++) await page.waitForTimeout(100);
        assert.ok(existsSync(root + '/probe'));
        assert.equal(
            await page.evaluate(() => {
                window.cancelTest.abort();
                return window.runTest;
            }),
            'AbortError'
        );
        await page.waitForTimeout(3300);
        assert.equal(readFileSync(root + '/probe', 'utf8'), 'running');
    } finally {
        await page.close();
        close();
    }
}
