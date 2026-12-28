import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The list of a group's scheduling polls: what waits for the reader, what was decided, and
// that the whole card is one link with its buttons beside it.
const root = path.resolve(import.meta.dirname, '..');
const modal = path.join(root, 'src/features/polls/components/');
let browser;
let bundle;

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{createMemoryRouter,Outlet,RouterProvider}from'react-router';
import GroupPolls from'./src/features/groups/pages/GroupPolls';
const group={id:12,slug:'interfaith',user_status:{is_admin:window.manager}};
const router=createMemoryRouter([{path:'/polls',element:<Outlet context={{group,accessMode:'full_group'}}/>,children:[{index:true,element:<GroupPolls/>}]}],{initialEntries:['/polls']});
window.router=router;
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><RouterProvider router={router}/></QueryClientProvider>);`,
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
        plugins: [
            {
                name: 'open-poll',
                setup(b) {
                    // The poll itself has its own tests.
                    b.onLoad({ filter: /PollVote\.tsx$/ }, ({ path: file }) =>
                        file.startsWith(modal)
                            ? {
                                  contents: `export default ({pollId})=><p>Ballot {pollId}</p>`,
                                  loader: 'tsx',
                              }
                            : undefined,
                    );
                },
            },
        ],
    });
    bundle = result.outputFiles.find((file) => file.path.endsWith('.js')).text;
    browser = await chromium.launch({ headless: true });
});
after(() => browser?.close());

const poll = (id, title, extra) => ({
    id,
    poll_id: id,
    title,
    status: 'open',
    timezone: 'Europe/Berlin',
    response_count: 3,
    poll_options: [
        { value: 'a', label: 'a', start_at: '2027-02-03T18:00:00Z' },
        { value: 'b', label: 'b', start_at: '2027-02-04T18:00:00Z' },
    ],
    ...extra,
});
const polls = [
    poll(1, 'Closed poll', { status: 'closed', has_answered: true }),
    poll(2, 'Decided poll', { status: 'called', selected_option: 'b', has_answered: false }),
    poll(3, 'Answered poll', { has_answered: true }),
    poll(4, 'New poll', { has_answered: false }),
];

async function open({ manager = false } = {}) {
    const page = await browser.newPage({ timezoneId: 'Europe/Berlin', locale: 'en-GB' });
    await page.route('**/*', (route) =>
        route.request().url().includes('/wp-json/')
            ? route.fulfill({ json: polls })
            : route.fulfill({
                  contentType: 'text/html',
                  body: `<!doctype html><html lang="en"><body><style>.relative{position:relative}.z-10{z-index:10}.after\\:absolute::after{content:'';position:absolute}.after\\:inset-0::after{inset:0}</style><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.manager=${manager};window.IARF_Settings={user_id:7,root:'/wp-json/',app_root:'/network'};</script></body></html>`,
              }),
    );
    await page.goto('http://network.test/');
    await page.addScriptTag({ type: 'module', content: bundle });
    await page.getByRole('heading', { level: 3 }).first().waitFor();
    return page;
}

test('polls that wait for you come first, and each card says where its poll stands', async () => {
    const page = await open();
    const cards = await page.getByRole('listitem').allInnerTexts();
    assert.deepEqual(
        cards.map((card) => card.split('\n')[0]),
        ['New poll', 'Answered poll', 'Closed poll', 'Decided poll'],
    );
    assert.match(cards[0], /Waiting for your answer/);
    assert.match(cards[1], /Open, you have answered/);
    assert.match(cards[2], /Closed/);
    assert.match(cards[3], /Decided: .*4.*Feb.*19:00/);
    await page.close();
});

test('a poll opens by keyboard and anywhere on its card, and Back returns to the list', async () => {
    const page = await open();
    await page.getByRole('link', { name: 'New poll' }).focus();
    await page.keyboard.press('Enter');
    await page.getByText('Ballot 4').waitFor();
    await page.getByRole('button', { name: 'Back to Polls' }).click();

    const card = page.getByRole('listitem').filter({ hasText: 'Answered poll' });
    await card.click();
    await page.getByText('Ballot 3').waitFor();
    await page.close();
});

test('the buttons name their poll and do not open it', async () => {
    const page = await open({ manager: true });
    await page.context().grantPermissions([]);
    for (const name of ['Copy App Link: New poll', 'Edit Poll: New poll', 'Delete Poll: New poll'])
        assert.equal(await page.getByRole('button', { name, exact: true }).count(), 1, name);
    await page.getByRole('button', { name: 'Copy App Link: New poll' }).click();
    assert.equal(await page.evaluate(() => window.router.state.location.search), '');
    await page.close();

    const member = await open();
    assert.equal(await member.getByRole('button', { name: /Edit Poll|Delete Poll/ }).count(), 0);
    await member.close();
});
