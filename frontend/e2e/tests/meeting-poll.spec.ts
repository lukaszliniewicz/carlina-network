import { expect, test, type Page } from '@playwright/test';
import {
    attentionPollFixture,
    calledPollFixture,
    completedPollFixture,
    notRequestedPollFixture,
    schedulingPollFixture,
} from '../fixtures/scheduling-poll';
import type { SchedulerPoll, SchedulerPollResponseInput } from '../../src/api/polls';

// Dates follow the browser's region in an English interface, so the region and zone are fixed here.
test.use({ locale: 'en-GB', timezoneId: 'Europe/Warsaw' });

test.beforeEach(async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
});

async function stubPoll(page: Page, initial: SchedulerPoll = schedulingPollFixture) {
    let poll = structuredClone(initial);
    const votes: Array<Pick<SchedulerPollResponseInput, 'selected_options' | 'none_available'>> =
        [];
    await page.route('**/wp-json/**', async (route) => {
        const path = new URL(route.request().url()).pathname;
        if (route.request().method() === 'GET') {
            await route.fulfill({ json: path.includes('/iarf-polls/v1/polls/') ? poll : [] });
            return;
        }
        expect(path).toBe(`/wp-json/iarf-polls/v1/polls/${poll.id}/responses`);
        expect(route.request().method()).toBe('POST');
        const payload = route.request().postDataJSON() as SchedulerPollResponseInput;
        expect(payload.expected_options_revision).toBe(poll.options_revision);
        const selected = payload.selected_options;
        votes.push({ selected_options: selected, none_available: payload.none_available });
        const response = {
            response_id: 100,
            participant_name: 'Meeting Owner',
            selected_options: selected,
            none_available: payload.none_available,
        };
        poll = {
            ...poll,
            current_user_response: response,
            responses: [
                ...(poll.responses || []).filter((item) => item.response_id !== 100),
                response,
            ],
        };
        await route.fulfill({ json: poll });
    });
    return votes;
}

async function openPoll(page: Page, mode: 'light' | 'dark' = 'dark', state = 'open') {
    await page.goto(`/appearance-meetings.html?poll=${state}`);
    await page
        .getByRole('button', {
            name: mode === 'dark' ? 'Dark fixture' : 'Light fixture',
            exact: true,
        })
        .click();
    await expect(
        page.getByRole('heading', { name: schedulingPollFixture.title, exact: true }),
    ).toBeVisible();
}

async function assertContained(page: Page, fullscreen: boolean) {
    const geometry = await page.getByRole('dialog').evaluate((element) => {
        const rect = element.getBoundingClientRect();
        return {
            x: rect.x,
            y: rect.y,
            width: rect.width,
            height: rect.height,
            viewportWidth: innerWidth,
            viewportHeight: innerHeight,
            scrollWidth: element.scrollWidth,
            clientWidth: element.clientWidth,
        };
    });
    expect(geometry.x).toBeGreaterThanOrEqual(0);
    expect(geometry.y).toBeGreaterThanOrEqual(0);
    expect(geometry.x + geometry.width).toBeLessThanOrEqual(geometry.viewportWidth + 1);
    expect(geometry.y + geometry.height).toBeLessThanOrEqual(geometry.viewportHeight + 1);
    expect(geometry.scrollWidth).toBeLessThanOrEqual(geometry.clientWidth + 1);
    if (fullscreen) {
        expect(geometry.x).toBe(0);
        expect(geometry.y).toBe(0);
        expect(geometry.width).toBeCloseTo(geometry.viewportWidth, 0);
        expect(geometry.height).toBeCloseTo(geometry.viewportHeight, 0);
    }
    await expect(page.locator('html')).toHaveCSS('overflow', 'hidden');
}

for (const mode of ['light', 'dark'] as const) {
    test(`desktop: clear overflow, pinned names and last-date navigation (${mode})`, async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1155, height: 945 });
        await stubPoll(page);
        await openPoll(page, mode);
        await assertContained(page, false);
        expect((await page.getByRole('dialog').boundingBox())!.width).toBeGreaterThan(1100);
        await expect(page.getByRole('heading', { name: 'Date and time', exact: true })).toHaveCount(
            0,
        );
        await expect(page.getByRole('link', { name: 'Open poll', exact: true })).toHaveCount(0);
        const next = page.getByRole('button', { name: 'Show later dates', exact: true });
        await expect(next).toBeEnabled();
        await expect(page.getByText(/Dates 1–\d+ of 13/)).toBeVisible();
        const pinned = page.getByRole('columnheader', { name: 'Participant', exact: true });
        const left = (await pinned.boundingBox())!.x;
        await page.getByRole('button', { name: 'More dates to the right', exact: true }).click();
        await expect
            .poll(async () =>
                page
                    .getByRole('region', { name: 'Availability by participant and date' })
                    .evaluate((el) => el.scrollLeft),
            )
            .toBeGreaterThan(100);
        expect((await pinned.boundingBox())!.x).toBeCloseTo(left, 0);
        await expect(next).toBeDisabled();
        await expect(
            page.getByRole('button', { name: 'More dates to the right', exact: true }),
        ).toHaveCount(0);
        await expect(page.getByText(/Dates \d+–13 of 13/)).toBeVisible();
        await page.getByRole('region', { name: 'Availability by participant and date' }).focus();
        const previousOffset = await page
            .getByRole('region', { name: 'Availability by participant and date' })
            .evaluate((el) => el.scrollLeft);
        await page.keyboard.press('ArrowLeft');
        await expect
            .poll(async () =>
                page
                    .getByRole('region', { name: 'Availability by participant and date' })
                    .evaluate((el) => el.scrollLeft),
            )
            .toBeLessThan(previousOffset);
        const previous = page.getByRole('button', { name: 'Show earlier dates', exact: true });
        await previous.click();
        await expect(previous).toBeDisabled();
        await next.click();
        await expect(next).toBeDisabled();
        await previous.click();
        await expect(previous).toBeDisabled();
        await page.screenshot({
            path: `e2e/test-results/meeting-poll-desktop-${mode}.png`,
            style: '[aria-label="Appearance fixture"] { visibility: hidden; }',
        });
    });

    test(`mobile: vertical voting preserves choices across views and submits once (${mode})`, async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const votes = await stubPoll(page);
        await openPoll(page, mode);
        await assertContained(page, true);
        await expect(page.getByRole('tab', { name: 'Scheduling', exact: true })).toBeInViewport();
        await expect(page.getByRole('checkbox')).toHaveCount(14);
        await expect(
            page.getByRole('region', { name: 'Availability by participant and date' }),
        ).toBeHidden();
        await page
            .getByRole('checkbox', { name: /^Available on / })
            .first()
            .check();
        await page
            .getByRole('checkbox', { name: /^Available on / })
            .last()
            .check();
        await page.getByRole('button', { name: 'All responses', exact: true }).click();
        await expect(page.getByRole('checkbox', { name: /^Available on / }).first()).toBeChecked();
        await expect(page.getByRole('checkbox', { name: /^Available on / }).last()).toBeChecked();
        await page.getByRole('button', { name: 'Your availability', exact: true }).click();
        await expect(page.getByRole('checkbox', { name: /^Available on / }).first()).toBeChecked();
        await expect(page.getByRole('checkbox', { name: /^Available on / }).last()).toBeChecked();
        await page.screenshot({
            path: `e2e/test-results/meeting-poll-mobile-${mode}.png`,
            style: '[aria-label="Appearance fixture"] { visibility: hidden; }',
        });
        await page.getByRole('button', { name: 'Submit vote', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Save changes', exact: true })).toBeVisible();
        expect(votes).toEqual([
            { selected_options: ['2026-11-23 12:30', '2026-12-05 12:30'], none_available: false },
        ]);
        await page.getByRole('combobox', { name: 'Display dates in timezone' }).selectOption('UTC');
        await expect(page.getByRole('checkbox', { name: /^Available on / }).first()).toBeChecked();
    });
}

test('empty submission is explained inline without a network write', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const votes = await stubPoll(page);
    await openPoll(page);
    await page.getByRole('button', { name: 'Submit vote', exact: true }).click();
    await expect(page.getByRole('alert')).toHaveText(
        'Choose at least one date or select “None of these dates work”.',
    );
    await expect(page.getByRole('alert')).toBeInViewport();
    expect(votes).toEqual([]);
});

for (const width of [390, 1155]) {
    test(`explicit none response is saved, restored and editable at ${width}px`, async ({
        page,
    }) => {
        await page.setViewportSize({ width, height: 945 });
        const votes = await stubPoll(page);
        await openPoll(page);
        const none = page.getByRole('checkbox', { name: 'None of these dates work', exact: true });
        const dates = page.getByRole('checkbox', { name: /^Available on / });
        await dates.first().check();
        await none.check();
        await expect(dates.first()).not.toBeChecked();
        await expect(dates.last()).not.toBeChecked();
        if (width < 768) {
            await page.getByRole('button', { name: 'All responses', exact: true }).click();
            await expect(none).toBeChecked();
            await page.getByRole('button', { name: 'Your availability', exact: true }).click();
        }
        await page.getByRole('button', { name: 'Submit vote', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Save changes', exact: true })).toBeVisible();
        expect(votes).toEqual([{ selected_options: [], none_available: true }]);
        await page.reload();
        await expect(none).toBeChecked();
        if (width < 768)
            await page.getByRole('button', { name: 'All responses', exact: true }).click();
        const savedRow = page.getByRole('row').filter({ hasText: 'Meeting Owner' });
        await expect(savedRow).toContainText('No dates work');
        await expect(savedRow.locator('td').getByText('Available', { exact: true })).toHaveCount(0);
        await dates.first().check();
        await expect(none).not.toBeChecked();
        await page.getByRole('button', { name: 'Save changes', exact: true }).click();
        await expect(savedRow).not.toContainText('No dates work');
        expect(votes[1]).toEqual({ selected_options: ['2026-11-23 12:30'], none_available: false });
        await none.check();
        await expect(dates.first()).not.toBeChecked();
        await page.getByRole('button', { name: 'Save changes', exact: true }).click();
        await expect(savedRow).toContainText('No dates work');
        expect(votes[2]).toEqual({ selected_options: [], none_available: true });
    });
}

test('an unsaved empty ballot never silently becomes a none response', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const votes = await stubPoll(page);
    await openPoll(page);
    const none = page.getByRole('checkbox', { name: 'None of these dates work', exact: true });
    await none.check();
    await none.uncheck();
    await page.getByRole('button', { name: 'Submit vote', exact: true }).click();
    await expect(page.getByRole('alert')).toHaveText(
        'Choose at least one date or select “None of these dates work”.',
    );
    expect(votes).toEqual([]);
});

test('stale none responses require reviewing the changed dates', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    let revised = false;
    const replies: SchedulerPollResponseInput[] = [];
    const updated: SchedulerPoll = {
        ...schedulingPollFixture,
        options_revision: '2'.repeat(64),
        poll_options: [
            ...schedulingPollFixture.poll_options,
            {
                value: '2026-12-06 12:30',
                label: '2026-12-06 12:30',
                start_at: '2026-12-06T12:30:00Z',
                timezone: 'UTC',
                date_only: false,
            },
        ],
    };
    await page.route('**/wp-json/**', async (route) => {
        const path = new URL(route.request().url()).pathname;
        if (route.request().method() === 'GET') {
            await route.fulfill({
                json: path.includes('/iarf-polls/v1/polls/')
                    ? revised
                        ? updated
                        : schedulingPollFixture
                    : [],
            });
            return;
        }
        expect(path).toBe('/wp-json/iarf-polls/v1/polls/90/responses');
        const payload = route.request().postDataJSON() as SchedulerPollResponseInput;
        replies.push(payload);
        if (payload.expected_options_revision !== updated.options_revision) {
            revised = true;
            await route.fulfill({
                status: 409,
                json: {
                    code: 'poll_options_changed',
                    message:
                        'The offered dates have changed. Review the latest dates before responding.',
                },
            });
            return;
        }
        updated.current_user_response = {
            response_id: 100,
            participant_name: 'Meeting Owner',
            selected_options: [],
            none_available: true,
        };
        updated.responses = [...(updated.responses || []), updated.current_user_response];
        await route.fulfill({ json: updated });
    });
    await openPoll(page);
    const none = page.getByRole('checkbox', { name: 'None of these dates work', exact: true });
    await none.check();
    await page.getByRole('button', { name: 'Submit vote', exact: true }).click();
    await expect(page.getByRole('checkbox', { name: /^Available on / })).toHaveCount(14);
    await expect(none).not.toBeChecked();
    expect(replies[0].expected_options_revision).toBe(schedulingPollFixture.options_revision);
    await none.check();
    await page.getByRole('button', { name: 'Submit vote', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Save changes', exact: true })).toBeVisible();
    expect(replies[1].expected_options_revision).toBe(updated.options_revision);
    expect(replies[1].none_available).toBe(true);
});

test('a saved none response remains clear when editing is disabled', async ({ page }) => {
    await stubPoll(page, {
        ...schedulingPollFixture,
        settings: { ...schedulingPollFixture.settings, allow_vote_editing: false },
        current_user_response: {
            response_id: 100,
            participant_name: 'Meeting Owner',
            selected_options: [],
            none_available: true,
        },
        responses: [
            ...(schedulingPollFixture.responses || []),
            {
                response_id: 100,
                participant_name: 'Meeting Owner',
                selected_options: [],
                none_available: true,
            },
        ],
    });
    await openPoll(page);
    await expect(page.getByRole('checkbox')).toHaveCount(0);
    await expect(
        page.getByText('Your response: none of these dates work.', { exact: true }),
    ).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: 'Meeting Owner' })).toContainText(
        'No dates work',
    );
});

test('confirmed schedule leads, original responses are read-only and follow-up remains visible', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1155, height: 945 });
    const votes = await stubPoll(page, calledPollFixture);
    await openPoll(page, 'dark', 'called');
    await expect(page.getByRole('region', { name: 'Confirmed meeting schedule' })).toContainText(
        '25 November 2026',
    );
    await expect(page.getByRole('region', { name: 'Meeting follow-up status' })).toContainText(
        'In progress · 0 of 1 complete',
    );
    await expect(
        page.getByRole('button', { name: 'Reschedule / reopen poll', exact: true }),
    ).toBeVisible();
    const followUp = page.getByRole('region', { name: 'Meeting follow-up status' });
    await expect(followUp.locator('details')).not.toHaveAttribute('open');
    const reopen = page.getByRole('button', { name: 'Reschedule / reopen poll', exact: true });
    expect(await reopen.evaluate((el) => el.getBoundingClientRect().y)).toBeLessThan(
        await followUp.evaluate((el) => el.getBoundingClientRect().y),
    );
    await reopen.click();
    await expect(
        page.getByRole('heading', { name: 'Reschedule Meeting Poll', exact: true }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Close poll dialog', exact: true }).click();
    await expect(page.getByRole('checkbox')).toHaveCount(0);
    await expect(page.getByRole('table')).toBeHidden();
    await page.getByText('View original poll responses', { exact: true }).click();
    await expect(page.getByRole('table')).toBeVisible();
    await expect(
        page.getByRole('columnheader', { name: /25 November 2026.*Confirmed/ }),
    ).toBeVisible();
    await expect(page.getByRole('checkbox')).toHaveCount(0);
    await expect(page.getByRole('button', { name: /Submit vote|Save changes/ })).toHaveCount(0);
    await page.screenshot({ path: 'e2e/test-results/meeting-poll-confirmed.png' });
    expect(votes).toEqual([]);
});

for (const width of [390, 1440]) {
    for (const fixture of [
        calledPollFixture,
        attentionPollFixture,
        completedPollFixture,
        notRequestedPollFixture,
    ]) {
        test(`confirmed follow-up surfaces stay themed (${width}px, ${fixture.completion?.status})`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 945 });
            await stubPoll(page, fixture);
            await openPoll(page, 'dark', 'called');
            const panel = page.getByRole('region', { name: 'Meeting follow-up status' });
            const details = panel.locator('details');
            const summary = panel.locator('summary');
            await expect(details).not.toHaveAttribute('open');
            if (fixture.completion?.status === 'needs_attention')
                await expect(summary).toContainText('Needs attention');
            if (fixture.completion?.status === 'completed')
                await expect(summary).toContainText('3 complete · 1 skipped');
            await summary.press('Enter');
            await expect(details).toHaveAttribute('open', '');
            for (const mode of ['dark', 'light', 'dark'] as const) {
                await page
                    .getByRole('button', {
                        name: mode === 'dark' ? 'Dark fixture' : 'Light fixture',
                        exact: true,
                    })
                    .click();
                await expect(details).toHaveCSS(
                    'background-color',
                    mode === 'dark' ? 'rgb(13, 20, 28)' : 'oklch(0.985 0.002 247.839)',
                );
                await expect(summary).toContainText('Meeting follow-up');
                if (fixture.completion?.effects.length)
                    await expect(panel.getByRole('listitem').first()).toBeVisible();
                else await expect(panel).toContainText('No follow-up actions were requested.');
                await expect(
                    page.getByRole('button', { name: 'Copy poll link', exact: true }),
                ).toBeVisible();
                await assertContained(page, width < 768);
            }
            await summary.press('Space');
            await expect(details).not.toHaveAttribute('open');
        });
    }
    for (const state of ['open', 'called']) {
        test(`copy poll link preserves the scheduling destination (${width}px, ${state})`, async ({
            page,
            context,
            baseURL,
        }) => {
            await page.setViewportSize({ width, height: 945 });
            await context.grantPermissions(['clipboard-read', 'clipboard-write']);
            const votes = await stubPoll(
                page,
                state === 'open' ? schedulingPollFixture : calledPollFixture,
            );
            await openPoll(page, 'dark', state);
            await page.getByRole('button', { name: 'Copy poll link', exact: true }).click();
            await expect
                .poll(() => page.evaluate(() => navigator.clipboard.readText()))
                .toBe(`${baseURL}/network/groups/european-chapters/meetings/72/scheduling/`);
            expect(votes).toEqual([]);
        });
    }
}

test('copy poll link offers a selectable link when clipboard access is blocked', async ({
    page,
    baseURL,
}) => {
    const votes = await stubPoll(page, calledPollFixture);
    await page.goto('/appearance-meetings.html?poll=called&clipboard=blocked&access=member');
    await page.getByRole('button', { name: 'Dark fixture', exact: true }).click();
    await page.getByRole('button', { name: 'Copy poll link', exact: true }).click();
    const fallback = page.getByRole('dialog', { name: 'Copy poll link', exact: true });
    await expect(fallback.getByRole('textbox', { name: 'Poll link', exact: true })).toHaveValue(
        `${baseURL}/network/groups/european-chapters/meetings/72/scheduling/`,
    );
    await fallback.getByRole('button', { name: 'Done', exact: true }).click();
    await expect(fallback).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Copy poll link', exact: true })).toBeFocused();
    expect(votes).toEqual([]);
});

test('closed polls and votes locked by the organizer have no editable ballot', async ({ page }) => {
    for (const state of ['closed', 'locked'] as const) {
        const poll: SchedulerPoll = {
            ...schedulingPollFixture,
            status: state === 'closed' ? 'closed' : 'open',
            settings: { ...schedulingPollFixture.settings, allow_vote_editing: false },
            current_user_response: {
                response_id: 100,
                participant_name: 'Meeting Owner',
                selected_options: ['2026-11-23 12:30'],
            },
        };
        await stubPoll(page, poll);
        await openPoll(page);
        if (state === 'closed')
            await page.getByText('View original poll responses', { exact: true }).click();
        await expect(page.getByRole('checkbox')).toHaveCount(0);
        await expect(page.getByRole('button', { name: /Submit vote|Save changes/ })).toHaveCount(0);
        await expect(
            page.getByText(
                state === 'closed'
                    ? 'This poll is closed. Voting has ended.'
                    : 'Your vote is saved. The organizer has disabled vote editing.',
                { exact: true },
            ),
        ).toBeVisible();
        await page.unrouteAll();
    }
});

test('small polls need no overflow cue and keyboard focus stays inside the modal', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await stubPoll(page, {
        ...schedulingPollFixture,
        poll_options: schedulingPollFixture.poll_options.slice(0, 2),
    });
    await openPoll(page);
    await expect(page.getByRole('button', { name: 'Show later dates', exact: true })).toHaveCount(
        0,
    );
    await expect(
        page.getByRole('button', { name: 'More dates to the right', exact: true }),
    ).toHaveCount(0);
    const close = page.getByRole('button', { name: 'Close meeting', exact: true });
    await close.focus();
    await page.keyboard.press('Shift+Tab');
    await expect(
        page.getByRole('combobox', { name: 'Choose the final meeting date' }),
    ).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(close).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.locator('html')).not.toHaveCSS('overflow', 'hidden');
});

for (const viewport of [
    { width: 320, height: 640 },
    { width: 740, height: 390 },
    { width: 768, height: 1024 },
]) {
    test(`poll stays contained at ${viewport.width}×${viewport.height}`, async ({ page }) => {
        await page.setViewportSize(viewport);
        await stubPoll(page);
        await openPoll(page);
        await assertContained(page, viewport.width < 768);
        await page
            .getByRole('combobox', { name: 'Choose the final meeting date' })
            .selectOption('2026-11-23 12:30');
        const confirmation = page.getByRole('dialog', {
            name: 'Schedule this meeting',
            exact: true,
        });
        await expect(confirmation).toBeVisible();
        await expect(
            confirmation.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeInViewport();
        await expect(
            confirmation.getByRole('button', { name: 'Call meeting date', exact: true }),
        ).toBeInViewport();
        await expect(
            confirmation.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(confirmation).toHaveCount(0);
        await expect(page.getByRole('dialog')).toBeVisible();
    });
}
