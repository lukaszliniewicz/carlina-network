import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const calendar = path.resolve(
    root,
    '../wp-content/plugins/iarf-network/inc/modules/events/calendar',
);
const screenshots = process.env.IARF_UPGRADE_SCREENSHOTS;
let directory, server, origin, browser;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-upgrade-browser-'));
    if (screenshots) await mkdir(screenshots, { recursive: true });
    const options = {
        bundle: true,
        minify: true,
        format: 'esm',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    };
    await build({
        ...options,
        outfile: path.join(directory, 'main.js'),
        stdin: {
            resolveDir: root,
            loader: 'tsx',
            contents: `
 import React from 'react';import {createRoot} from 'react-dom/client';
 import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
 import AdminStats from './src/features/directory/pages/AdminStats.tsx';import ProfileHeader from './src/features/directory/profile/ProfileHeader.tsx';
 const q=new QueryClient({defaultOptions:{queries:{retry:false,staleTime:Infinity}}}); const empty=location.search.includes('empty');
 q.setQueryData(['admin-stats',30],{periods:{month:[],week:empty?[]:[{start:'2026-09-07',end:'2026-09-13',active_users:8,items_viewed:20,post_global:4,post_group:2,comment:6},{start:'2026-09-14',end:'2026-09-20',active_users:10,items_viewed:24,post_global:6,post_group:3,comment:8}]},totals:{total_registered:10,active_users:8,items_viewed:20,post_global:4,post_group:2,comment:6},chart:empty?[]:[{date:'2026-09-19',post_global:4,post_group:2,comment:6,visit:8},{date:'2026-09-20',post_global:6,post_group:3,comment:8,visit:10}],top_searches:[]});
 const countries=empty?[]:[{value:'Poland',label:'Poland',count:6},{value:'Japan',label:'Japan',count:3}];
 q.setQueryData(['admin-stats-demographics'],{demographics:[{field_key:'site.country',label:'Country',values:countries}],digests:empty?[]:[{name:'Daily',value:4},{name:'Weekly',value:6}]});
 const member={id:1,slug:'fixture',name:'Fixture',avatar:'/image.svg',xprofile_groups:[]};
 createRoot(document.getElementById('root')).render(<QueryClientProvider client={q}>{location.pathname==='/crop'?<ProfileHeader member={member} canChangePhoto/>:<AdminStats/>}</QueryClientProvider>);
 `,
        },
    });
    await build({
        ...options,
        // The calendar's libraries are the app's own; its folder has none of them installed here.
        nodePaths: [path.resolve(import.meta.dirname, '../node_modules')],
        outfile: path.join(directory, 'calendar.js'),
        stdin: {
            resolveDir: calendar,
            loader: 'js',
            contents: `
 import state from './src/js/modules/state.js';import {render} from './src/js/modules/views/calendar.js';
 state.container=document.querySelector('#calendar');state.currentView='calendar';state.currentMonth=new Date('2026-10-15T12:00:00Z');state.displayTimezone='Europe/Warsaw';render();
 `,
        },
    });
    const assets = path.join(root, 'dist/assets');
    const css = (await readdir(assets)).filter(
        (n) => n.endsWith('.css') && !n.startsWith('shell-'),
    );
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            const p = url.pathname;
            if (['/main.js', '/main.css', '/calendar.js', '/calendar.css'].includes(p)) {
                res.setHeader('Content-Type', p.endsWith('.css') ? 'text/css' : 'text/javascript');
                res.end(await readFile(path.join(directory, p.slice(1))));
                return;
            }
            if (p.startsWith('/css/') && css.includes(path.basename(p))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(p))));
                return;
            }
            if (p === '/calendar-theme.css') {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(calendar, 'build/index.css')));
                return;
            }
            if (p === '/image.svg') {
                res.setHeader('Content-Type', 'image/svg+xml');
                res.end(
                    '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="400"><rect width="400" height="400" fill="#246fbd"/><rect x="400" width="400" height="400" fill="#10b981"/></svg>',
                );
                return;
            }
            if (p.startsWith('/events')) {
                res.setHeader('Content-Type', 'application/json');
                res.end(
                    JSON.stringify([
                        {
                            id: 1,
                            title: 'Before DST',
                            start_date: '2026-10-24 12:00:00',
                            end_date: '2026-10-24 13:00:00',
                            event_timezone: 'Europe/Warsaw',
                            event_url: '/event/1',
                        },
                        {
                            id: 2,
                            title: 'After DST',
                            start_date: '2026-10-25 12:00:00',
                            end_date: '2026-10-25 13:00:00',
                            event_timezone: 'Europe/Warsaw',
                            event_url: '/event/2',
                        },
                        {
                            id: 3,
                            title: 'All day gathering',
                            start_date: '2026-10-26 00:00:00',
                            end_date: '2026-10-26 00:00:00',
                            all_day: true,
                            event_timezone: 'UTC',
                            event_url: '/event/3',
                        },
                    ]),
                );
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${css.map((n) => `<link rel="stylesheet" href="/css/${n}">`).join('')}<link rel="stylesheet" href="/main.css">${p === '/calendar' ? '<link rel="stylesheet" href="/calendar.css"><link rel="stylesheet" href="/calendar-theme.css">' : ''}<script>${wpI18nStubScript}</script></head><body><main class="iarf-network" data-iarf-app="network"><div id="root"></div><div id="calendar" class="iarf-cal-container iarf-cal-root iarf-plugin iarf-plugin--calendar"><div class="iarf-cal-content"></div></div></main><script>window.IARF_Settings={root:'/wp-json/',nonce:'fixture'};window.iarf_cal_data={rest_url:'/',rest_nonce:'fixture'};</script><script type="module" src="${p === '/calendar' ? '/calendar.js' : '/main.js'}"></script></body></html>`,
            );
        } catch (e) {
            res.statusCode = 500;
            res.end(String(e));
        }
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch();
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((r) => server.close(r));
    if (directory) await rm(directory, { recursive: true, force: true });
});

test('analytics: populated/empty data, chart tooltips, demographics and responsive widths', async () => {
    for (const width of [1280, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 1000 } });
        const errors = [];
        page.on('pageerror', (e) => errors.push(e.message));
        await page.goto(`${origin}/charts`);
        const posts = page.locator('section', { hasText: 'Posts and discussion' });
        await posts.locator('.iarf-chart__slot').last().hover();
        assert.equal(
            (await posts.locator('.iarf-chart__tooltip').innerText()).replace(/\s+/g, ' '),
            'Sep 14, 2026 – Sep 20, 2026 Network posts 6 Group posts 3 Comments 8',
        );
        await page.getByRole('button', { name: 'Demographics', exact: true }).click();
        const country = page.locator('section', { hasText: 'Country' });
        await country.waitFor();
        assert.deepEqual(await country.getByRole('listitem').allInnerTexts(), [
            'Poland\n6',
            'Japan\n3',
        ]);
        const bars = await country
            .locator('.member-demographics__bar')
            .evaluateAll((all) => all.map((bar) => bar.getBoundingClientRect().width));
        assert.ok(Math.abs(bars[0] - 2 * bars[1]) < 1, 'half as many members, half the bar');
        const digests = page.locator('section', { hasText: 'Email digest frequency' });
        assert.match(await digests.getByRole('listitem').first().innerText(), /Weekly/);
        if (screenshots)
            await page.screenshot({
                animations: 'disabled',
                path: path.join(screenshots, `charts-${width}.png`),
                fullPage: true,
            });
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1),
            false,
        );
        await page.goto(`${origin}/charts?empty`);
        await page.getByRole('button', { name: 'Demographics', exact: true }).click();
        await page.getByText('No answers yet.').first().waitFor();
        assert.deepEqual(errors, []);
        await page.close();
    }
});

test('profile cropper: zoom, cancel and bounded square JPEG upload at desktop/mobile', async () => {
    for (const width of [1280, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        const errors = [];
        page.on('pageerror', (e) => errors.push(e.message));
        let uploads = 0;
        await page.route('**/wp-json/**', async (route) => {
            uploads++;
            await route.fulfill({ json: { success: true } });
        });
        await page.addInitScript(() => {
            window.cropDraws = [];
            const draw = CanvasRenderingContext2D.prototype.drawImage;
            CanvasRenderingContext2D.prototype.drawImage = function (...args) {
                window.cropDraws.push(args.slice(1));
                return draw.apply(this, args);
            };
        });
        await page.goto(`${origin}/crop`);
        const source = await page.evaluate(async () => {
            const image = new Image();
            image.src = '/image.svg';
            await image.decode();
            const c = document.createElement('canvas');
            c.width = 800;
            c.height = 400;
            c.getContext('2d').drawImage(image, 0, 0);
            window.cropDraws = [];
            return c.toDataURL('image/png').split(',')[1];
        });
        const file = {
            name: 'crop.png',
            mimeType: 'image/png',
            buffer: Buffer.from(source, 'base64'),
        };
        await page.locator('input[type=file]').setInputFiles(file);
        await page.getByRole('slider', { name: 'Zoom' }).fill('2');
        if (screenshots)
            await page.screenshot({
                animations: 'disabled',
                path: path.join(screenshots, `crop-${width}.png`),
            });
        await page.getByRole('button', { name: 'Cancel', exact: true }).last().click();
        assert.equal(uploads, 0);
        await page.locator('input[type=file]').setInputFiles(file);
        await page.getByRole('slider', { name: 'Zoom' }).fill('2');
        await page.waitForTimeout(150);
        const uploaded = page.waitForResponse((response) => response.url().includes('/avatar'));
        await page.getByRole('button', { name: 'Save Photo' }).click();
        await page.waitForFunction(() => window.cropDraws.some((a) => a.length === 8));
        const crop = await page.evaluate(() => window.cropDraws.find((a) => a.length === 8));
        assert.equal(crop[2], crop[3]);
        assert.ok(crop[2] > 0 && crop[2] < 400);
        assert.ok(crop[0] + crop[2] <= 800 && crop[1] + crop[3] <= 400);
        await uploaded;
        assert.equal(uploads, 1);
        assert.deepEqual(errors, []);
        await page.close();
    }
});

test('embedded calendar: named timezone, DST, all-day events and date navigation', async () => {
    const page = await browser.newPage({
        viewport: { width: 1200, height: 1000 },
    });
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto(`${origin}/calendar`);
    const before = page.locator('.iarf-fc-event').filter({ hasText: 'Before DST' });
    const after = page.locator('.iarf-fc-event').filter({ hasText: 'After DST' });
    await before.waitFor();
    await after.waitFor();
    assert.match(await before.innerText(), /2:00/);
    assert.match(await after.innerText(), /1:00/);
    assert.equal(
        await page
            .locator('.iarf-fc-event')
            .filter({ hasText: 'All day gathering' })
            .locator('.iarf-fc-event-time')
            .count(),
        0,
    );
    if (screenshots)
        await page.screenshot({
            animations: 'disabled',
            path: path.join(screenshots, 'embedded-calendar-desktop.png'),
        });
    await page.getByRole('button', { name: /next/i }).click();
    await page.getByText('November 2026', { exact: true }).waitFor();
    await page.getByRole('button', { name: /prev/i }).click();
    await before.waitFor();
    await page.setViewportSize({ width: 390, height: 900 });
    if (screenshots)
        await page.screenshot({
            animations: 'disabled',
            path: path.join(screenshots, 'embedded-calendar-mobile.png'),
        });
    assert.equal(
        await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1),
        false,
    );
    assert.deepEqual(errors, []);
    await page.close();
});
