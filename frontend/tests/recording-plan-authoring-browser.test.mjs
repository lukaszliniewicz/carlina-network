import assert from 'node:assert/strict';
import path from 'node:path';
import { before, after, test } from 'node:test';
import { chromium } from 'playwright';
import { course, startCourseFixture, viewports } from './helpers/course-timezone-fixture.mjs';

let browser;
before(async () => {
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
});

for (const viewport of viewports)
    for (const mode of ['light', 'dark']) {
        test(`recording-plan defaults and time-slot overrides save and reload in ${mode} at ${viewport.width}px`, async () => {
            const item = structuredClone(course);
            Object.assign(item, {
                recording_plan: 'planned',
                contributors: [],
                organisers: [],
                capabilities: { ...item.capabilities, can_manage_course: true },
                syllabus: [
                    {
                        ...item.syllabus[0],
                        id: 10,
                        slug: 'main-session',
                        title: 'Main session',
                        recording_plan: 'inherit',
                        occurrences: [
                            {
                                ...item.syllabus[0],
                                id: 11,
                                title: 'First slot',
                                recording_plan: 'inherit',
                                occurrences: [],
                            },
                            {
                                ...item.syllabus[0],
                                id: 12,
                                title: 'Second slot',
                                recording_plan: 'not_planned',
                                occurrences: [],
                            },
                        ],
                    },
                ],
            });
            const writes = [];
            const fixture = await startCourseFixture(
                path.resolve(import.meta.dirname, '../dist'),
                item,
                {
                    hideSidebar: true,
                    settings: { is_lms_instructor: true },
                    async handleRequest(request, response, url) {
                        if (!url.pathname.startsWith('/wp-json/')) return false;
                        let data;
                        if (request.method === 'GET' && url.pathname.endsWith('/media-tracks'))
                            data = { tracks: [] };
                        else if (request.method === 'GET' && url.pathname.endsWith('/settings'))
                            data = {
                                recording_plan_default: 'planned',
                                localization_editor_enabled: false,
                                async_publication_enabled: false,
                                partner_learning_enabled: false,
                            };
                        else if (
                            request.method === 'GET' &&
                            url.pathname.includes('/library/authors')
                        )
                            data = [];
                        else if (
                            request.method !== 'GET' &&
                            url.pathname.startsWith('/wp-json/iarf-lms/v1/courses/1')
                        ) {
                            let bytes = '';
                            for await (const chunk of request) bytes += chunk;
                            const body = JSON.parse(bytes || '{}');
                            if (url.pathname.endsWith('/syllabus/preview'))
                                data = {
                                    content_revision: item.content_revision,
                                    current_revision: 'fixture-syllabus',
                                    summary: { delete: 0 },
                                };
                            else if (url.pathname.endsWith('/syllabus')) {
                                writes.push({ kind: 'syllabus', body });
                                for (const row of body.items) {
                                    const stored = item.syllabus.find(
                                        (session) => session.id === row.id,
                                    );
                                    stored.recording_plan = row.recording_plan;
                                    for (const child of row.occurrences || [])
                                        stored.occurrences.find(
                                            (slot) => slot.id === child.id,
                                        ).recording_plan = child.recording_plan;
                                }
                                item.content_revision++;
                                data = { success: true, content_revision: item.content_revision };
                            } else if (url.pathname === '/wp-json/iarf-lms/v1/courses/1') {
                                writes.push({ kind: 'settings', body });
                                item.recording_plan = body.recording_plan;
                                item.content_revision++;
                                data = { success: true, content_revision: item.content_revision };
                            } else return false;
                        } else return false;
                        response.setHeader('Content-Type', 'application/json');
                        response.end(JSON.stringify(data));
                        return true;
                    },
                },
            );
            const page = await browser.newPage({
                viewport,
                colorScheme: mode,
                serviceWorkers: 'block',
            });
            const errors = [];
            page.on('pageerror', (error) => errors.push(String(error)));
            try {
                await page.goto(`${fixture.origin}/network/courses/1/manage/settings`);
                const plan = page.getByRole('combobox', { name: 'Recording plan', exact: true });
                await plan.waitFor({ timeout: 10000 });
                assert.equal(await plan.inputValue(), 'planned');
                await plan.selectOption('not_planned');
                await page.getByRole('button', { name: 'Save settings', exact: true }).click();
                await page
                    .getByRole('button', { name: 'Save settings', exact: true })
                    .waitFor({ state: 'visible' });
                await page.waitForFunction(() =>
                    document.body.textContent.includes('Course settings saved.'),
                );
                assert.equal(writes[0].body.recording_plan, 'not_planned');
                assert.equal(writes[0].body.expected_revision, 7);
                if (viewport.width < 1024)
                    await page
                        .getByRole('button', { name: 'Open management navigation', exact: true })
                        .click();
                await page.getByRole('link', { name: 'Plan & sessions', exact: true }).click();
                await page.getByRole('button', { name: 'Main session', exact: true }).click();
                // The unit's own plan is in its Recording part; each time slot has its own.
                await page.getByRole('button', { name: 'Recording', exact: true }).click();
                const unitPlan = page.locator(
                    '[id$="-recording-body"] .recording-plan-control select',
                );
                const slotPlans = page
                    .locator('[id^="session-"] .recording-plan-control select')
                    .filter({
                        hasNot: page.locator('xpath=ancestor::*[contains(@id, "-recording-body")]'),
                    });
                assert.equal(await page.locator('.recording-plan-control select').count(), 3);
                assert.equal(await unitPlan.count(), 1);
                assert.match(
                    await unitPlan.locator('option:checked').innerText(),
                    /Use item setting — no recordings planned/,
                );
                await unitPlan.selectOption('planned');
                assert.match(
                    await slotPlans.nth(0).locator('option:checked').innerText(),
                    /Use session setting — recordings planned/,
                );
                await slotPlans.nth(0).selectOption('not_planned');
                await page.getByRole('button', { name: 'Save plan', exact: true }).click();
                await page.waitForFunction(() =>
                    document.body.textContent.includes('Course plan saved.'),
                );
                const saved = writes.find((write) => write.kind === 'syllabus').body;
                assert.equal(saved.items[0].recording_plan, 'planned');
                assert.deepEqual(
                    saved.items[0].occurrences.map((slot) => slot.recording_plan),
                    ['not_planned', 'not_planned'],
                );
                await page.reload();
                await page.getByRole('button', { name: 'Main session', exact: true }).click();
                await page.getByRole('button', { name: 'Recording', exact: true }).click();
                assert.equal(await unitPlan.inputValue(), 'planned');
                assert.deepEqual(
                    await slotPlans.evaluateAll((elements) =>
                        elements.map((element) => element.value),
                    ),
                    ['not_planned', 'not_planned'],
                );
                assert.ok(
                    await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
                    'No horizontal overflow',
                );
                assert.deepEqual(errors, []);
                assert.deepEqual(fixture.violations, []);
            } catch (error) {
                console.error(
                    JSON.stringify({
                        url: page.url(),
                        errors,
                        requests: fixture.requests,
                        violations: fixture.violations,
                        text: await page.locator('body').innerText(),
                    }),
                );
                throw error;
            } finally {
                await page.close();
                await fixture.close();
            }
        });
    }
