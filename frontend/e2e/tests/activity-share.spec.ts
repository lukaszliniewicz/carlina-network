import { expect, test, type Page } from '@playwright/test';

type Payload = Record<string, unknown>;

async function installFixture(page: Page, options: { failCourses?: boolean; failShare?: boolean } = {}) {
    const state = { ...options, requests: [] as Payload[], posts: [] as Payload[], unexpected: [] as string[] };
    const available = { id: 12, title: 'Freedom course', capabilities: { can_join_discussion: true } };
    await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== 'http://127.0.0.1:4187') {
            state.unexpected.push(request.url());
            await route.abort();
            return;
        }
        const json = (body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
        if (url.pathname === '/wp-json/buddypress/v1/groups') {
            await json([{ id: 12, name: 'Working group' }]);
        } else if (url.pathname === '/wp-json/iarf-lms/v1/courses') {
            if (state.failCourses) {
                await json({ message: 'Courses unavailable' }, 503);
                return;
            }
            await json(url.searchParams.get('scope') === 'instructor'
                ? [available, { id: 15, title: 'Managed draft', capabilities: { can_join_discussion: true } }]
                : [available, { id: 13, title: 'Restricted course', capabilities: { can_join_discussion: false } }, { id: 14, title: 'Missing permissions' }]);
        } else if (url.pathname === '/wp-json/iarf-lms/v1/courses/12/activity') {
            await json(state.posts.filter(post => post.tags === 'course-12,type:discussion'));
        } else if (url.pathname === '/wp-json/iarf/v1/activity' && request.method() === 'POST') {
            const payload = request.postDataJSON() as Payload;
            state.requests.push(payload);
            if (state.failShare) {
                await json({ code: 'rest_forbidden', message: 'Course access was revoked.', data: { status: 403 } }, 403);
                return;
            }
            const activity = {
                ...payload, id: 81, user_id: 7, date: '2026-09-05T04:00:00Z',
                shared_activity: { id: 17, type: 'activity_update', user_name: 'Original author', date: '2026-09-05T03:00:00Z', content: { rendered: '<p>Original source post</p>' } },
            };
            state.posts.push(activity);
            await json(activity);
        } else if (url.pathname.startsWith('/wp-json/')) {
            state.unexpected.push(request.url());
            await json({ message: 'Unexpected fixture API request' }, 404);
        } else {
            await route.continue();
        }
    });
    await page.goto('/activity-share.html');
    await expect(page.getByRole('dialog', { name: 'Share Post' })).toBeVisible();
    return state;
}

test('course shares include the original card and refresh the mounted course feed', async ({ page }) => {
    const state = await installFixture(page);
    const destination = page.getByLabel('Share To');
    await expect(destination.locator('option[value="course:12"]')).toHaveCount(1);
    await expect(destination.locator('option[value="course:15"]')).toHaveCount(1);
    await expect(destination.locator('option[value="course:13"]')).toHaveCount(0);
    await expect(destination.locator('option[value="course:14"]')).toHaveCount(0);
    await expect(destination.locator('option[value="group:12"]')).toHaveCount(1);
    await destination.selectOption('course:12');
    await page.getByLabel('Message (Optional)').fill('For our discussion');
    await expect(page.getByText('Access restrictions on the original post still apply.', { exact: false })).toBeVisible();
    await page.getByRole('button', { name: 'Share Now' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByRole('region', { name: 'Course feed' }).getByText('Original source post')).toBeVisible();
    expect(state.requests).toEqual([{
        type: 'activity_share', secondary_item_id: 17, content: 'For our discussion', component: 'activity', item_id: 0,
        tags: 'course-12,type:discussion', hide_sitewide: true,
    }]);
    expect(state.unexpected).toEqual([]);
});

for (const [destination, component, itemId] of [['profile', 'activity', 0], ['group:12', 'groups', 12]] as const) {
    test(`${destination} sharing remains supported without course tags`, async ({ page }) => {
        const state = await installFixture(page);
        await page.getByLabel('Share To').selectOption(destination);
        await page.getByRole('button', { name: 'Share Now' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        expect(state.requests).toEqual([{
            type: 'activity_share', secondary_item_id: 17, content: '', component, item_id: itemId,
        }]);
        expect(state.unexpected).toEqual([]);
    });
}

test('a failed course lookup has a retry and does not disable profile sharing', async ({ page }) => {
    const state = await installFixture(page, { failCourses: true });
    const alert = page.getByRole('alert').filter({ hasText: 'Could not load course feeds.' });
    await expect(alert).toBeVisible();
    await expect(page.getByLabel('Share To')).toHaveValue('profile');
    await expect(page.getByRole('button', { name: 'Share Now' })).toBeEnabled();
    state.failCourses = false;
    await alert.getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByLabel('Share To').locator('option[value="course:12"]')).toHaveCount(1);
    await expect(alert).toHaveCount(0);
    expect(state.requests).toHaveLength(0);
    expect(state.unexpected).toEqual([]);
});

test('server denial preserves the selected course and message without public fallback', async ({ page }) => {
    const state = await installFixture(page, { failShare: true });
    await page.getByLabel('Share To').selectOption('course:12');
    await page.getByLabel('Message (Optional)').fill('Keep my message');
    await page.getByRole('button', { name: 'Share Now' }).click();
    await expect.poll(() => state.requests.length).toBe(1);
    await expect(page.getByRole('button', { name: 'Share Now' })).toBeEnabled();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(page.getByLabel('Share To')).toHaveValue('course:12');
    await expect(page.getByLabel('Message (Optional)')).toHaveValue('Keep my message');
    expect(state.posts).toHaveLength(0);
    expect(state.unexpected).toEqual([]);
});
