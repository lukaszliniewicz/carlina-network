import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';

// The pictures of a post wherever it is shown, and choosing them for a new one, by keyboard too.
const root = path.resolve(import.meta.dirname, '..');
let browser;
let bundle;

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{useState}from'react';
import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{MemoryRouter}from'react-router';
import FocusReplyModal from'./src/shared/components/FocusReplyModal';
import ActivityCardFactory from'./src/shared/components/ActivityCardFactory';
import PostUpdateModal from'./src/shared/components/PostUpdateModal';
import{UndoProvider}from'./src/shared/context/UndoContext';
import{mountFeedbackSystem}from'./src/shared/feedback';
mountFeedbackSystem();
const picture=(id,name)=>({id,name,type:'image/png',url:'/p/'+id+'.png'});
const post={id:1,user_id:2,user_name:'Ann',content:'<p>What do you think?</p>',date:'2026-12-01T10:00:00Z',component:'activity',iarf_attachments:[picture(11,'Poster'),picture(12,'Back')],comments:[{id:3,user_id:4,user_name:'Bo',content:'<p>See this</p>',date:'2026-12-01T11:00:00Z',iarf_attachments:[{id:13,name:'Notes.pdf',type:'application/pdf',url:'/p/notes.pdf'}]}]};
const share={id:9,type:'activity_share',shared_activity:{...post,content:{rendered:'<p>Poster below</p>'}}};
function Focus(){const[open,setOpen]=useState(true);return <FocusReplyModal isOpen={open} onClose={()=>setOpen(false)} rootItem={post} replyingToItem={null} onReplySubmit={async()=>{}} isSending={false}/>}
const views={focus:<Focus/>,share:<ActivityCardFactory activity={share}/>};
const type=location.hash.slice(1);
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><MemoryRouter><UndoProvider>{views[type]||<PostUpdateModal isOpen type={type} showTopic themes={[{slug:'news',label:'News'}]} courseContext={{isInstructor:true}} onClose={()=>{}} onPost={async()=>{}}/>}</UndoProvider></MemoryRouter></QueryClientProvider>);`,
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        format: 'esm',
        outdir: 'out',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        loader: { '.woff2': 'empty', '.png': 'empty', '.svg': 'empty' },
        define: { 'process.env.NODE_ENV': '"production"', 'import.meta.env.DEV': 'false' },
        logLevel: 'silent',
    });
    bundle = result.outputFiles.find((file) => file.path.endsWith('.js')).text;
    browser = await chromium.launch({ headless: true });
});
after(() => browser?.close());

const PIXEL = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    'base64',
);
const media = [21, 22].map((id) => ({
    id,
    slug: `file-${id}`,
    title: { rendered: `File ${id}` },
    media_type: 'image',
    mime_type: 'image/png',
    alt_text: '',
    source_url: `/p/${id}.png`,
}));

async function open(view, viewport = { width: 1200, height: 800 }) {
    const page = await browser.newPage({ locale: 'en-GB', viewport });
    page.setDefaultTimeout(5000);
    await page.route('**/*', (route) => {
        const url = new URL(route.request().url());
        if (url.pathname.startsWith('/p/'))
            return route.fulfill({ contentType: 'image/png', body: PIXEL });
        if (url.pathname.includes('/wp/v2/media'))
            return route.fulfill({ json: media, headers: { 'X-WP-TotalPages': '1' } });
        if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
        return route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><html lang="en"><head><style>@media(min-width:768px){.md\\:hidden{display:none}.md\\:flex{display:flex!important}}.hidden{display:none}</style></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:7,root:'/wp-json/',app_root:'/network',nonce:'x'};</script></body></html>`,
        });
    });
    await page.goto(`http://network.test/#${view}`);
    await page.addScriptTag({ type: 'module', content: bundle });
    return page;
}

test('Focus view shows the photos and files of the post and its replies', async () => {
    const page = await open('focus');
    const focus = page.getByRole('dialog').first();
    await expect(focus.getByRole('link', { name: /Notes\.pdf/ })).toBeVisible();
    const photo = focus.getByRole('button', { name: 'Open photo 2 of 2' });
    await photo.focus();
    await page.keyboard.press('Enter');
    const viewer = page.getByRole('dialog', { name: 'Image viewer' });
    await expect(viewer.getByText('2 / 2')).toBeVisible();
    // Escape closes the viewer only, and focus goes back to the photo.
    await page.keyboard.press('Escape');
    await expect(viewer).toHaveCount(0);
    await expect(photo).toBeFocused();
    await expect(focus).toBeVisible();
    await page.close();
});

test('a shared post shows its photos even when it has text', async () => {
    const page = await open('share');
    await expect(page.getByText('Poster below')).toBeVisible();
    await page.getByRole('button', { name: 'Open photo 1 of 2' }).click();
    await expect(page.getByRole('dialog', { name: 'Image viewer' })).toBeVisible();
    await page.close();
});

test('every field of the composer has a name', async () => {
    for (const [view, names] of Object.entries({
        text: ['Theme', 'Topic Title (optional)', 'Tags (Optional)', 'Post Content'],
        link: ['Link URL', 'Link Title (Override)', 'Post Content'],
        poll: ['Question', 'Option 1', 'Option 2', 'Description (Optional)'],
    })) {
        const page = await open(view);
        for (const name of names)
            await expect(
                page
                    .getByLabel(name, { exact: name !== 'Question' && name !== 'Link URL' })
                    .first(),
            ).toBeVisible();
        if (view === 'text')
            await expect(
                page.getByRole('checkbox', { name: 'Mark as Announcement' }),
            ).toHaveAccessibleDescription(/notify all students/);
        const unnamed = await page.evaluate(() =>
            [
                ...document.querySelectorAll(
                    'input:not([type=hidden]):not([type=file]),select,textarea',
                ),
            ]
                .filter((field) => field.offsetParent)
                .filter(
                    (field) =>
                        !field.labels?.length &&
                        !field.ariaLabel &&
                        !field.getAttribute('aria-labelledby'),
                )
                .map((field) => field.outerHTML.slice(0, 120)),
        );
        assert.deepEqual(unnamed, [], view);
        await page.close();
    }
});

test('the editor shows its prompt until something is written', async () => {
    const page = await open('text');
    const editor = page.getByRole('textbox', { name: 'Post Content' });
    await expect(editor).toHaveAttribute('data-placeholder', 'Write your post...');
    await editor.click();
    await page.keyboard.type('Hello');
    await expect(editor).not.toHaveAttribute('data-placeholder');
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.press('Backspace');
    await expect(editor).toHaveAttribute('data-placeholder', 'Write your post...');
    await page.close();
});

test('a photo is chosen from the library with the keyboard, and on a phone its details are a step', async () => {
    const page = await open('image', { width: 390, height: 800 });
    await page.getByRole('button', { name: 'Choose photos or diagrams' }).press('Enter');
    const library = page.getByRole('dialog').last();
    const [first, second] = ['File 21', 'File 22'].map((name) =>
        library.getByRole('button', { name }),
    );
    await first.press('Space');
    await second.press('Space');
    await expect(first).toHaveAttribute('aria-pressed', 'true');
    await expect(second).toHaveAttribute('aria-pressed', 'true');
    await expect(library.getByLabel('Alt Text')).toBeHidden();
    const details = library.getByRole('button', { name: 'File details' });
    await details.click();
    await expect(library.getByLabel('Alt Text')).toBeVisible();
    await library.getByRole('button', { name: 'Back to the files' }).click();
    await expect(library.getByLabel('Alt Text')).toBeHidden();
    await library.getByRole('button').last().click();
    await expect(page.getByRole('button', { name: 'Remove image' })).toHaveCount(2);
    await expect(page.getByRole('button', { name: 'Change Selection' })).toBeVisible();
    await page.close();
});
