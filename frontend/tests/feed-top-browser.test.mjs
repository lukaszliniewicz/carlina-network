import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// What stands above the first post: the choice of theme and view, and the box a post begins in.
const root = path.resolve(import.meta.dirname, '..');
let browser;
let bundle;

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{useState}from'react';import{createRoot}from'react-dom/client';
import ComposerPrompt from'./src/features/activity/components/ComposerPrompt';
import FeedToolbar,{FeedPhoneBar}from'./src/features/activity/components/FeedToolbar';
const note=(...words)=>window.log.push(words.join(' '));
function Page(){const[layout,onLayout]=useState('feed');const[scope,onScope]=useState('all');const filters={layout,onLayout,scope,onScope};
return <><FeedPhoneBar view="All Activity" onBrowse={()=>note('browse')} filters={filters}/><FeedToolbar {...filters}/>
<ComposerPrompt prompt="What's on your mind?" onOpen={kind=>note('open',kind)} polls recommendations onSchedulingPoll={window.full?()=>note('date poll'):undefined} onMeeting={window.full?()=>note('meeting'):undefined}/><output>{layout} {scope}</output></>}
createRoot(document.getElementById('root')).render(<Page/>);`,
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        format: 'esm',
        outdir: 'out',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    bundle = (type) => result.outputFiles.find((file) => file.path.endsWith(type)).text;
    browser = await chromium.launch({ headless: true });
});
after(() => browser?.close());

// The app's stylesheet is built elsewhere; these are the utilities that hide one of the two bars.
const utilities = `.flex{display:flex}.hidden{display:none}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}.relative{position:relative}.absolute{position:absolute}
@media(min-width:1024px){.lg\\:flex{display:flex}.lg\\:hidden{display:none}}
.iarf-ui-button{height:var(--iarf-ui-button-height);padding:0 var(--iarf-ui-button-padding-x);font:600 var(--iarf-ui-button-font-size)/1 sans-serif;display:inline-flex;align-items:center;gap:var(--iarf-ui-button-gap);white-space:nowrap;border:1px solid}`;

async function open({ width = 390, full = false, user = {} } = {}) {
    const page = await browser.newPage({ viewport: { width, height: 800 } });
    await page.setContent(
        `<meta name="viewport" content="width=device-width"><style>${utilities}${bundle('.css')}</style><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.log=[];window.full=${full};window.IARF_Settings=${JSON.stringify({ user_id: 7, user_name: 'Ada Lovelace', user_avatar: '', has_free_library: true, ...user })}</script>`,
    );
    await page.addScriptTag({ type: 'module', content: bundle('.js') });
    await page.getByRole('button', { name: "What's on your mind?" }).waitFor();
    return { page, log: () => page.evaluate(() => window.log.splice(0)) };
}

test('a member without a photo has initials in the post box', async () => {
    const { page } = await open();
    assert.equal(await page.getByRole('img', { name: 'Ada Lovelace' }).textContent(), 'AL');
    assert.equal(await page.locator('.composer-prompt img').count(), 0);
    await page.close();
});

test('on a phone every action shows its word, uncut, in one row', async () => {
    const { page, log } = await open({ full: true });
    const words = await page.locator('.composer-prompt__action > span').evaluateAll((spans) =>
        spans.map((span) => ({
            word: span.textContent,
            cut: span.scrollWidth > span.clientWidth + 1,
            top: Math.round(span.getBoundingClientRect().top),
            height: span.closest('button').getBoundingClientRect().height,
        })),
    );
    assert.deepEqual(
        words.map(({ word }) => word),
        ['Photo', 'Video', 'Link', 'Recommend', 'Poll', 'Meeting'],
    );
    assert.ok(words.every(({ cut, top, height }) => !cut && top === words[0].top && height >= 44));
    for (const name of ['Photo', 'Video', 'Link', 'Meeting'])
        await page.getByRole('button', { name }).click();
    assert.deepEqual(await log(), ['open image', 'open video', 'open link', 'meeting']);
    await page.close();
});

test('recommending asks what, and a poll asks which kind only where there are two', async () => {
    const { page, log } = await open({ full: true });
    for (const [button, item] of [
        ['Recommend', 'Book'],
        ['Recommend', 'Article'],
        ['Recommend', 'Video'],
        ['Poll', 'Opinion poll'],
        ['Poll', 'Scheduling poll'],
    ]) {
        await page.getByRole('button', { name: button }).click();
        await page.getByRole('menuitem', { name: item }).click();
    }
    assert.deepEqual(await log(), [
        'open recommend',
        'open recommend-article',
        'open recommend-video',
        'open poll',
        'date poll',
    ]);
    await page.close();

    const hub = await open({ user: { has_free_library: false } });
    await hub.page.getByRole('button', { name: 'Poll' }).click();
    assert.deepEqual(await hub.log(), ['open poll']);
    assert.equal(await hub.page.getByRole('button', { name: 'Recommend' }).count(), 0);
    await hub.page.close();
});

test('one row on a phone opens the themes and chooses the view; a computer shows it all', async () => {
    const { page, log } = await open();
    assert.equal(await page.getByRole('combobox').isVisible(), false);
    await page.getByRole('button', { name: /All Activity/ }).click();
    assert.deepEqual(await log(), ['browse']);

    const view = page.getByRole('button', { name: 'View' });
    await view.click();
    const checked = () =>
        page.locator('[role="menuitemradio"][aria-checked="true"]').allTextContents();
    assert.deepEqual(await checked(), ['Feed', 'Show: All Activity']);
    await page.getByRole('menuitemradio', { name: 'Topics' }).click();
    await view.click();
    await page.getByRole('menuitemradio', { name: 'Show: Just Discussions' }).click();
    assert.equal(await page.locator('output').textContent(), 'compact discussion');
    await page.close();

    const wide = await open({ width: 1280 });
    assert.equal(await wide.page.getByRole('button', { name: /All Activity/ }).isVisible(), false);
    await wide.page.getByRole('button', { name: 'Topics' }).click();
    assert.equal(
        await wide.page.getByRole('button', { name: 'Topics' }).getAttribute('aria-pressed'),
        'true',
    );
    await wide.page.getByRole('combobox', { name: 'View' }).selectOption('discussion');
    assert.equal(await wide.page.locator('output').textContent(), 'compact discussion');
    await wide.page.close();
});
