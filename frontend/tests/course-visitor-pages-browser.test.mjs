import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import { course as courseFixture } from './helpers/course-timezone-fixture.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { expect } from '@playwright/test';

// The course page for people without its content yet: what a session is about, why it is closed,
// and where enrolling leaves them. The real page, with only the server's answers stubbed.
const root = path.resolve(import.meta.dirname, '..');
let browser;
let bundle;
let css;

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{BrowserRouter,Route,Routes}from'react-router';
import CourseView from'./src/features/lms/pages/CourseView';
import{RouteLoadingSessionProvider}from'./src/shared/components/RouteLoadingSessionProvider';
import{mountFeedbackSystem}from'./src/shared/feedback';
mountFeedbackSystem();
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><BrowserRouter><RouteLoadingSessionProvider><Routes>
<Route path="/network/courses/:id" element={<CourseView/>}/><Route path="/network/courses/:id/content" element={<CourseView/>}/><Route path="/network/courses/:id/content/:session" element={<CourseView/>}/>
</Routes></RouteLoadingSessionProvider></BrowserRouter></QueryClientProvider>);`,
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        format: 'esm',
        outdir: 'out',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        loader: { '.woff2': 'empty', '.woff': 'empty', '.svg': 'empty', '.png': 'empty' },
        define: { 'process.env.NODE_ENV': '"production"', 'import.meta.env.DEV': 'false' },
        logLevel: 'silent',
    });
    bundle = result.outputFiles.find((file) => file.path.endsWith('.js')).text;
    css = result.outputFiles.find((file) => file.path.endsWith('.css'))?.text ?? '';
    browser = await chromium.launch({ headless: true });
});
after(() => browser?.close());

const day = 86_400_000;
const at = (days) => new Date(Date.now() + days * day).toISOString();
const unit = (id, extra = {}) => ({
    id,
    slug: `session-${id}`,
    title: `Session ${id}`,
    sort_order: id,
    parent_id: 0,
    type: 'live',
    duration_minutes: 60,
    start_date: at(id),
    attachments: [],
    occurrences: [],
    media_tracks: [],
    ...extra,
});
const speaker = {
    id: 5,
    name: 'Ada Lovelace',
    role: 'speaker',
    bio: '<p>Writes about engines.</p>',
};

/** Opens a course address; `course` and `settings` say who is reading. */
async function open(address, { course = {}, settings = {}, mobile = false } = {}) {
    const answer = {
        ...courseFixture,
        id: 1,
        slug: 'freedom',
        title: 'On freedom',
        access_mode: 'enrollment',
        is_enrolled: false,
        capabilities: { ...courseFixture.capabilities, can_view_content: false, can_enroll: false },
        syllabus: [
            unit(1),
            unit(2, {
                description: '<p>What freedom meant to the prophets.</p>',
                effective_contributors: [speaker],
            }),
        ],
        user_progress: [],
        ...course,
    };
    const sent = [];
    const page = await browser.newPage({
        viewport: mobile ? { width: 360, height: 740 } : { width: 1360, height: 900 },
        locale: 'en-GB',
    });
    page.setDefaultTimeout(6000);
    const held = { release: () => {} };
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (!url.pathname.startsWith('/wp-json/'))
            return route.fulfill({
                contentType: 'text/html',
                body: `<!doctype html><html lang="en"><head><style>*{box-sizing:border-box}${css}</style></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify({ user_id: 0, root: '/wp-json/', app_root: '/network', nonce: 'x', login_url: '/wp-login.php', register_url: '/register', ...settings })};</script></body></html>`,
            });
        const where = url.pathname.replace('/wp-json/', '');
        if (request.method() !== 'GET') {
            sent.push(`${request.method()} ${where}`);
            if (where.endsWith('/progress')) {
                await new Promise((resolve) => (held.release = resolve));
                return route.fulfill({ status: 500, json: { message: 'No.' } });
            }
            answer.is_enrolled = true;
            answer.capabilities = {
                ...answer.capabilities,
                can_view_content: true,
                can_enroll: false,
            };
            return route.fulfill({ json: { status: 'active' } });
        }
        if (/^iarf-lms\/v1\/courses\/(by-slug\/)?[^/]+$/.test(where))
            return route.fulfill({ json: answer });
        return route.fulfill({ json: where.endsWith('/languages') ? [] : {} });
    });
    await page.goto(`http://network.test${address}`);
    await page.addScriptTag({ type: 'module', content: bundle });
    return { page, sent, held };
}

const member = { user_id: 7, user_slug: 'grace', approval_status: 'approved' };

test('a visitor reads what the session is about and who leads it, then how to take part', async () => {
    const { page } = await open('/network/courses/freedom/content/session-2/');
    await expect(page.getByRole('heading', { name: 'About this session' })).toBeVisible();
    await expect(page.getByText('What freedom meant to the prophets.')).toBeVisible();
    await expect(page.getByText('Ada Lovelace').first()).toBeVisible();
    const about = await page.getByText('What freedom meant to the prophets.').boundingBox();
    const signIn = page.getByRole('link', { name: 'Sign in', exact: true }).last();
    assert.ok(about.y < (await signIn.boundingBox()).y, 'the introduction comes first');
    assert.match(
        await signIn.getAttribute('href'),
        /redirect_to=.*%2Fnetwork%2Fcourses%2Ffreedom%2Fcontent%2Fsession-2/,
    );
    await page.close();
});

test('a session that says nothing in the calendar shows only the notice', async () => {
    const { page } = await open('/network/courses/freedom/content/session-1/');
    await expect(page.getByRole('heading', { name: 'Sign in and enrol' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'About this session' })).toHaveCount(0);
    await page.close();
});

test('a member learns that a course is full or closed instead of being told to enrol', async () => {
    const full = await open('/network/courses/freedom/content/session-2/', {
        settings: member,
        course: { is_full: true },
    });
    await expect(full.page.getByRole('heading', { name: 'All places are taken' })).toBeVisible();
    await expect(full.page.getByText(/Enrol to access/)).toHaveCount(0);
    await full.page.getByRole('link', { name: 'About this course' }).click();
    await expect(full.page).toHaveURL('http://network.test/network/courses/freedom/');
    await expect(full.page.getByRole('heading', { name: 'All places are taken' })).toBeVisible();
    await full.page.close();

    const closed = await open('/network/courses/freedom/content/session-2/', { settings: member });
    await expect(closed.page.getByRole('heading', { name: 'Enrolment is closed' })).toBeVisible();
    await closed.page.close();
});

test('after enrolling on a session the reader stays on it', async () => {
    const { page, sent } = await open('/network/courses/freedom/content/session-2/', {
        settings: member,
        course: {
            capabilities: {
                ...courseFixture.capabilities,
                can_view_content: false,
                can_enroll: true,
            },
        },
    });
    await page.getByRole('button', { name: 'Enrol now' }).click();
    await page.getByRole('button', { name: 'Skip Tour' }).click();
    await expect(page.getByRole('button', { name: 'Skip Tour' })).toHaveCount(0);
    await expect(page).toHaveURL('http://network.test/network/courses/freedom/content/session-2/');
    assert.match(sent[0], /^POST iarf-lms\/v1\/courses\/.+\/enroll$/);
    await page.close();
});

test('a tick shows at once and goes back when the server refuses it', async () => {
    const { page, held } = await open('/network/courses/freedom/content/session-2/', {
        settings: member,
        course: {
            is_enrolled: true,
            capabilities: { ...courseFixture.capabilities, can_view_content: true },
        },
    });
    await page.getByRole('button', { name: 'Mark as Complete' }).click();
    // The answer is still on its way.
    await expect(page.getByRole('button', { name: 'Mark Incomplete' })).toBeVisible();
    held.release();
    await expect(page.getByText('Failed to update progress', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Mark as Complete' })).toBeVisible();
    await page.close();
});

test('a planned recording is called late only once it is', async () => {
    const past = (days) => ({
        settings: member,
        course: {
            is_enrolled: true,
            capabilities: { ...courseFixture.capabilities, can_view_content: true },
            recording_plan: 'planned',
            syllabus: [unit(2, { start_date: at(-days), recording_plan: 'planned' })],
        },
    });
    const recent = await open('/network/courses/freedom/content/session-2/', past(3));
    await expect(recent.page.getByText('Please check back later.')).toBeVisible();
    await recent.page.close();
    const old = await open('/network/courses/freedom/content/session-2/', past(120));
    await expect(old.page.getByText('No recording has been added.')).toBeVisible();
    await expect(old.page.getByText('Please check back later.')).toHaveCount(0);
    await old.page.close();
});

test('on a small phone Join stays whole in the scrolled row while another session is live', async () => {
    const { page } = await open('/network/courses/freedom/content/session-2/', {
        mobile: true,
        settings: member,
        course: {
            is_enrolled: true,
            capabilities: { ...courseFixture.capabilities, can_view_content: true },
            syllabus: [
                unit(1, {
                    title: 'A long title for the session that is live at this moment',
                    start_date: new Date(Date.now() - 600_000).toISOString(),
                    zoom_join_url: 'https://zoom.example/j/1',
                }),
                unit(2, { description: `<p>${'Words about freedom. '.repeat(400)}</p>` }),
            ],
        },
    });
    await page.getByText('Words about freedom.').first().waitFor();
    await page.evaluate(() => window.scrollTo(0, 1500));
    const join = page.locator('.course-sticky-row .course-join-button');
    await expect(join).toBeVisible();
    const box = await join.boundingBox();
    assert.ok(
        box.x >= 0 && box.x + box.width <= 360,
        `Join spans ${box.x} to ${box.x + box.width}`,
    );
    await page.close();
});
