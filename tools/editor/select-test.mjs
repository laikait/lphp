// Exercise the shipped searchable dropdown, without an application or DB.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as engines from 'playwright';

const engine = process.argv[2] || 'chromium';
const asset = path => readFileSync(new URL('../../public/assets/'+path,import.meta.url),'utf8');
const css = asset('css/laika-ui.css');
const js = asset('js/laika.bundle.js');
const browser = await engines[engine].launch(process.env.BROWSER_PATH ? {executablePath:process.env.BROWSER_PATH} : {});
const errors = [];
const people = '<option value="">Choose</option><option value="1">Zoé</option><option value="2">Zoe</option><option value="3">Adam</option>';
const places = `<option value="">Choose</option>
<optgroup label="España"><option value="1">Madrid</option><option value="2" disabled>Sevilla</option></optgroup>
<optgroup label="France"><option value="3">Paris</option><option value="4">Orléans</option></optgroup>`;

async function visit(options, attributes = '') {
    const page = await browser.newPage();
    const terms = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror',e=>errors.push(e.message));
    await page.route('**/*',route=>{
        const url = new URL(route.request().url());
        if (url.pathname === '/bundle.js') return route.fulfill({contentType:'text/javascript',body:js});
        if (url.pathname === '/people') {
            terms.push(url.searchParams.get('search'));
            return route.fulfill({contentType:'application/json',body:JSON.stringify({7:'From the server'})});
        }
        return route.fulfill({contentType:'text/html',body:`<!doctype html><html lang="en"><meta charset="utf-8"><style>${css}</style>
<form data-laika-form="t" class="laika-form"><label>Pick<select name="pick" data-searchable ${attributes}>${options}</select></label></form>
<script type="module" src="/bundle.js"></script></html>`});
    });
    await page.goto('http://select.test/');
    await page.locator('.ls-toggle').click();
    return {
        page, terms,
        search: term => page.locator('.ls-panel input').fill(term),
        shown: () => page.locator('.ls-options [role=option]').allTextContents(),
        status: () => page.locator('.ls-status').textContent(),
        values: () => page.locator('select').evaluate(el=>[...el.selectedOptions].map(option=>option.value))
    };
}

const cases = {
    async 'accents and case are ignored both ways'() {
        const { page, search, shown, values } = await visit(people);
        // The last term is "Zoé" typed with a separate combining accent.
        for (const term of ['zoe','Zoé','ZOÉ','Zoe\u0301']) {
            await search(term);
            assert.deepEqual(await shown(),['Zoé','Zoe'],term);
        }
        await search('zoe');
        await page.locator('.ls-options [role=option]').first().click();
        assert.deepEqual(await values(),['1']);
        assert.equal(await page.locator('.ls-toggle').textContent(),'Zoé');
        await page.close();
    },
    async 'group labels'() {
        const { page, search, shown } = await visit(places);
        for (const term of ['espana','España']) {
            await search(term);
            assert.deepEqual(await shown(),['Madrid','Sevilla'],term);
            assert.equal(await page.locator('.ls-heading').textContent(),'España');
            assert.equal(await page.locator('.ls-options [aria-disabled=true]').textContent(),'Sevilla');
        }
        await search('orleans');
        assert.deepEqual(await shown(),['Orléans']);
        await page.close();
    },
    async 'no match'() {
        const { page, search, shown, status } = await visit(people);
        await search('zoé x');
        assert.deepEqual(await shown(),[]);
        assert.equal(await status(),'No results found');
        await page.close();
    },
    async 'vowel signs in other scripts still count'() {
        const { page, search, shown } = await visit('<option value="1">কি</option><option value="2">কা</option>');
        await search('কি');
        assert.deepEqual(await shown(),['কি']);
        await page.close();
    },
    async 'multiple selection keeps its limit'() {
        const { page, search, shown, status, values } = await visit(people,'multiple data-limit="1"');
        await search('zoe');
        await page.locator('.ls-options [role=option]').first().click();
        assert.deepEqual(await values(),['1']);
        assert.deepEqual(await shown(),['Zoé','Zoe']);
        assert.equal(await status(),'Selection limit reached (1)');
        assert.equal(await page.locator('.ls-options [aria-disabled=true]').textContent(),'Zoe');
        await page.close();
    },
    async 'remote selects send the term as typed'() {
        const { page, terms, search, shown } = await visit('<option value="">Choose</option>','data-remote="/people"');
        const response = page.waitForResponse(r=>new URL(r.url()).searchParams.get('search') !== '');
        await search('Zoé');
        await response;
        await page.locator('.ls-options [role=option]').waitFor();
        assert.equal(terms.at(-1),'Zoé');
        assert.deepEqual(await shown(),['From the server']);
        await page.close();
    }
};

let failed = 0;
try {
    await Promise.all(Object.entries(cases).map(async([name,run])=>{
        try { await run(); console.log('ok   '+name); }
        catch (error) { failed++; console.error('FAIL '+name+': '+error.message); }
    }));
    assert.deepEqual(errors,[]);
} finally {
    await browser.close();
}
if (failed) process.exit(1);
console.log('Searchable dropdown passed in '+engine);
