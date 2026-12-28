import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// TR-32a: the shared <iarf-passage-editor> inside the app. The vendored module
// defines the element once when the PassageEditor wrapper imports it, the
// appearance bundle carries review.css in, and the element renders in the
// app's light DOM in both modes, takes typing, and holds an IME composition
// back until compositionend.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;

const entry = `
import { createRoot } from 'react-dom/client';
import { PassageEditor } from '@/features/translations/PassageEditor';
import './src/shared/appearance/appearance.css';
// The route chunk carries review.css (TranslationsPage imports it); the
// fixture stands in for that chunk.
import '../wp-content/plugins/iarf-network/inc/review-v1/ui/review.css';

const params = new URLSearchParams(location.search);
const mode = params.get('mode') === 'dark' ? 'dark' : 'light';
// The leading-break case: an English that opens with a line break, and a translation whose text
// does not match the English tags, so all of it is put into the first gap.
const passage =
    params.get('case') === 'leading-break'
        ? { format: 'html', label: 'Body', line_breaks: null, source: '\\n<b>Hello</b> everyone' }
        : { format: 'plain', label: 'Body', line_breaks: null, source: 'Hello everyone' };
window.fixture = { values: [], element: null };
const host = document.getElementById('root');
host.className = 'iarf-network';
host.setAttribute('data-iarf-appearance', 'v1');
host.setAttribute('data-iarf-mode', mode);
createRoot(host).render(
    <PassageEditor
        passage={passage}
        value="Bonjour tout le monde"
        lang="fr"
        dir="ltr"
        register={(element) => { window.fixture.element = element; }}
        onInput={(element) => window.fixture.values.push(element.value)}
    />,
);
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-translations-editor-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'translations-editor-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outdir: directory,
        entryNames: 'main',
        alias: { '@': path.join(root, 'src') },
        loader: { '.css': 'css', '.scss': 'css' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else if (req.url === '/main.css') {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(path.join(directory, 'main.css')).catch(() => ''));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><link rel="stylesheet" href="/main.css"></head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',nonce:'fixture',user_id:7,app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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

async function openEditor(mode) {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${origin}/?mode=${mode}`);
    const editor = page.locator('iarf-passage-editor');
    await expect(editor).toBeVisible();
    const defined = await page.evaluate(
        () => window.customElements.get('iarf-passage-editor') !== undefined,
    );
    assert.equal(defined, true, 'the element is defined');
    const field = editor.locator('textarea.iarf-review-field');
    await expect(field).toBeVisible();
    return { page, editor, field, errors };
}

test('renders with the baseline value and takes typing in light mode', async () => {
    const { page, field, errors } = await openEditor('light');
    try {
        assert.equal(await field.inputValue(), 'Bonjour tout le monde');
        await field.click();
        await field.pressSequentially(' !', { delay: 10 });
        await expect
            .poll(() => page.evaluate(() => window.fixture.values))
            .toContain('Bonjour tout le monde !');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a translation that does not match the English tags stays visible when the English opens with a line break', async () => {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(`${origin}/?mode=light&case=leading-break`);
        const editor = page.locator('iarf-passage-editor');
        await expect(editor).toBeVisible();
        // The text went into the first gap that is shown; a hidden gap would drop it from the page.
        await expect(editor).toContainText('Bonjour tout le monde');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('holds an IME composition back until compositionend', async () => {
    const { page, field, errors } = await openEditor('light');
    try {
        await field.click();
        await field.evaluate((textarea) => {
            textarea.dispatchEvent(new CompositionEvent('compositionstart', { bubbles: true }));
            textarea.value += 'かな';
            textarea.dispatchEvent(
                new InputEvent('input', {
                    bubbles: true,
                    cancelable: true,
                    data: 'かな',
                    isComposing: true,
                }),
            );
        });
        assert.deepEqual(await page.evaluate(() => window.fixture.values), []);
        await field.evaluate((textarea) => {
            textarea.dispatchEvent(
                new CompositionEvent('compositionend', { bubbles: true, data: 'かな' }),
            );
        });
        await expect
            .poll(() => page.evaluate(() => window.fixture.values))
            .toEqual(['Bonjour tout le mondeかな']);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('review.css reaches the editor and follows the mode', async () => {
    const backgrounds = {};
    for (const mode of ['light', 'dark']) {
        const { page, field } = await openEditor(mode);
        try {
            backgrounds[mode] = await field.evaluate(
                (textarea) => getComputedStyle(textarea).backgroundColor,
            );
        } finally {
            await page.close();
        }
    }
    assert.match(backgrounds.light, /^rgb\(/);
    assert.notEqual(backgrounds.dark, backgrounds.light);
});
