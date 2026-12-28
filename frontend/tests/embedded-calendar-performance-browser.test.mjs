import assert from 'node:assert/strict';
import { mkdtemp, readFile, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { createServer } from 'node:http';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '../..');
const plugin = 'wp-content/plugins/iarf-network/inc/modules/events/calendar';
const directory = await mkdtemp(path.join(tmpdir(), 'iarf-calendar-performance-'));
let failedPast = false;
const event = (id, title, upcoming) => ({
    id,
    title,
    event_type: 'single',
    start_date: upcoming ? '2027-11-12 14:00:00' : '2026-09-12 14:00:00',
    end_date: upcoming ? '2027-11-12 15:00:00' : '2026-09-12 15:00:00',
    event_timezone: 'UTC',
    all_day: false,
    description: 'A neutral public gathering for the calendar performance fixture.',
    organisers: ['Fixture organiser'],
    categories: [],
    location_type: 'online',
    can_edit: false,
});
const server = createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost');
    if (url.pathname.startsWith('/rest/')) {
        const mode = url.searchParams.get('fixtureMode') || 'past-only';
        const upcoming = url.searchParams.get('upcoming') === 'true';
        const variant = Number(url.searchParams.get('fixtureVariant'));
        let data = [];
        if (url.pathname.endsWith('/events')) {
            const delay = mode === 'race' ? (variant === 0 ? 900 : 150) : upcoming ? 300 : 1100;
            await new Promise((resolve) => setTimeout(resolve, delay));
            if (mode === 'error' || (mode === 'fail-past' && !upcoming && !failedPast)) {
                failedPast = true;
                res.writeHead(503, { 'Content-Type': 'application/json' }).end(
                    '{"message":"Inert fixture failure"}',
                );
                return;
            }
            if (
                mode !== 'empty' &&
                (!upcoming || mode === 'both' || mode === 'fail-past' || mode === 'race')
            ) {
                const count = upcoming ? 2 : Number(url.searchParams.get('page')) > 1 ? 2 : 10;
                data = Array.from({ length: count }, (_, i) =>
                    event(
                        (upcoming ? 1 : 100) + i,
                        (variant ? 'New' : 'Original') +
                            (upcoming ? ' upcoming ' : ' past ') +
                            (i + 1),
                        upcoming,
                    ),
                );
            }
        }
        res.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(data));
        return;
    }
    if (/\/candidate\//.test(url.pathname)) {
        const filename = url.pathname.split('/')[2];
        const file = path.join(root, plugin, 'build', filename);
        try {
            res.setHeader(
                'Content-Type',
                filename.endsWith('.css') ? 'text/css' : 'text/javascript',
            );
            res.end(await readFile(file));
        } catch {
            res.writeHead(404).end();
        }
        return;
    }
    const source = url.searchParams.get('source') || 'candidate';
    const atts = {
        view: 'cards',
        mode: 'normal',
        number: -1,
        hide_menu: true,
        show_past_events: true,
        past_events_per_page: 10,
    };
    res.setHeader('Content-Type', 'text/html');
    res.end(`<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/${source}/index.css"><style>body{font:16px system-ui;margin:0;padding:24px;color:#1a2530;--color-text:#1a2530;--color-border:#b8c3cf;--color-white:#fff;--color-primary:#35516e;--color-primary-dark:#26415d;--color-primary-subtle:#eef3f7}header{height:180px}.iarf-cal-container{max-width:1100px;margin:auto}footer{height:180px;margin-top:24px;background:#dce4ee}h1{margin:0}button{cursor:pointer}</style>
<header><h1>Public calendar fixture</h1></header><div class="iarf-cal-container iarf-cal-root iarf-plugin iarf-plugin--calendar" data-atts='${JSON.stringify(atts)}'>
<div id="iarf-cal-toast-container"></div><div class="iarf-cal-loading">Loading events…</div><div class="iarf-cal-content${source === 'candidate' ? ' is-initial-loading' : ''}"></div></div><footer>Footer witness</footer>
<script>${wpI18nStubScript}</script><script>window.requests=[];window.layoutShifts=[];window.fixtureVariant=0;window.fixtureMode=new URLSearchParams(location.search).get('mode')||'past-only';
window.iarf_cal_data={rest_url:'/rest/',rest_nonce:'inert',event_page_size:50,timezones:[],is_user_logged_in:false};
new PerformanceObserver(list=>{for(const e of list.getEntries())if(!e.hadRecentInput)window.layoutShifts.push({value:e.value,at:e.startTime})}).observe({type:'layout-shift',buffered:true});
const nativeFetch=fetch;window.fetch=(url,options)=>{const u=new URL(url,location.href);u.searchParams.set('fixtureMode',window.fixtureMode);u.searchParams.set('fixtureVariant',window.fixtureVariant);window.requests.push({url:u.href,at:performance.now()});return nativeFetch(u,options)};
</script><script src="/${source}/index.js"></script></html>`);
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const origin = 'http://127.0.0.1:' + server.address().port;
const browser = await chromium.launch({ headless: true });
const errors = [],
    receipts = [];
const open = async (source, mode, width = 390) => {
    const page = await browser.newPage({ viewport: { width, height: 844 } });
    page.on('pageerror', (error) => {
        errors.push(error.message);
        console.error('Browser error:', error.message);
    });
    await page.goto(origin + '/?source=' + source + '&mode=' + mode);
    return page;
};
const settled = async (page) => {
    await page.waitForFunction(
        () =>
            !document.querySelector('.iarf-cal-loading.active') &&
            document.querySelector('.iarf-cal-content').textContent.trim().length > 0,
    );
    await page.waitForTimeout(100);
};
try {
    for (const width of [390, 1200])
        for (const source of ['candidate']) {
            const page = await open(source, 'past-only', width);
            await page.locator('.iarf-cal-past-cards .iarf-cal-card').last().waitFor();
            await settled(page);
            const receipt = await page.evaluate(() => ({
                cls: window.layoutShifts.reduce((total, e) => total + e.value, 0),
                shifts: window.layoutShifts,
                requests: window.requests,
                cards: document.querySelectorAll('.iarf-cal-card').length,
                at: performance.now(),
                contained: document.documentElement.scrollWidth <= innerWidth,
            }));
            assert.equal(receipt.cards, 10);
            assert.equal(receipt.contained, true);
            if (source === 'candidate') {
                assert.ok(receipt.cls <= 0.1, 'representative initial calendar CLS');
                const eventReads = receipt.requests.filter((r) => r.url.includes('/events?'));
                assert.ok(
                    Math.abs(eventReads[0].at - eventReads[1].at) < 100,
                    'independent initial event reads start together',
                );
            }
            receipts.push({ source, width, ...receipt });
            await page.screenshot({
                path: path.join(directory, source + '-' + width + '.png'),
                fullPage: true,
            });
            await page.close();
        }
    for (const mode of ['empty', 'error']) {
        const page = await open('candidate', mode);
        await settled(page);
        assert.match(
            await page.locator('.iarf-cal-content').textContent(),
            mode === 'empty' ? /No events found/ : /Could not load events/,
        );
        assert.equal(await page.locator('.is-initial-loading').count(), 0);
        assert.equal(
            await page
                .locator('.iarf-cal-content')
                .evaluate((el) => el.getBoundingClientRect().height < 150),
            true,
        );
        await page.close();
    }
    await writeFile(path.join(directory, 'samples.json'), JSON.stringify(receipts, null, 2));
    failedPast = false;
    const partial = await open('candidate', 'fail-past');
    await partial.getByRole('button', { name: 'Error loading past events. Try again.' }).waitFor();
    assert.equal(await partial.locator('.iarf-cal-card').count(), 2);
    await partial.getByRole('button', { name: 'Error loading past events. Try again.' }).click();
    await partial.locator('.iarf-cal-past-cards .iarf-cal-card').nth(9).waitFor();
    assert.equal(await partial.locator('.iarf-cal-past-events-separator').count(), 1);
    await partial.getByRole('button', { name: 'Load More Past Events' }).click();
    await partial.waitForFunction(
        () => document.querySelectorAll('.iarf-cal-past-cards .iarf-cal-card').length === 12,
    );
    assert.equal(await partial.getByRole('button', { name: 'Load More Past Events' }).count(), 0);
    await partial.locator('[data-filter-type="organiser"]').first().click();
    await partial.waitForFunction(() =>
        window.requests.some(
            (r) => new URL(r.url).searchParams.get('organisers') === 'Fixture organiser',
        ),
    );
    await settled(partial);
    await partial.close();

    const race = await open('candidate', 'race');
    await race.waitForFunction(
        () => window.requests.filter((r) => r.url.includes('/events?')).length === 2,
    );
    await race.evaluate(() => {
        window.fixtureVariant = 1;
        document.dispatchEvent(new Event('iarf-cal-events-updated'));
    });
    await race.getByText('New past 10', { exact: true }).waitFor();
    await race.waitForTimeout(1000);
    assert.equal(await race.getByText('Original past 1', { exact: true }).count(), 0);
    assert.equal(await race.locator('.iarf-cal-card').count(), 12);
    await race.screenshot({ path: path.join(directory, 'refresh.png'), fullPage: true });
    await race.close();
    assert.deepEqual(errors, []);
    await writeFile(
        path.join(directory, 'results.json'),
        JSON.stringify(
            {
                protocol:
                    'Actual committed and candidate calendar build JS/CSS; neutral inert event data; delayed upcoming 300ms/past 1100ms; no production timing claim',
                receipts,
                acceptance:
                    'initial concurrency, CLS, empty/error, retry, load more, organiser filter and stale request generation passed',
            },
            null,
            2,
        ),
    );
    console.log(JSON.stringify({ directory, receipts, acceptance: 'passed' }));
} finally {
    await browser.close();
    await new Promise((resolve) => server.close(resolve));
}
