import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, firefox } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-resource-reader-'));
    await build({
        stdin: {
            contents: `
        import React from 'react'; import {createRoot} from 'react-dom/client';import{BrowserRouter}from'react-router';
        import Panel from './src/features/lms/pages/CourseView/CourseResourcesPanel.tsx';
        window.IARF_Settings={nonce:'browser-fresh'};
        const file=(id,title,format)=>({id,title,description:'Course reference material, available to authorised course participants.',file_version_id:id,
            download_url:location.origin+'/wp-json/iarf-lms/v1/courses/63/attachments/'+id+'/download?_wpnonce=expired',
            url:location.origin+'/wp-json/iarf-lms/v1/courses/63/attachments/'+id+'/download?_wpnonce=expired',
            ...(format?{reader_url:location.origin+'/library/reader/'+id,reader_format:format}:{})});
        createRoot(document.getElementById('root')).render(<BrowserRouter><Panel contentHref='/course/content/'
            courseMaterials={[file(101,'Primary Source Collection, 1844–1928','pdf'),file(102,'Historical Overview Slides',''),{id:103,title:'External reference',url:'https://example.org/reference.pdf'}]}
            syllabus={[{id:1,title:'A Rebellion of the Mind: The Birth of Free Religion in Nineteenth-Century Germany',attachments:[file(104,'Johannes Ronge: Open Letter to Bishop Arnoldi (1844)','pdf')],occurrences:[{id:2,title:'Further reading',attachments:[file(105,'Free Religion Sourcebook','epub')]}]}]}/></BrowserRouter>);
    `,
            resolveDir: root,
            sourcefile: 'resource-reader-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            if (req.url === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (req.url.startsWith('/css/') && names.includes(path.basename(req.url))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(req.url))));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names
                    .filter((n) => n.endsWith('.css'))
                    .map((n) => `<link rel="stylesheet" href="/css/${n}">`)
                    .join(
                        '',
                    )}</head><body><main class="iarf-network iarf-app--network" style="max-width:900px;margin:auto;padding:16px"><div id="root"></div></main><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
});
after(async () => {
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: reader and independent download actions work at desktop/mobile widths`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            for (const width of [1440, 390]) {
                const page = await browser.newPage({ viewport: { width, height: 1000 } });
                const errors = [];
                page.on('pageerror', (e) => errors.push(String(e)));
                await page.goto(origin);
                const primary = page.getByRole('link', { name: /^Primary Source Collection/ });
                await primary.waitFor();
                assert.equal(await primary.getAttribute('href'), `${origin}/library/reader/101`);
                assert.equal(await primary.getAttribute('target'), '_blank');
                const download = page.getByRole('link', {
                    name: 'Download Primary Source Collection, 1844–1928',
                    exact: true,
                });
                assert.equal(
                    new URL(await download.getAttribute('href')).searchParams.get('_wpnonce'),
                    'browser-fresh',
                );
                assert.equal(await download.locator('a').count(), 0, 'Nested interactive links');
                assert.equal(
                    new URL(
                        await page
                            .getByRole('link', { name: 'Historical Overview Slides' })
                            .getAttribute('href'),
                    ).pathname,
                    '/wp-json/iarf-lms/v1/courses/63/attachments/102/download',
                );
                assert.equal(
                    await page
                        .getByRole('link', { name: 'External reference' })
                        .getAttribute('href'),
                    'https://example.org/reference.pdf',
                );
                assert.equal(
                    await page.getByText('Further reading', { exact: true }).isVisible(),
                    true,
                );
                assert.equal(
                    await page.getByRole('link', { name: /^Johannes Ronge/ }).isVisible(),
                    true,
                );
                await page.getByRole('link', { name: /^Free Religion Sourcebook/ }).waitFor();
                assert.equal(await page.getByText('Read EPUB', { exact: true }).count(), 1);
                const metrics = await page.evaluate(() => ({
                    overflow: document.documentElement.scrollWidth > innerWidth,
                    gaps: ['course-resources-global', 'course-resources-sessions'].map((id) => {
                        const h = document.getElementById(id);
                        return (
                            h.nextElementSibling.getBoundingClientRect().top -
                            h.getBoundingClientRect().bottom
                        );
                    }),
                    downloadWidths: [...document.querySelectorAll('a[aria-label^="Download"]')].map(
                        (a) => a.getBoundingClientRect().width,
                    ),
                }));
                assert.equal(metrics.overflow, false);
                assert.ok(metrics.gaps.every((g) => g >= 15.9));
                assert.ok(metrics.downloadWidths.every((w) => w >= 44));
                assert.deepEqual(errors, []);
                if (process.env.IARF_RESOURCE_SCREENSHOTS) {
                    await mkdir(process.env.IARF_RESOURCE_SCREENSHOTS, { recursive: true });
                    await page.screenshot({
                        path: path.join(
                            process.env.IARF_RESOURCE_SCREENSHOTS,
                            `${name}-${width}.png`,
                        ),
                        fullPage: true,
                    });
                }
                await page.close();
            }
        } finally {
            await browser.close();
        }
    });
}
