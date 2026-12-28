import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import test, { before, after } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import path from 'node:path';
import os from 'node:os';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
before(async () => {
    directory = await mkdtemp(path.join(os.tmpdir(), 'mermaid-links-'));
    await build({
        stdin: {
            contents: `import {renderMermaidSvg} from './src/shared/mermaid/renderMermaid';
import Lightbox from './src/shared/components/Lightbox'; import React from 'react'; import {createRoot} from 'react-dom/client'; import MermaidRuntime from './src/shared/mermaid/MermaidRuntime'; import {serializeMermaidFigure} from './src/shared/mermaid/mermaidContent'; import MermaidEditorDialog from './src/shared/mermaid/MermaidEditorDialog'; import {sanitizeHtml} from './src/shared/security/sanitizeHtml'; import {AppearanceContext} from './src/shared/appearance/owner';
window.openPanViewer = () => { const root = createRoot(document.querySelector('#viewer')); root.render(<Lightbox images={[{url:'data:image/svg+xml,'+encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="300"><rect width="1200" height="300" fill="lightblue"/><text x="100" y="150">Pan fixture</text></svg>'),type:'image/svg+xml',name:'Pan fixture'}]} onClose={()=>root.unmount()}/>); };
window.mountPost = html => { document.querySelector('#diagram').innerHTML = sanitizeHtml(html); createRoot(document.querySelector('#viewer')).render(<MermaidRuntime/>); };
window.openEditor = () => createRoot(document.querySelector('#viewer')).render(<MermaidEditorDialog onClose={()=>{}} onSave={content=>{window.savedDiagram=content}}/>);
window.openEditorInMain = () => createRoot(document.querySelector('#viewer')).render(<AppearanceContext value={{owner: document.querySelector('main')}}><MermaidEditorDialog onClose={()=>{}} onSave={()=>{}}/></AppearanceContext>);
window.renderDiagram = async source => { const svg = await renderMermaidSvg({source, title:'Linked diagram'}); document.querySelector('#diagram').innerHTML = svg; return svg; };
window.mountRuntime = () => { document.querySelector('#diagram').innerHTML = serializeMermaidFigure({source:'flowchart LR\\n A[Read more] --> B[Next]\\n click A href \"/destination\"',title:'Linked diagram'}); createRoot(document.querySelector('#viewer')).render(<MermaidRuntime/>); };`,
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        splitting: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    const cssNames = (await readdir(assets)).filter((name) => name.endsWith('.css'));
    server = createServer(async (request, response) => {
        if (request.url.endsWith('.css') && cssNames.includes(path.basename(request.url))) {
            response.setHeader('Content-Type', 'text/css');
            response.end(await readFile(path.join(assets, path.basename(request.url))));
        } else if (request.url.endsWith('.js')) {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, path.basename(request.url))));
        } else {
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html><head><style>:root{--wp--preset--color--primary:#246fbd}</style><meta name="viewport" content="width=device-width, initial-scale=1">${cssNames.map((name) => `<link rel="stylesheet" href="/${name}">`).join('')}</head><body><main class="iarf-network"${request.url.includes('?dark') ? ' data-iarf-appearance="v1" data-iarf-product="network" data-iarf-mode="dark"' : ''}><div id="diagram"></div><div id="viewer"></div></main><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
            );
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function pageWithDiagram(source) {
    const page = await browser.newPage();
    await page.goto(origin);
    await page.waitForFunction(() => window.renderDiagram);
    await page.evaluate((source) => window.renderDiagram(source), source);
    return page;
}
test('strict Mermaid preserves web links, keyboard navigation, and safe new tabs', async () => {
    const page = await pageWithDiagram(
        'flowchart LR\n A[Read more] --> B[Next]\n click A href "/destination" "More information" _self\n click B href "https://example.org"',
    );
    const anchor = page.locator('#diagram a').first();
    assert.equal(await anchor.getAttribute('href'), `${origin}/destination`);
    assert.equal(await anchor.getAttribute('target'), '_blank');
    assert.equal(await anchor.getAttribute('rel'), 'noopener noreferrer');
    assert.equal(await page.locator('#diagram svg').getAttribute('role'), 'group');
    await anchor.focus();
    const popupPromise = page.waitForEvent('popup');
    await page.keyboard.press('Enter');
    const popup = await popupPromise;
    await popup.waitForLoadState();
    assert.equal(popup.url(), `${origin}/destination`);
    assert.equal(await popup.evaluate(() => window.opener), null);
    await popup.close();
    assert.equal(
        await page.locator('#diagram a').nth(1).getAttribute('href'),
        'https://example.org/',
    );
    await page.screenshot({ path: '/tmp/iarf-mermaid-links.png' });
    await page.evaluate(() => window.mountRuntime());
    const surface = page.locator('.iarf-mermaid-rendered');
    await surface.waitFor();
    assert.equal(await page.getByText('Explore diagram', { exact: true }).count(), 0);
    await page.getByRole('button', { name: 'Open diagram viewer: Linked diagram' }).focus();
    await page.screenshot({ path: '/tmp/iarf-mermaid-feed-focus.png' });
    const feedPopupPromise = page.waitForEvent('popup');
    await surface.locator('a').click();
    const feedPopup = await feedPopupPromise;
    await feedPopup.close();
    assert.equal(await page.getByRole('navigation', { name: 'Diagram links' }).count(), 0);
    await surface.getByText('Next', { exact: true }).click();
    await page.getByRole('navigation', { name: 'Diagram links' }).waitFor();
    await page.getByRole('button', { name: 'Change diagram canvas; currently white' }).click();
    await page.getByRole('button', { name: 'Change diagram canvas; currently dark' }).click();
    await page.getByRole('button', { name: 'Change diagram canvas; currently grid' }).click();
    assert.equal(
        await page.getByRole('button', { name: 'Change diagram canvas; currently white' }).count(),
        1,
    );
    assert.equal(
        await page
            .getByRole('link', { name: 'Read more (opens in a new tab)', exact: true })
            .last()
            .getAttribute('href'),
        `${origin}/destination`,
    );
    await page.screenshot({ path: '/tmp/iarf-mermaid-viewer-desktop.png' });
    for (const key of ['Enter', 'Space']) {
        await page.keyboard.press('Escape');
        await page.getByRole('button', { name: 'Open diagram viewer: Linked diagram' }).focus();
        await page.keyboard.press(key);
        await page.getByRole('navigation', { name: 'Diagram links' }).waitFor();
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: '/tmp/iarf-mermaid-viewer-mobile.png' });
    const links = page.getByRole('navigation', { name: 'Diagram links' });
    assert.ok(await links.isVisible());
    const box = await links.boundingBox();
    assert.ok(box.x >= 0 && box.x + box.width <= 390);
    await page.close();
});
test('unsafe URL schemes and callbacks stay inert; diagram config overrides are rejected', async () => {
    const page = await pageWithDiagram(
        'flowchart LR\n A[Script] --> B[Data]\n B --> C[Callback]\n click A href "javascript:alert(1)"\n click B href "data:text/html,bad"\n click C call alert()',
    );
    assert.equal(await page.locator('#diagram a[href]').count(), 0);
    assert.equal(
        await page.locator('#diagram script, #diagram foreignObject, #diagram [onclick]').count(),
        0,
    );
    const dialogs = [];
    page.on('dialog', async (dialog) => {
        dialogs.push(dialog.message());
        await dialog.dismiss();
    });
    await page.getByText('Callback', { exact: true }).click();
    assert.deepEqual(dialogs, []);
    const error = await page.evaluate(async () => {
        try {
            await window.renderDiagram(
                '%%{init: {"securityLevel":"loose"}}%%\nflowchart LR\n A-->B',
            );
        } catch (error) {
            return error.message;
        }
    });
    assert.match(error, /init directives are not supported/);
    await page.close();
});

test('diagram editing preserves typed spaces and preview supports zoom, pan, and fit', async () => {
    const page = await browser.newPage();
    await page.goto(origin);
    await page.waitForFunction(() => window.openEditor);
    await page.evaluate(() => window.openEditor());
    const title = page.getByRole('textbox', { name: 'Title', exact: false });
    await title.pressSequentially('A diagram title');
    assert.equal(await title.inputValue(), 'A diagram title');
    const description = page.getByRole('textbox', { name: 'Accessible description' });
    await description.pressSequentially('One step then another');
    assert.equal(await description.inputValue(), 'One step then another');
    const source = page.getByRole('textbox', { name: 'Mermaid source' });
    await source.fill('flowchart LR');
    await source.press('End');
    await source.press('Enter');
    await source.pressSequentially('  A[Start] --> B[Finish]');
    assert.equal(await source.inputValue(), 'flowchart LR\n  A[Start] --> B[Finish]');
    await page.getByRole('region', { name: 'Diagram preview' }).locator('svg').waitFor();
    // Wait for the debounced preview to settle before manipulating its controls.
    await page.waitForTimeout(400);
    await page.getByRole('button', { name: 'Zoom in preview' }).click();
    assert.equal(await page.getByRole('status', { name: 'Preview zoom' }).textContent(), '125%');
    const viewport = page.getByRole('region', { name: 'Diagram preview' });
    await viewport.focus();
    await page.keyboard.press('ArrowRight');
    assert.match(await viewport.locator(':scope > div').getAttribute('style'), /translate\(30px/);
    const bounds = await viewport.boundingBox();
    await page.mouse.move(bounds.x + bounds.width / 2, bounds.y + bounds.height / 2);
    await page.mouse.down();
    await page.mouse.move(bounds.x + bounds.width / 2 + 40, bounds.y + bounds.height / 2 + 20);
    await page.mouse.up();
    assert.match(
        await viewport.locator(':scope > div').getAttribute('style'),
        /translate\(70px, 20px\)/,
    );
    await page.mouse.wheel(0, -20);
    await page.waitForFunction(
        () => document.querySelector('output[aria-label="Preview zoom"]').textContent !== '125%',
    );
    await page.getByRole('button', { name: 'Fit diagram' }).click();
    assert.equal(await page.getByRole('status', { name: 'Preview zoom' }).textContent(), '100%');
    await page.getByRole('button', { name: 'Save diagram', exact: true }).click();
    assert.equal(
        await page.evaluate(() => window.savedDiagram.description),
        'One step then another',
    );
    await page.screenshot({ path: '/tmp/iarf-mermaid-editor-desktop.png' });
    await page.setViewportSize({ width: 390, height: 844 });
    await viewport.scrollIntoViewIfNeeded();
    await page.screenshot({ path: '/tmp/iarf-mermaid-editor-mobile.png' });
    await page.close();
});

test(
    'the reported published diagram renders after the server round trip',
    { skip: !process.env.IARF_MERMAID_POST_FIXTURE },
    async () => {
        const fixture = JSON.parse(await readFile(process.env.IARF_MERMAID_POST_FIXTURE, 'utf8'));
        const page = await browser.newPage();
        await page.goto(origin);
        await page.waitForFunction(() => window.mountPost);
        await page.evaluate((html) => window.mountPost(html), fixture.rendered);
        await page.locator('figure[data-iarf-mermaid-state="rendered"] svg').waitFor();
        assert.equal(await page.locator('.iarf-mermaid-error').count(), 0);
        await page.locator('.iarf-mermaid-rendered').click({ position: { x: 5, y: 5 } });
        await page.getByRole('dialog', { name: 'Diagram viewer' }).waitFor();
        await page.screenshot({ path: '/tmp/iarf-mermaid-reported-post.png' });
        await page.close();
    },
);

test("a post's diagram in dark mode is drawn in the page's colours, and the viewer's copy keeps them", async () => {
    const page = await browser.newPage({
        viewport: { width: 1200, height: 844 },
        colorScheme: 'dark',
    });
    await page.goto(`${origin}/?dark`);
    await page.waitForFunction(() => window.mountPost);
    await page.evaluate(
        (html) => window.mountPost(html),
        '<p>Before the diagram.</p><figure class="iarf-mermaid"><div class="iarf-mermaid-header"><span class="iarf-mermaid-badge">Diagram</span><strong class="iarf-mermaid-title">Dark post diagram</strong></div><div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">flowchart LR\n A[First] --&gt; B[Second]</code></pre></div></figure>',
    );
    await page.locator('figure[data-iarf-mermaid-state="rendered"] svg').waitFor();
    const colours = await page.locator('figure.iarf-mermaid').evaluate((element) => {
        const context = document.createElement('canvas').getContext('2d', {
            willReadFrequently: true,
        });
        const rgb = (colour) => {
            context.clearRect(0, 0, 1, 1);
            context.fillStyle = colour;
            context.fillRect(0, 0, 1, 1);
            return Array.from(context.getImageData(0, 0, 1, 1).data.slice(0, 3));
        };
        const svg = element.querySelector('.iarf-mermaid-rendered svg');
        return {
            stage: rgb(
                getComputedStyle(element.querySelector('.iarf-mermaid-stage')).backgroundColor,
            ),
            node: rgb(getComputedStyle(svg.querySelector('g.node :is(rect, path, polygon)')).fill),
            label: rgb(getComputedStyle(svg.querySelector('g.node text')).fill),
            drawing: rgb(svg.style.backgroundColor),
        };
    });
    const luminance = ([red, green, blue]) => (0.2126 * red + 0.7152 * green + 0.0722 * blue) / 255;
    assert.ok(luminance(colours.stage) < 0.4, `dark stage ${colours.stage}`);
    assert.notDeepEqual(colours.node, [232, 242, 255], 'nodes are not the light blue');
    assert.ok(luminance(colours.label) > 0.6, `light label text ${colours.label}`);
    assert.deepEqual(colours.drawing, colours.stage, 'the viewer copy carries the stage colour');
    await page.screenshot({ path: '/tmp/iarf-mermaid-post-dark.png' });
    await page.locator('.iarf-mermaid-rendered').click({ position: { x: 5, y: 5 } });
    await page.getByRole('dialog', { name: 'Diagram viewer' }).waitFor();
    await page.screenshot({ path: '/tmp/iarf-mermaid-post-dark-viewer.png' });
    await page.close();
});

test("the editor's preview is drawn in the page's colours", async () => {
    const page = await browser.newPage({
        viewport: { width: 1200, height: 844 },
        colorScheme: 'dark',
    });
    await page.goto(`${origin}/?dark`);
    // The dialog's portal takes the page's appearance from its owner, as in the app.
    await page.waitForFunction(() => window.openEditorInMain);
    await page.evaluate(() => window.openEditorInMain());
    const shape = page.locator('.iarf-mermaid-editor-preview svg g.node :is(rect, path, polygon)');
    await shape.first().waitFor();
    // The node fill is the dark palette's subtle primary: dark, where the light one is pale blue.
    const fill = await shape.first().evaluate((element) => {
        const context = document.createElement('canvas').getContext('2d', {
            willReadFrequently: true,
        });
        context.fillStyle = getComputedStyle(element).fill;
        context.fillRect(0, 0, 1, 1);
        return Array.from(context.getImageData(0, 0, 1, 1).data.slice(0, 3));
    });
    const luminance = (0.2126 * fill[0] + 0.7152 * fill[1] + 0.0722 * fill[2]) / 255;
    assert.ok(luminance < 0.4, `dark preview node ${fill}`);
    await page.close();
});

test('diagram viewer pans from canvas whitespace without closing and Fit resets position', async () => {
    const page = await browser.newPage({ viewport: { width: 1200, height: 844 } });
    await page.goto(origin);
    await page.waitForFunction(() => window.openPanViewer);
    await page.evaluate(() => window.openPanViewer());
    const picture = page.getByRole('img', { name: 'Pan fixture' });
    await picture.waitFor();
    await page.getByRole('button', { name: 'Zoom in (+)', exact: true }).click();
    await page.getByRole('button', { name: 'Zoom in (+)', exact: true }).click();
    const canvas = picture.locator('..');
    const box = await canvas.boundingBox();
    await page.mouse.move(box.x + box.width / 2, box.y + 5);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width / 2 + 100, box.y + 5, { steps: 5 });
    await page.mouse.up();
    assert.equal(await page.getByRole('dialog', { name: 'Diagram viewer' }).count(), 1);
    assert.ok((await picture.evaluate((el) => new DOMMatrix(el.style.transform).m41)) > 50);
    await page.getByRole('button', { name: 'Fit', exact: true }).click();
    assert.match(await picture.getAttribute('style'), /translate3d\(0px, 0px, 0px\)/);
    await page.close();
});

test('touch pinch can continue as a one-finger pan without jumping', async () => {
    const page = await browser.newPage({
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
    });
    await page.goto(origin);
    await page.waitForFunction(() => window.openPanViewer);
    await page.evaluate(() => window.openPanViewer());
    const picture = page.getByRole('img', { name: 'Pan fixture' });
    await picture.waitFor();
    const box = await picture.boundingBox();
    const x = box.x + box.width / 2,
        y = box.y + box.height / 2;
    const cdp = await page.context().newCDPSession(page);
    const point = (id, offset) => ({ id, x: x + offset, y });
    await cdp.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [point(1, -40), point(2, 40)],
    });
    await cdp.send('Input.dispatchTouchEvent', {
        type: 'touchMove',
        touchPoints: [point(1, -90), point(2, 90)],
    });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [point(1, -90)] });
    await page.evaluate(() => new Promise(requestAnimationFrame));
    const before = await picture.evaluate((el) => new DOMMatrix(el.style.transform).m41);
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [point(1, -50)] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [point(1, -30)] });
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await page.evaluate(() => new Promise(requestAnimationFrame));
    const after = await picture.evaluate((el) => new DOMMatrix(el.style.transform).m41);
    assert.ok(after - before >= 20 && after - before <= 80, `pan delta ${after - before}`);
    await page.close();
});

test('MCP rich-content guide examples render a table and an editable diagram', async () => {
    const source = await readFile(
        path.join(root, '../wp-content/plugins/iarf-network/inc/class-mcp-server.php'),
        'utf8',
    );
    const guide = source
        .split('private static function rich_content_guide_resource()')[1]
        .split('GUIDE;')[0];
    const html = [...guide.matchAll(/```html\n([\s\S]*?)\n```/g)].map((match) => match[1]).join('');
    assert.ok(html.includes('<table>') && html.includes('iarf-mermaid'));
    const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
    await page.goto(origin);
    await page.waitForFunction(() => window.mountPost);
    await page.evaluate((html) => window.mountPost(html), html);
    assert.equal(await page.locator('table tr').count(), 3);
    await page.locator('figure.iarf-mermaid').scrollIntoViewIfNeeded();
    assert.equal(
        await page
            .locator('table td')
            .nth(1)
            .evaluate((el) => getComputedStyle(el).textAlign),
        'right',
    );
    await page.locator('figure[data-iarf-mermaid-state="rendered"] svg').waitFor();
    await page.locator('.iarf-mermaid-rendered').click({ position: { x: 5, y: 5 } });
    await page.getByRole('dialog', { name: 'Diagram viewer' }).waitFor();
    await page.close();
});
