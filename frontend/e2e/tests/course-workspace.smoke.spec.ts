import { expect, test } from '@playwright/test';

for (const mobile of [false, true]) {
    test(`draft publication is reachable and queues the saved revision (${mobile ? 'phone' : 'desktop'})`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const reviewToken = '0123456789abcdef'.repeat(4);
        let publicationRequests = 0;
        await page.route('**/*', async (route) => {
            const url = new URL(route.request().url());
            if (url.origin !== 'http://127.0.0.1:4187') return route.abort();
            if (url.pathname === '/wp-json/iarf-lms/v1/courses/42')
                return route.fulfill({
                    json: {
                        id: 42,
                        title: 'Draft awaiting publication',
                        slug: '42',
                        type: 'recorded',
                        status: 'draft',
                        description: '<p>Saved description</p>',
                        source_language: 'en',
                        content_revision: 7,
                        image_url: '',
                        syllabus: [],
                        contributors: [],
                        organisers: [],
                        course_materials: [],
                        feature_flags: { async_publication: true },
                        capabilities: { can_manage_course: true, can_publish: true },
                    },
                });
            if (url.pathname === '/wp-json/iarf-lms/v1/courses/42/publication-preview')
                return route.fulfill({
                    json: {
                        course_id: 42,
                        content_revision: 7,
                        published_revision_id: 0,
                        review_token: reviewToken,
                        draft_changes: {},
                        notification_policy: { announcements: 'default', reminders: 'inherit' },
                        publication_effects: { calendar: [], zoom_policy: 'defer' },
                    },
                });
            if (url.pathname === '/wp-json/iarf-lms/v1/courses/42/publication-requests') {
                publicationRequests++;
                const postData = route.request().postDataJSON();
                expect(postData).toMatchObject({ expected_revision: 7 });
                expect(postData.expected_preview_token).toBe(reviewToken);
                return route.fulfill({
                    status: 202,
                    json: {
                        revision_id: 19,
                        content_revision: 7,
                        revision_state: 'preparing',
                        required_jobs: [],
                    },
                });
            }
            if (url.pathname === '/wp-json/iarf-lms/v1/courses/42/publication-requests/19')
                return route.fulfill({
                    json: {
                        revision_id: 19,
                        content_revision: 7,
                        revision_state: 'published',
                        required_jobs: [],
                    },
                });
            if (url.pathname === '/wp-json/iarf-lms/v1/settings')
                return route.fulfill({ json: { async_publication_enabled: true } });
            if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
            return route.continue();
        });
        await page.goto('/lms.html?workspace=manage');
        const publish = page.getByRole('button', { name: 'Publish', exact: true });
        await expect(publish).toBeVisible();
        if (mobile) {
            const bounds = await publish.boundingBox();
            expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(390);
            await expect(page.getByRole('link', { name: 'Close workspace' })).toBeInViewport();
        }
        await publish.click();
        const panel = page.getByRole('region', { name: 'Course publication' });
        await expect(
            panel.getByRole('button', { name: 'Review publication', exact: true }),
        ).toBeEnabled();
        await page.screenshot({
            path: `e2e/test-results/publication-${mobile ? 'phone' : 'desktop'}.png`,
        });
        await publish.click();
        await page.locator('input[name="title"]').fill('Unsaved title');
        await publish.click();
        await expect(
            panel.getByRole('button', { name: 'Review publication', exact: true }),
        ).toBeDisabled();
        await expect(panel.getByRole('status')).toContainText(
            /Save your changes.*before publishing/,
        );
        expect(publicationRequests).toBe(0);
        await publish.click();
        await page.locator('input[name="title"]').fill('Draft awaiting publication');
        await publish.click();
        await panel.getByRole('button', { name: 'Review publication', exact: true }).click();
        const review = page.getByRole('dialog', { name: 'Review before publishing' });
        await review.getByRole('button', { name: 'Publish the course', exact: true }).click();
        await expect(panel).toContainText('Published');
        expect(publicationRequests).toBe(1);
    });
}

for (const capabilities of [
    { can_manage_course: true, can_publish: false, can_publish_course: true },
    { can_manage_course: true, can_publish: false },
]) {
    test(`explicit publication denial hides the action (${JSON.stringify(capabilities)})`, async ({
        page,
    }) => {
        await page.route('**/*', async (route) => {
            const url = new URL(route.request().url());
            if (url.origin !== 'http://127.0.0.1:4187') return route.abort();
            if (url.pathname === '/wp-json/iarf-lms/v1/courses/42')
                return route.fulfill({
                    json: {
                        id: 42,
                        title: 'Restricted course',
                        slug: '42',
                        type: 'recorded',
                        status: 'draft',
                        content_revision: 7,
                        syllabus: [],
                        contributors: [],
                        organisers: [],
                        course_materials: [],
                        feature_flags: { async_publication: true },
                        capabilities,
                    },
                });
            if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
            return route.continue();
        });
        await page.goto('/lms.html?workspace=manage');
        await expect(
            page.getByRole('heading', { name: 'Restricted course', exact: true }),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Publish', exact: true })).toHaveCount(0);
    });
}

for (const mode of ['manage', 'create']) {
    test(`cover picker is clickable above the ${mode} workspace and preserves the selection`, async ({
        page,
    }) => {
        await page.route('**/*', async (route) => {
            const url = new URL(route.request().url());
            if (url.origin !== 'http://127.0.0.1:4187') return route.abort();
            if (url.pathname === '/fixtures/cover.svg')
                return route.fulfill({
                    contentType: 'image/svg+xml',
                    body: '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="240"><rect width="400" height="240" fill="#2677bd"/></svg>',
                });
            if (url.pathname === '/wp-json/wp/v2/media')
                return route.fulfill({
                    json: [
                        {
                            id: 901,
                            media_type: 'image',
                            mime_type: 'image/svg+xml',
                            title: { rendered: 'Course cover fixture' },
                            source_url: '/fixtures/cover.svg',
                            alt_text: 'Course cover fixture',
                            media_details: {},
                        },
                    ],
                });
            if (url.pathname === '/wp-json/iarf-lms/v1/courses/42')
                return route.fulfill({
                    json: {
                        id: 42,
                        title: 'Workspace cover test',
                        slug: '42',
                        type: 'recorded',
                        status: 'draft',
                        description: '<p>Course description</p>',
                        source_language: 'en',
                        content_revision: 7,
                        image_url: '',
                        syllabus: [],
                        contributors: [],
                        organisers: [],
                        course_materials: [],
                        feature_flags: { localization_editor: true, async_publication: false },
                        capabilities: { can_manage_course: true },
                    },
                });
            if (url.pathname === '/wp-json/iarf-lms/v1/settings')
                return route.fulfill({
                    json: { localization_editor_enabled: true, async_publication_enabled: false },
                });
            if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
            return route.continue();
        });
        await page.goto(`/lms.html?workspace=${mode}`);
        await page.getByRole('button', { name: 'Select Image', exact: true }).first().click();
        await page.getByPlaceholder('Search media...').fill('Course cover');
        await page.getByRole('button', { name: 'Course cover fixture' }).click();
        await page.getByRole('button', { name: 'Use selected image', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Close media library' })).toHaveCount(0);
        await expect(page.locator('input[name="image_attachment_id"]')).toHaveValue('901');
        await expect(page.locator('input[name="image_url"]')).toHaveValue('/fixtures/cover.svg');
        await page.getByRole('button', { name: 'Select Image', exact: true }).first().click();
        await page.getByRole('button', { name: 'Close media library' }).click();
        await expect(page.locator('input[name="image_attachment_id"]')).toHaveValue('901');
        await page.screenshot({ path: `e2e/test-results/cover-${mode}.png` });
        const exit =
            mode === 'manage'
                ? page.getByRole('link', { name: 'Plan & sessions', exact: true })
                : page.getByRole('link', { name: 'Cancel course creation' });
        await exit.click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Keep editing' }).click();
        await expect(page.locator('input[name="image_attachment_id"]')).toHaveValue('901');
    });
}
