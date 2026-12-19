import { chromium, firefox, webkit } from '../editor/node_modules/playwright/index.mjs';
import { readFileSync, writeFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { studioFixture } from './browser-fixture.mjs';

const fixture = await studioFixture();
let browser, page;
try {
    const { root, url } = fixture;
    const path = root + '/config/database.php';
    const secret = 'example-private-value';
    writeFileSync(root + '/.env', 'DATABASE_PASS=' + secret + '\n');
    writeFileSync(root + '/config/shop.php', "<?php return ['limits'=>['rows'=>5], 'tax'=>true];");
    writeFileSync(root + '/modules/Example.php', "<?php\n$config->get('shop.tax');");
    browser = await { chromium, firefox, webkit }[process.argv[2] || 'chromium'].launch();
    page = await browser.newPage({ viewport: { width: 1400, height: 980 } });
    page.setDefaultTimeout(15000);
    const errors = [];
    if (browser.browserType().name() === 'chromium')
        await page.addInitScript({ path: 'tools/editor/node_modules/axe-core/axe.min.js' });
    async function auditDialog() {
        if (browser.browserType().name() !== 'chromium') return;
        const violations = await page.evaluate(async () =>
            (
                await axe.run(document.querySelector('#preferences'), {
                    runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] },
                })
            ).violations.map((v) => [v.id, v.nodes.slice(0, 2).map((n) => [n.target, n.failureSummary])])
        );
        assert.deepEqual(violations, []);
    }
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('response', async (response) => {
        if (response.url().endsWith('/api') && (await response.text()).includes(secret))
            errors.push('Unmasked response');
    });
    const button = (name) => page.getByRole('button', { name, exact: true });
    const field = (name) => page.getByLabel(name, { exact: true });
    const row = (name) => page.locator('#panel tbody tr').filter({ hasText: name });
    async function apply() {
        await button('Apply configuration').waitFor();
        assert.ok(!(await page.locator('#preferences').innerText()).includes(secret));
        await button('Apply configuration').click();
        await page.locator('#preferences').waitFor({ state: 'hidden' });
        await button('Reload config').waitFor();
    }
    await page.goto(url);
    await page.waitForSelector('.cards');
    await page.click('[data-tool="Config manager"]');
    for (const [driver, part, connection] of [
        ['MySQL', 'mysql:host=localhost;port=3306;dbname=inventory;charset=utf8mb4', 'inventory'],
        ['PostgreSQL', 'pgsql:host=localhost;port=5432;dbname=reports', 'reports'],
        ['SQL Server', 'sqlsrv:Server=localhost,1433;Database=office', 'office'],
        ['SQLite', 'sqlite::memory:', 'scratch'],
    ]) {
        await button('Database connections').click();
        await field('Connection name').fill(connection);
        await field('Driver').selectOption(driver);
        if (driver === 'SQLite') await field('SQLite file or :memory:').fill(':memory:');
        else {
            await field('Database name').fill(connection);
            await field('New password').fill(secret);
        }
        await button('Review connection').click();
        await apply();
        assert.ok(readFileSync(path, 'utf8').includes(part));
    }
    const password = row('inventory › password');
    await password.getByText('Replace', { exact: true }).click();
    await field('New protected value').fill(secret + '-changed');
    await button('Review replacement').click();
    await apply();
    assert.ok(readFileSync(path, 'utf8').includes(secret + '-changed'));
    await password.getByText('Bind', { exact: true }).click();
    await field('Variable name').fill('DATABASE_PASS');
    await button('Review binding').click();
    await apply();
    assert.ok(readFileSync(path, 'utf8').includes("Env::string('DATABASE_PASS')"));
    await page.getByText('Source, schema and transfer', { exact: true }).click();
    const [download] = await Promise.all([page.waitForEvent('download'), button('Export JSON').click()]);
    const exported = readFileSync(await download.path(), 'utf8');
    assert(!exported.includes(secret) && !exported.includes('mysql:host'));
    await button('PHP source').click();
    const source = page.locator('.configSource .cm-content');
    assert(!(await source.innerText()).includes(secret));
    await button('Done').click();
    await field('Config file').selectOption('shop.php');
    await row('limits › rows').waitFor();
    await button('limits').click();
    assert.equal(await row('limits › rows').count(), 0);
    await button('limits').click();
    await button('Manage limits').click();
    await field('New group name').fill('paging');
    await button('Rename group').click();
    await apply();
    await row('paging › rows').waitFor();
    await button('Manage tax').click();
    await button('Find usages').click();
    await page.locator('#settings').getByText('modules/Example.php').waitFor();
    await button('Done').click();
    const utilities = page.getByText('Source, schema and transfer', { exact: true });
    await utilities.click();
    await button('Import JSON').click();
    await field('Settings JSON').setInputFiles({
        name: 'settings.json',
        mimeType: 'application/json',
        buffer: Buffer.from(
            JSON.stringify({
                format: 'studio-config-1',
                entries: [{ type: 'integer', path: ['paging', 'rows'], value: '17' }],
            })
        ),
    });
    await button('Review import').click();
    await apply();
    await row('paging › rows').getByText('17').waitFor();
    await utilities.click();
    await button('Edit schema').click();
    await field('Schema JSON').fill('{"paging.rows":{"type":"integer","help":"Per page","max":25}}');
    await button('Review schema').click();
    await apply();
    await row('paging › rows')
        .getByText(/Per page/)
        .waitFor();
    await utilities.click();
    await button('PHP source').click();
    await source.click();
    await page.keyboard.press('Control+a');
    await page.keyboard.insertText("<?php return ['paging'=>['rows'=>20], 'tax'=>false];");
    await button('Review PHP changes').click();
    await apply();
    await row('paging › rows').getByText('20').waitFor();
    await button('Compare and restore').click();
    await apply();
    await row('paging › rows').getByText('17').waitFor();
    await field('Config file').selectOption('database.php');
    await button('Database connections').click();
    await field('Connection').selectOption('scratch');
    page.once('dialog', (d) => d.accept());
    await button('Test saved connection').click();
    await page.getByText(/sqlite connected/).waitFor();
    await button('Done').click();
    for (const [section, label, value, file] of [
        ['Mail', 'Sender name', 'Workshop', 'mail'],
        ['Cache', 'Cache namespace', 'example', 'cache'],
        ['Session', 'Idle timeout (seconds)', '150', 'session'],
        ['Filesystem', 'Local storage root', 'system/Storage', 'storage'],
        ['Application', 'Application name', 'My App', 'app'],
    ]) {
        await button('Visual settings').click();
        if (section !== 'Application') await field('Settings section').selectOption(section);
        await field(label).fill(value);
        await button('Review visual settings').click();
        await apply();
        assert(readFileSync(root + '/config/' + file + '.php', 'utf8').includes(value));
    }
    await button('Profiles').click();
    await page.locator('.configProfile').filter({ hasText: 'staging' }).getByText('Initialize').click();
    await button('Apply profile').click();
    await page.locator('.configProfile').filter({ hasText: 'staging' }).getByText('Check').click();
    await page.getByText('Missing or empty', { exact: true }).first().waitFor();
    await button('Done').click();
    await button('Snapshots').click();
    await button('Take snapshot').click();
    await field('Snapshot file').selectOption('app.php');
    await button('Restore selected').waitFor();
    await button('Done').click();
    await button('Visual settings').click();
    await field('Application name').fill('Edited name');
    await button('Review visual settings').click();
    await apply();
    await button('Snapshots').click();
    await field('Snapshot file').selectOption('app.php');
    await page.locator('#settings').getByLabel('name', { exact: true }).check();
    await button('Restore selected').click();
    await apply();
    assert(readFileSync(root + '/config/app.php', 'utf8').includes('My App'));
    await button('Transfer').click();
    const [bundle] = await Promise.all([page.waitForEvent('download'), button('Export project').click()]);
    const contents = readFileSync(await bundle.path(), 'utf8');
    assert(!contents.includes(secret));
    assert(JSON.parse(contents).configs['app.php']);
    await field('Project bundle').setInputFiles({
        name: 'test.json',
        mimeType: 'application/json',
        buffer: Buffer.from(
            JSON.stringify({
                format: 'studio-config-1',
                configs: { 'another.php': JSON.parse(contents).configs['app.php'] },
            })
        ),
    });
    await page.locator('#settings').getByRole('button', { name: 'Create', exact: true }).click();
    await apply();
    assert(readFileSync(root + '/config/another.php', 'utf8').includes('My App'));
    writeFileSync(
        root + '/config/feature.php',
        "<?php return getenv('A') ? ['flag'=>true] : ['flag'=>false];"
    );
    writeFileSync(root + '/config/use.php', "<?php return ['label'=>config('another.name')];");
    await button('Reload config').click();
    await field('Config file').selectOption('feature.php');
    await field('PHP branch').selectOption('Otherwise');
    await row('flag').getByText('false').waitFor();
    await field('Config file').selectOption('another.php');
    await row('name').getByText('Edit', { exact: true }).click();
    await field('New key name').fill('title');
    await button('Rename key').click();
    await button('Apply configuration').click();
    await button('Update use.php').click();
    await button('Review references').click();
    await apply();
    assert(readFileSync(root + '/config/use.php', 'utf8').includes('another.title'));
    await button('Health').click();
    await button('Dependency graph').click();
    await auditDialog();
    await field('Focus file').selectOption('use.php');
    await field('Filter references').fill('another.title');
    await button('Open another.title').click();
    await row('title').getByText('My App').waitFor();
    for (const [file, key] of [
        ['another.php', 'title'],
        ['app.php', 'name'],
    ]) {
        await field('Config file').selectOption(file);
        await row(key).getByText('Edit', { exact: true }).click();
        await field('Setting value').fill('Batch edit');
        await button('Queue value').click();
    }
    await button('Review batch (2)').click();
    await apply();
    for (const file of ['another', 'app'])
        assert(readFileSync(root + '/config/' + file + '.php', 'utf8').includes('Batch edit'));
    await button('History').click();
    const event = page.locator('.configEvent').first();
    await event.locator('summary').click();
    await auditDialog();
    await event.getByText('Review rollback').click();
    await apply();
    for (const file of ['another', 'app'])
        assert(readFileSync(root + '/config/' + file + '.php', 'utf8').includes('My App'));
    await field('Config file').selectOption('app.php');
    await row('name').getByText('Bind', { exact: true }).click();
    await field('Variable name').fill('STUDIO_FIXTURE_NAME');
    await field('Use fallback').check();
    await auditDialog();
    await field('Fallback value').fill('Studio default');
    await button('Review binding').click();
    await apply();
    assert(
        readFileSync(root + '/config/app.php', 'utf8').includes(
            "::string('STUDIO_FIXTURE_NAME', 'Studio default')"
        )
    );
    await button('Health').click();
    await page.getByText('Uses fallback', { exact: true }).first().waitFor();
    await button('Done').click();
    writeFileSync(root + '/config/ports.php', "<?php return ['host'=>'localhost','port'=>5020];");
    const entries = Array.from({ length: 2000 }, (_, i) => "'entry" + i + "'=>" + i);
    writeFileSync(root + '/config/many.php', '<?php return [' + entries.join(',') + '];');
    await button('Reload config').click();
    await field('Config file').selectOption('ports.php');
    await row('5020').waitFor();
    await utilities.click();
    await button('Edit schema').click();
    await field('Setting path').fill('port');
    await auditDialog();
    assert.equal(await field('Maximum').inputValue(), '65535');
    await button('Update rule').click();
    await button('Review schema').click();
    await apply();
    assert.equal(JSON.parse(readFileSync(root + '/config/ports.schema.json', 'utf8')).port.min, 1);
    await field('Config file').selectOption('many.php');
    await row('entry1').first().waitFor();
    assert.equal(await page.locator('#panel tbody tr').count(), 25);
    await field('Find setting').fill('entry1999');
    await row('entry1999').waitFor();
    await page.setViewportSize({ width: 390, height: 820 });
    await button('History').click();
    assert(await page.locator('#preferences').evaluate((el) => el.scrollWidth <= el.clientWidth + 1));
    await button('Done').click();
    assert.deepEqual(errors, []);
    console.log('Configuration editor checks passed');
} catch (e) {
    console.error(await page?.locator('#status, #preferences[open] [role=alert]').allTextContents());
    throw e;
} finally {
    await browser?.close();
    fixture.close();
}
