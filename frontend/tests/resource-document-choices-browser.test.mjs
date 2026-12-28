import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-document-choices-'));
    await build({
        stdin: {
            contents: `
        import React, { useState } from 'react'; import {createRoot} from 'react-dom/client';
        import MaterialCard from './src/features/lms/components/MaterialCard.tsx';
        window.IARF_Settings={nonce:'browser-fresh'};
        const origin = location.origin;
        const choicesA = [
            { library_item_id: 11, title: 'Essay', language_codes: ['en'], edition_label: 'First English edition',
              contributors: [{ name: 'A. Translator', role: 'translator' }], permalink: origin + '/library/item/11',
              metadata_only: false, is_primary: true, available: true,
              versions: [
                { id: 101, language_codes: ['en'], file_type: 'pdf', label: 'PDF',
                  reader_url: origin + '/library/reader/101', download_url: origin + '/dl/101.pdf' },
                { id: 102, language_codes: ['en'], file_type: 'epub', label: 'EPUB',
                  reader_url: origin + '/library/reader/102', download_url: origin + '/dl/102.epub' },
              ],
              preferred_languages: ['en'], label: 'English complete', suitability: 'complete', scope_note: '' },
            { library_item_id: 13, title: 'Aufsatz', language_codes: ['de'], edition_label: 'Deutsche Ausgabe',
              contributors: [{ name: 'C. Uebersetzer', role: 'translator' }], permalink: origin + '/library/item/13',
              metadata_only: false, available: true,
              versions: [{ id: 103, language_codes: ['de'], file_type: 'pdf', label: 'PDF',
                reader_url: origin + '/library/reader/103', download_url: origin + '/dl/13.pdf' }],
              preferred_languages: ['de'], label: 'German complete', suitability: 'complete', scope_note: '' },
            { library_item_id: 14, title: 'External scan', language_codes: ['fr'], contributors: [],
              metadata_only: true, available: true, catalogue_only: true,
              versions: [{ id: 104, language_codes: ['fr'], external_url: 'https://extern.example/doc' }],
              preferred_languages: ['fr'], label: '', suitability: 'supplementary', scope_note: '' },
            { library_item_id: 15, title: 'Edizione ritirata', language_codes: ['it'], contributors: [],
              permalink: origin + '/library/item/15', metadata_only: false, available: false,
              unavailable_reason: 'Revoked by the Library',
              versions: [{ id: 105, language_codes: ['it'], file_type: 'pdf', label: 'PDF',
                reader_url: origin + '/library/reader/105', download_url: origin + '/dl/15.pdf' }],
              preferred_languages: ['it'], label: '', suitability: 'unknown', scope_note: '' },
        ];
        const baseA = { id: 55, title: 'Course reader', description: '<p>Required reading.</p><p>Keep this note.</p><img src="/unexpected-image">',
            library_item_id: 11, file_version_id: 101, document_choices: choicesA };
        const attB = { id: 56, title: 'Second reader', library_item_id: 15,
            selected_document_item_id: 15, document_requested_language: 'it',
            document_resolved_languages: ['it'], document_fallback_used: false,
            document_selection_reason: 'explicit_choice', document_choices: [choicesA[3]] };
        const AUTO = {
            german: { id: 13, requested: 'de', resolved: ['de'], fallback: false, reason: 'language_match' },
            english: { id: 11, requested: 'en', resolved: ['en'], fallback: false, reason: 'language_match' },
            french: { id: 14, requested: 'fr', resolved: ['fr'], fallback: false, reason: 'language_match' },
        };
        function Harness() {
            const [auto, setAuto] = useState(AUTO.german);
            const [removed, setRemoved] = useState(false);
            const [downloadAvailable, setDownloadAvailable] = useState(false);
            const protectedDownload = origin + '/wp-json/iarf-lms/v1/courses/50/attachments/68/download?_wpnonce=expired';
            return (<div>
                <button onClick={() => setAuto(AUTO.english)}>Prefer English</button>
                <button onClick={() => setAuto(AUTO.german)}>Prefer German</button>
                <button onClick={() => setAuto(AUTO.french)}>Prefer French</button>
                <button onClick={() => setRemoved(true)}>Remove German</button>
                <button onClick={() => setDownloadAvailable(true)}>Make handout available</button>
                <button onClick={() => setDownloadAvailable(false)}>Make handout unavailable</button>
                <div id="card-a"><MaterialCard att={{ ...baseA, document_choices: removed ? choicesA.filter(c => c.library_item_id !== 13) : choicesA,
                    selected_document_item_id: auto.id, document_requested_language: auto.requested,
                    document_resolved_languages: auto.resolved, document_fallback_used: auto.fallback,
                    document_selection_reason: auto.reason }} /></div>
                <div id="card-b"><MaterialCard att={attB} /></div>
                <div id="single"><MaterialCard att={{...baseA, id: 60, download_available:false, document_choices:[{...choicesA[0], edition_label:'', contributors:[], versions:[choicesA[0].versions[0]]}]}} /></div>
                <div id="formats"><MaterialCard att={{...baseA, id: 61, document_choices:[choicesA[0]]}} /></div>
                <div id="bilingual"><MaterialCard att={{...baseA, id: 62, document_requested_language:'de', document_choices:[{...choicesA[0], language_codes:['en','de'], versions:[{...choicesA[0].versions[0], language_codes:['en','de']}]}]}} /></div>
                <div id="regional"><MaterialCard att={{...baseA, id: 66, document_requested_language:'en-US', document_choices:[{...choicesA[0], versions:[choicesA[0].versions[0]]}]}} /></div>
                <div id="other-language"><MaterialCard att={{...baseA, id: 67, document_requested_language:'pl', document_choices:[{...choicesA[0], versions:[choicesA[0].versions[0]]}]}} /></div>
                <div id="duplicates"><MaterialCard att={{...baseA, id: 63, document_choices:[{...choicesA[0], edition_label:'', contributors:[], label:'First translation'}, {...choicesA[0], library_item_id:12, edition_label:'', contributors:[], label:'Second translation'}]}} /></div>
                <div id="catalogue"><MaterialCard att={{...baseA, id: 64, document_choices:[{...choicesA[0], versions:[], metadata_only:true, catalogue_only:true}]}} /></div>
                <div id="unsafe"><MaterialCard att={{id:65, title:'Unavailable link', url:'mailto:missing@example.org'}} /></div>
                <div id="handout"><MaterialCard att={{id:68, title:'Lecture handout', description:'<p>The edited lecture text.</p>', download_url:protectedDownload, download_available:downloadAvailable}} /></div>
                <div id="ready"><MaterialCard att={{id:69, title:'Ready download', download_url:protectedDownload, download_available:true}} /></div>
                <div id="legacy-response"><MaterialCard att={{id:70, title:'Earlier response', download_url:protectedDownload}} /></div>
                <div id="external"><MaterialCard att={{id:71, title:'External reading', context:'link', library_item_id:0, url:'https://extern.example/reading', download_available:false}} /></div>
                <div id="reader-only"><MaterialCard att={{id:72, title:'Readable edition', reader_url:origin + '/library/reader/101', reader_format:'pdf', download_url:protectedDownload, download_available:false}} /></div>
                <div id="unavailable-library"><MaterialCard att={{id:73, title:'Unavailable Library download', url:origin + '/wp-json/free-library/v1/downloads/version/73', download_available:false}} /></div>
                <div id="unavailable-lms"><MaterialCard att={{id:74, title:'Unavailable LMS download', url:protectedDownload, download_available:false}} /></div>
            </div>);
        }
        createRoot(document.getElementById('root')).render(<Harness />);
    `,
            resolveDir: root,
            sourcefile: 'document-choices-entry.tsx',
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

test('chromium: readable resource choices, exact file actions and responsive accessibility', async () => {
    const browser = await chromium.launch({ headless: true });
    try {
        for (const width of [1440, 390]) {
            const page = await browser.newPage({ viewport: { width, height: 1000 } });
            page.setDefaultTimeout(5000);
            const errors = [],
                imageRequests = [];
            page.on('pageerror', (e) => errors.push(String(e)));
            page.on('request', (r) => {
                if (r.url().includes('unexpected-image')) imageRequests.push(r.url());
            });
            await page.goto(origin);
            const card = page.locator('#card-a');
            await card.getByRole('button', { name: 'German', exact: true }).waitFor();
            assert.equal(
                await card.getByRole('button', { name: 'Italian (unavailable)' }).isDisabled(),
                true,
            );
            const reader = () => card.getByRole('link', { name: /^Read / });
            assert.equal(await reader().getAttribute('href'), `${origin}/library/reader/103`);
            await page.getByRole('button', { name: 'Prefer English', exact: true }).click();
            assert.equal(await reader().getAttribute('href'), `${origin}/library/reader/101`);
            await card.getByRole('button', { name: 'German', exact: true }).click();
            await page.getByRole('button', { name: 'Prefer French', exact: true }).click();
            assert.equal(await reader().getAttribute('href'), `${origin}/library/reader/103`);
            assert.equal(await card.getByRole('status').count(), 0);
            await card.getByRole('button', { name: 'English', exact: true }).click();
            await card.getByLabel('Format', { exact: true }).selectOption('102');
            assert.equal(await reader().getAttribute('href'), `${origin}/library/reader/102`);
            assert.equal(
                await card.getByRole('link', { name: /^Download / }).getAttribute('href'),
                `${origin}/dl/102.epub`,
            );
            await card.getByRole('button', { name: 'French', exact: true }).click();
            assert.equal(
                await card.getByRole('link', { name: /^Open external copy / }).getAttribute('href'),
                'https://extern.example/doc',
            );
            assert.equal(await card.getByRole('link', { name: /^Download / }).count(), 0);
            await page.getByRole('button', { name: 'Prefer English', exact: true }).click();
            await card.getByRole('button', { name: 'German', exact: true }).click();
            await page.getByRole('button', { name: 'Remove German', exact: true }).click();
            assert.equal(await reader().getAttribute('href'), `${origin}/library/reader/101`);
            assert.equal(
                await card.getByRole('button', { name: 'German', exact: true }).count(),
                0,
            );
            const revoked = page.locator('#card-b');
            assert.match(await revoked.getByRole('status').textContent(), /currently unavailable/);
            assert.equal(await revoked.locator('a[href*="/reader/"]').count(), 0);
            assert.equal(
                await revoked.getByRole('link', { name: 'View in the Library' }).count(),
                1,
            );
            const single = page.locator('#single');
            assert.equal(await single.getByRole('group', { name: 'Language' }).count(), 0);
            assert.equal(await single.locator('select').count(), 0);
            assert.match(await single.textContent(), /Required reading\. Keep this note\./);
            assert.doesNotMatch(
                await single.textContent(),
                /approved|Document version|Library record|Audio, subtitles/,
            );
            assert.equal(
                await single.getByRole('link', { name: /^Read / }).getAttribute('href'),
                `${origin}/library/reader/101`,
            );
            assert.equal(
                await single.getByRole('link', { name: /^Download / }).getAttribute('href'),
                `${origin}/dl/101.pdf`,
            );
            const formats = page.locator('#formats');
            await formats.getByLabel('Format', { exact: true }).selectOption('102');
            assert.equal(
                await formats.getByRole('link', { name: /^Read / }).getAttribute('href'),
                `${origin}/library/reader/102`,
            );
            assert.equal(
                await formats.getByRole('link', { name: /^Download / }).getAttribute('href'),
                `${origin}/dl/102.epub`,
            );
            const bilingual = page.locator('#bilingual');
            assert.match(await bilingual.textContent(), /English, German/);
            assert.equal(await bilingual.getByRole('group', { name: 'Language' }).count(), 0);
            assert.equal(await bilingual.getByRole('status').count(), 0);
            // Only the region differs: no "American English is not available" note.
            assert.equal(await page.locator('#regional').getByRole('status').count(), 0);
            assert.match(
                await page.locator('#other-language').getByRole('status').textContent(),
                /^Polish is not available for this file\. Showing English\.$/,
            );
            const duplicates = page.locator('#duplicates');
            await duplicates
                .getByRole('button', { name: 'English · Second translation', exact: true })
                .click();
            assert.equal(
                await duplicates
                    .getByRole('button', { name: 'English · Second translation', exact: true })
                    .getAttribute('aria-pressed'),
                'true',
            );
            assert.equal(
                await page
                    .locator('#catalogue')
                    .getByRole('link', { name: 'View in the Library' })
                    .count(),
                1,
            );
            assert.equal(await page.locator('#unsafe a').count(), 0);
            const handout = page.locator('#handout');
            assert.match(await handout.textContent(), /Lecture handout/);
            assert.match(await handout.textContent(), /The edited lecture text\./);
            assert.match(await handout.getByRole('status').textContent(), /currently unavailable/);
            assert.equal(await handout.locator('a').count(), 0);
            const expectedDownload = `${origin}/wp-json/iarf-lms/v1/courses/50/attachments/68/download?_wpnonce=browser-fresh`;
            await page.getByRole('button', { name: 'Make handout available', exact: true }).click();
            assert.equal(
                await handout.getByRole('link', { name: /Download/ }).getAttribute('href'),
                expectedDownload,
            );
            assert.equal(await handout.getByRole('status').count(), 0);
            await page
                .getByRole('button', { name: 'Make handout unavailable', exact: true })
                .click();
            await handout.getByRole('status').waitFor();
            assert.equal(await handout.locator('a').count(), 0);
            for (const selector of ['#ready', '#legacy-response']) {
                assert.equal(
                    await page
                        .locator(selector)
                        .getByRole('link', { name: /Download/ })
                        .getAttribute('href'),
                    expectedDownload,
                );
            }
            assert.equal(
                await page
                    .locator('#external')
                    .getByRole('link', { name: /Open/ })
                    .getAttribute('href'),
                'https://extern.example/reading',
            );
            assert.equal(
                await page.locator('#external').getByRole('link').getAttribute('target'),
                '_blank',
            );
            assert.equal(await page.locator('#external').getByRole('status').count(), 0);
            for (const selector of ['#unavailable-library', '#unavailable-lms']) {
                assert.equal(await page.locator(selector).getByRole('link').count(), 0);
                assert.match(
                    await page.locator(selector).getByRole('status').textContent(),
                    /currently unavailable/,
                );
            }
            const readerOnly = page.locator('#reader-only');
            assert.equal(
                await readerOnly.getByRole('link', { name: /Read PDF/ }).getAttribute('href'),
                `${origin}/library/reader/101`,
            );
            assert.equal(await readerOnly.getByRole('link', { name: /Download/ }).count(), 0);
            assert.deepEqual(imageRequests, []);
            assert.deepEqual(errors, []);
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            await page.screenshot({ path: `/tmp/iarf-resource-ux-${width}.png`, fullPage: true });
            await page.close();
        }
    } finally {
        await browser.close();
    }
});
