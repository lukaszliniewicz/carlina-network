import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { chromium } from 'playwright';
import { startParticipationFixture } from './helpers/participation-fixture.mjs';

let browser;
before(async () => {
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
});

for (const width of [1440, 390]) {
    test(`leave confirmation, cancellation, failure, rejoin and parent navigation at ${width}px`, async () => {
        const fixture = await startParticipationFixture(
            path.resolve(import.meta.dirname, '../dist'),
        );
        const page = await browser.newPage({
            viewport: { width, height: 1000 },
            colorScheme: 'dark',
            serviceWorkers: 'block',
        });
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        try {
            await page.goto(`${fixture.origin}/network/courses/1/content/?lang=en`);
            // The session's title is the banner's h1 (lessons plan 6.2).
            await page
                .getByRole('heading', { name: 'Main session', exact: true, level: 1 })
                .waitFor();
            assert.match(page.url(), /\/content\/main-session\/\?lang=en$/);
            await page
                .getByRole('button', { name: 'Leave Shared conversation series', exact: true })
                .click();
            const dialog = page.getByRole('dialog', { name: 'Leave this series?' });
            await dialog.waitFor();
            await dialog
                .getByText('Missed a session? There’s no need to leave.', { exact: true })
                .waitFor();
            await dialog.getByRole('link', { name: 'View recordings' }).waitFor();
            assert.equal(
                await dialog
                    .getByRole('button', { name: 'Stay registered' })
                    .evaluate((button) => document.activeElement === button),
                true,
            );
            await page.keyboard.press('Escape');
            assert.equal(await dialog.count(), 0);
            assert.equal(fixture.state.leaves, 0);
            await page
                .getByRole('button', { name: 'Leave Shared conversation series', exact: true })
                .click();
            fixture.state.failLeave = true;
            await dialog.getByRole('button', { name: 'Leave this series', exact: true }).click();
            await page.getByText('Fixture leave failed.', { exact: true }).waitFor();
            assert.equal(await dialog.isVisible(), true);
            fixture.state.failLeave = false;
            await dialog.getByRole('button', { name: 'Leave this series', exact: true }).click();
            await page.getByRole('button', { name: 'Enrol now', exact: true }).waitFor();
            assert.equal(fixture.state.joined, false);
            assert.equal(
                await page
                    .getByRole('button', { name: 'Leave Shared conversation series' })
                    .count(),
                0,
            );
            await page.getByRole('button', { name: 'Enrol now', exact: true }).click();
            await page.getByRole('heading', { name: "You're Enrolled!" }).waitFor();
            assert.equal(fixture.state.joined, true);
            await page.getByRole('button', { name: 'Skip Tour' }).click();
            await page
                .getByRole('heading', { name: 'Main session', exact: true, level: 1 })
                .waitFor();
            await page.goto(`${fixture.origin}/network/courses/1/content/second-slot/?lang=en`);
            // A time slot's page leads with its session; the slot's name is the line under it.
            await page.waitForURL(/second-slot/);
            await page
                .locator('.course-hero .course-next-session-when, .course-hero .course-unit-held')
                .getByText('Second time slot', { exact: true })
                .waitFor();
            assert.match(page.url(), /second-slot/);
            assert.deepEqual(errors, []);
            assert.deepEqual(fixture.violations, []);
        } finally {
            await page.close();
            await fixture.close();
        }
    });
}

test('My Learning cards offer Continue and the same leave information', async () => {
    const fixture = await startParticipationFixture(path.resolve(import.meta.dirname, '../dist'));
    const page = await browser.newPage({
        viewport: { width: 1440, height: 1000 },
        serviceWorkers: 'block',
    });
    try {
        await page.goto(`${fixture.origin}/network/courses`);
        await page.getByRole('button', { name: 'My Learning', exact: true }).click();
        await page.getByRole('link', { name: 'Continue', exact: true }).waitFor();
        assert.match(
            await page.getByRole('link', { name: 'Continue', exact: true }).getAttribute('href'),
            /\/content\//,
        );
        await page
            .getByRole('button', { name: 'Leave Shared conversation series', exact: true })
            .click();
        const dialog = page.getByRole('dialog', { name: 'Leave this series?' });
        await dialog
            .getByText('Missed a session? There’s no need to leave.', { exact: true })
            .waitFor();
        await dialog.getByRole('button', { name: 'Leave this series', exact: true }).click();
        await page
            .getByRole('link', { name: 'Continue', exact: true })
            .waitFor({ state: 'detached' });
        assert.equal(fixture.state.joined, false);
        assert.deepEqual(fixture.violations, []);
    } finally {
        await page.close();
        await fixture.close();
    }
});

for (const plan of ['planned', 'not_planned', 'unspecified']) {
    for (const surface of ['item', 'My Learning']) {
        test(`leave information follows ${plan} policy from ${surface}`, async () => {
            const fixture = await startParticipationFixture(
                path.resolve(import.meta.dirname, '../dist'),
            );
            fixture.item.recording_plan = plan;
            fixture.item.syllabus = fixture.item.syllabus.slice(0, 1);
            const page = await browser.newPage({ serviceWorkers: 'block', colorScheme: 'dark' });
            try {
                await page.goto(
                    `${fixture.origin}/network/courses${surface === 'item' ? '/1/' : ''}`,
                );
                if (surface === 'My Learning')
                    await page.getByRole('button', { name: 'My Learning', exact: true }).click();
                await page
                    .getByRole('button', { name: 'Leave Shared conversation series', exact: true })
                    .click();
                const dialog = page.getByRole('dialog', { name: 'Leave this series?' });
                await dialog.waitFor();
                if (plan === 'planned')
                    await dialog
                        .getByText(
                            'Recordings are planned for this series. Check the session pages for availability.',
                            { exact: true },
                        )
                        .waitFor();
                else assert.equal(await dialog.getByText(/Recordings are planned/).count(), 0);
                assert.equal(
                    await dialog.getByRole('link', { name: 'View recordings' }).count(),
                    0,
                );
                await dialog.getByRole('button', { name: 'Stay registered', exact: true }).click();
                assert.equal(fixture.state.leaves, 0);
                assert.deepEqual(fixture.violations, []);
            } finally {
                await page.close();
                await fixture.close();
            }
        });
    }
}
