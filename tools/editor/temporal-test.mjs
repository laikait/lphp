// Exercise the shipped date and time picker's placement, without an application or DB.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import * as engines from 'playwright';

const engine = process.argv[2] || 'chromium';
const asset = path => readFileSync(new URL('../../public/assets/'+path,import.meta.url),'utf8');
const css = asset('css/laika-ui.css');
const js = asset('js/laika.bundle.js');
const browser = await engines[engine].launch(process.env.BROWSER_PATH ? {executablePath:process.env.BROWSER_PATH} : {});
const base = `*{box-sizing:border-box} body{margin:0;font:16px/1.5 sans-serif} footer{height:60px}`;
const form = type => `<form data-laika-form="t" class="laika-form"><label>When<input type="${type}" name="when" data-temporal></label></form>`;
const errors = [];

async function visit(body, {width=1000, height=800, style='', dir='ltr'} = {}) {
    const page = await browser.newPage({viewport:{width,height}});
    page.setDefaultTimeout(5000);
    page.on('pageerror',e=>errors.push(e.message));
    await page.route('**/*',route=>route.request().url().endsWith('/bundle.js')
        ? route.fulfill({contentType:'text/javascript',body:js})
        : route.fulfill({contentType:'text/html',body:`<!doctype html><html lang="en" dir="${dir}"><meta charset="utf-8">
<meta name="viewport" content="width=device-width"><style>${css}\n${base}\n${style}</style>${body}<script type="module" src="/bundle.js"></script></html>`}));
    await page.goto('http://picker.test/');
    await page.locator('.lt-panel').first().waitFor({state:'attached'});
    return page;
}
const metrics = page => page.evaluate(()=>{
    const rect = el => { const {top,bottom,left,right,height} = el.getBoundingClientRect(); return {top,bottom,left,right,height}; };
    return {
        height:document.documentElement.scrollHeight, scroll:scrollY, inner:[...document.querySelectorAll('.box')].map(el=>el.scrollTop),
        row:rect(document.querySelector('.lt-row')), panel:rect(document.querySelector('.lt-panel')),
        position:getComputedStyle(document.querySelector('.lt-panel')).position
    };
});
const toggle = page => page.locator('.lt-row button').first().click();
const near = (a,b,message) => assert.ok(Math.abs(a-b)<1.5,`${message}: ${a} is not ${b}`);
const isAbove = (m,message) => near(m.panel.bottom,m.row.top-8,message+' opens upward with the usual gap');
const isBelow = (m,message) => near(m.panel.top,m.row.bottom+8,message+' opens downward with the usual gap');
const unmoved = (before,after,message) =>
    assert.deepEqual([after.height,after.scroll,after.inner],[before.height,before.scroll,before.inner],message+' moves nothing');
async function opened(page) {
    const before = await metrics(page);
    await toggle(page);
    return [before,await metrics(page)];
}

const cases = {
    async 'short page, input near the bottom'() {
        for (const type of ['date','time','datetime-local']) {
            for (const dir of ['ltr','rtl']) {
                const page = await visit(`<main style="padding:640px 20px 0">${form(type)}</main><footer>Footer</footer>`,{dir});
                const [before,after] = await opened(page);
                isAbove(after,type);
                unmoved(before,after,type);
                assert.ok(after.panel.top>=0,type+' is not cut off');
                const edge = dir === 'rtl' ? 'right' : 'left';
                near(after.panel[edge],after.row[edge],type+' keeps its starting edge');
                await toggle(page);
                unmoved(before,await metrics(page),type+' closing');
                await page.close();
            }
        }
    },
    async 'input near the top'() {
        for (const type of ['date','time','datetime-local']) {
            const page = await visit(`<main style="padding:20px">${form(type)}</main>`);
            const [before,after] = await opened(page);
            isBelow(after,type);
            unmoved(before,after,type);
            await page.close();
        }
    },
    async 'neither side fits'() {
        const page = await visit(`<main style="padding:180px 20px">${form('date')}</main>`,{height:400});
        const [,after] = await opened(page);
        isBelow(after,'A small viewport');
        assert.ok(after.scroll>0,'The page still scrolls to a panel that fits neither side');
        await page.close();
    },
    async 'mobile width stays in the flow'() {
        const page = await visit(`<main style="padding:640px 20px 0">${form('date')}</main><footer>Footer</footer>`,{width:390});
        const [before,after] = await opened(page);
        assert.equal(after.position,'relative');
        assert.ok(after.panel.top>after.row.bottom,'The panel follows the input');
        assert.ok(after.height>before.height,'The panel takes up space');
        await page.close();
    },
    async 'resizing an upward panel to mobile'() {
        const page = await visit(`<main style="padding:640px 20px 0">${form('date')}</main>`);
        isAbove((await opened(page))[1],'Desktop');
        await page.setViewportSize({width:390,height:800});
        const after = await metrics(page);
        assert.equal(after.position,'relative');
        near(after.panel.top,after.row.bottom+.55*16,'The upward offset does not carry over');
        await page.close();
    },
    async 'direction is chosen on each open'() {
        const page = await visit(`<main style="padding:900px 20px">${form('date')}</main>`);
        const place = top => page.evaluate(y=>scrollBy(0,document.querySelector('.lt-row').getBoundingClientRect().top-y),top);
        for (const [top,check] of [[700,isAbove],[100,isBelow],[700,isAbove]]) {
            await place(top);
            const [before,after] = await opened(page);
            check(after,'At '+top);
            unmoved(before,after,'At '+top);
            await toggle(page);
        }
        await page.close();
    },
    async 'page headers'() {
        for (const position of ['fixed','sticky']) {
            const header = `<header style="position:${position};top:0;width:100%;height:120px;z-index:50;background:#ccc">Header</header>`;
            const page = await visit(`${header}<main style="padding:900px 20px">${form('date')}</main>`);
            const height = await page.evaluate(()=>{
                const panel = document.querySelector('.lt-panel');
                document.querySelector('.lt-row button').click();
                const size = panel.offsetHeight;
                document.querySelector('.lt-row button').click();
                return size;
            });
            const place = top => page.evaluate(y=>scrollBy(0,document.querySelector('.lt-row').getBoundingClientRect().top-y),top);
            // The panel fits the viewport above the input, but its top would be under the header.
            await page.setViewportSize({width:1000,height:height+160});
            await place(height+60);
            isBelow((await opened(page))[1],position+' header in the way');
            await toggle(page);
            await page.setViewportSize({width:1000,height:height+260});
            await place(height+140);
            const [before,after] = await opened(page);
            isAbove(after,position+' header out of the way');
            unmoved(before,after,position+' header');
            await page.close();
        }
    },
    async 'clipping ancestors'() {
        for (const overflow of ['auto','hidden']) {
            const box = (top,height) => `<main style="padding:200px 20px 300px"><div class="box" style="overflow:${overflow};height:${height}px;padding:${top}px 10px 10px">${form('date')}</div></main>`;
            let page = await visit(box(420,520),{height:1000});
            const [before,after] = await opened(page);
            isAbove(after,overflow+' with room');
            unmoved(before,after,overflow+' with room');
            await page.close();
            page = await visit(box(60,160),{height:1000});
            isBelow((await opened(page))[1],overflow+' without room');
            await page.close();
        }
    },
    async 'data table search and cells'() {
        const search = `<form data-laika-search action="/" style="margin-inline-start:auto;width:200px"><label>From<input type="date" name="from"></label></form>`;
        const table = `<table class="laika-table"><thead><tr><th>Name</th></tr></thead><tbody><tr><td>One</td></tr></tbody></table>`;
        for (const [top,check] of [[640,isAbove],[20,isBelow]]) {
            const page = await visit(`<main style="padding:${top}px 0 0"><section class="laika-datatable" data-laika-table="t" id="t">${search}${table}</section></main>`,{height:820});
            const [before,after] = await opened(page);
            check(after,'Table search');
            unmoved(before,after,'Table search');
            assert.ok(after.panel.right<=1000,'The right-edge check keeps the panel on the page');
            near(after.panel.right,after.row.right,'The panel lines up with the end of the input');
            await page.close();
        }
        const cell = await visit(`<main style="padding:600px 20px 0"><section class="laika-datatable" data-laika-table="t"><table class="laika-table"><tbody><tr><td data-inline><form><input type="date" name="due"></form></td></tr></tbody></table></section></main>`);
        const [,after] = await opened(cell);
        assert.equal(after.position,'relative','Inline cells keep the panel in the flow');
        assert.ok(after.panel.top>after.row.bottom);
        await cell.close();
    },
    async 'keyboard and focus'() {
        const page = await visit(`<main style="padding:640px 20px 0">${form('date')}</main><footer>Footer</footer>`);
        const before = await metrics(page);
        const input = page.locator('input[name=when]');
        await input.focus();
        await page.keyboard.press('Alt+ArrowDown');
        isAbove(await metrics(page),'Alt + Down');
        const day = () => page.evaluate(()=>document.activeElement.dataset.day);
        const first = await day();
        assert.ok(first,'Focus moves to a day');
        await page.keyboard.press('ArrowRight');
        assert.equal(Date.parse(await day())-Date.parse(first),864e5);
        await page.keyboard.press('PageDown');
        assert.ok(await day());
        isAbove(await metrics(page),'Another month');
        unmoved(before,await metrics(page),'Keyboard use');
        await page.keyboard.press('Escape');
        assert.equal(await page.evaluate(()=>document.activeElement.name),'when');
        assert.equal(await input.inputValue(),'');
        await page.keyboard.press('Alt+ArrowDown');
        const chosen = await day();
        await page.keyboard.press('Enter');
        assert.equal(await input.inputValue(),chosen);
        unmoved(before,await metrics(page),'Choosing a day');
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
console.log('Date and time picker placement passed in '+engine);
