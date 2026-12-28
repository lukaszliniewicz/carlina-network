import assert from 'node:assert/strict';
import { test } from 'node:test';
import { expect } from '@playwright/test';
import { field, member, open, save } from './helpers/managed-profile-fixture.mjs';

// "Who can see this", in the profile editor.
const own = ['loggedin', 'friends', 'adminsonly'];
const visibility = (level, choices = own) => ({
    level,
    can_change: choices.length > 0,
    choices,
});
const profile = () => ({
    ...member(),
    xprofile_groups: [
        {
            id: 1,
            name: 'Contact',
            fields: [
                field(1, 'profile.name', 'Full name', 'text', 'Ada Fixture'),
                field(2, 'profile.phone', 'Phone number', 'text', '555 0100', {
                    visibility: visibility('loggedin'),
                }),
                field(3, 'profile.bio', 'About me', 'textarea', 'I build things.', {
                    visibility: visibility('public', ['public', ...own]),
                }),
                field(4, 'profile.country', 'Country', 'text', 'Poland', {
                    visibility: visibility('loggedin', []),
                }),
                field(5, 'profile.interests', 'Interests', 'multi_choice', ['Reading'], {
                    options: [{ id: 51, name: 'Reading' }],
                    visibility: visibility('adminsonly'),
                }),
            ],
        },
    ],
});
const control = (page, name) => page.getByRole('button', { name: `Who can see ${name}` });
const choice = (page, name) => page.getByRole('menuitemradio', { name, exact: true });

async function session(options, run) {
    const opened = await open({ member: profile(), own: true, ...options });
    try {
        await run(opened);
        assert.deepEqual(opened.errors, []);
    } finally {
        await opened.context.close();
    }
}

test('a member changes who sees a field and saves only that', () =>
    session({}, async ({ page, calls, data }) => {
        await expect(control(page, 'Phone number')).toHaveText('All members');
        await expect(save(page)).toBeDisabled();
        await control(page, 'Phone number').click();
        await expect(choice(page, 'All members')).toBeFocused();
        await expect(page.getByText('Site administrators can still see it.')).toBeVisible();
        await choice(page, 'Only me').click();
        await expect(control(page, 'Phone number')).toHaveText('Only me');
        await expect(control(page, 'Phone number')).toBeFocused();
        await save(page).click();
        await expect(page.getByText('Editor closed.')).toBeVisible();
        assert.deepEqual(calls, [
            {
                fields: {},
                visibility: { 'profile.phone': 'adminsonly' },
                ...data.profile_catalogue,
            },
        ]);
    }));

test('choosing the saved level again leaves nothing to save', () =>
    session({}, async ({ page }) => {
        await control(page, 'Phone number').click();
        await choice(page, 'My friends').click();
        await expect(save(page)).toBeEnabled();
        await control(page, 'Phone number').click();
        await choice(page, 'All members').click();
        await expect(save(page)).toBeDisabled();
    }));

test('the menu works from the keyboard', () =>
    session({}, async ({ page }) => {
        await control(page, 'Phone number').focus();
        await page.keyboard.press('Enter');
        await expect(choice(page, 'All members')).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await expect(choice(page, 'Only me')).toBeFocused();
        await page.keyboard.press('Home');
        await page.keyboard.press('ArrowDown');
        await expect(choice(page, 'My friends')).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(page.getByRole('menu')).toHaveCount(0);
        await expect(control(page, 'Phone number')).toBeFocused();
        await expect(control(page, 'Phone number')).toHaveText('All members');
    }));

test('only a field printed on public pages offers visitors, and a fixed level is a statement', () =>
    session({}, async ({ page }) => {
        await control(page, 'About me').click();
        await expect(page.getByRole('menuitemradio')).toHaveCount(4);
        await expect(choice(page, 'Everyone, including visitors')).toBeFocused();
        await page.keyboard.press('Escape');
        await control(page, 'Phone number').click();
        await expect(page.getByRole('menuitemradio')).toHaveCount(3);
        await page.keyboard.press('Escape');
        await expect(control(page, 'Country')).toHaveCount(0);
        await expect(page.getByText('Visible to all members', { exact: true })).toBeVisible();
        await expect(control(page, 'Full name')).toHaveCount(0);
    }));

test('an administrator reads the level of someone else’s field and cannot change it', () => {
    const data = profile();
    for (const item of data.xprofile_groups[0].fields)
        if (item.visibility) item.visibility = visibility(item.visibility.level, []);
    return session({ member: data, own: false }, async ({ page }) => {
        await expect(page.getByRole('button', { name: /Who can see/ })).toHaveCount(0);
        await expect(page.getByText('Visible to the member and administrators')).toBeVisible();
    });
});

test('a choice that could not be saved stays on the form, with the reason beside the field', () =>
    session(
        {
            respond: () => ({
                status: 200,
                data: {
                    success: false,
                    status: 'partial_failure',
                    updated: [],
                    persisted: [],
                    failed: [],
                    pending: ['profile.name'],
                    errors: [1],
                    visibility: {
                        persisted: [],
                        failed: ['profile.phone'],
                        pending: ['profile.bio'],
                    },
                },
            }),
        },
        async ({ page, calls }) => {
            await control(page, 'Phone number').click();
            await choice(page, 'Only me').click();
            await save(page).click();
            await expect(
                page.getByText('Who can see this field has not changed yet. Save again to retry.'),
            ).toHaveCount(2);
            await expect(page.getByText('This field has not been saved yet.')).toBeVisible();
            await expect(control(page, 'Phone number')).toHaveText('Only me');
            await save(page).click();
            await expect.poll(() => calls.length).toBe(2);
            assert.deepEqual(calls[1].visibility, { 'profile.phone': 'adminsonly' });
        },
    ));

test('on a phone the menu stays inside the window', () =>
    session({ width: 320 }, async ({ page }) => {
        for (const name of ['Phone number', 'Interests']) {
            await control(page, name).click();
            const box = await page.getByRole('menu').boundingBox();
            assert.ok(box.x >= 0 && box.x + box.width <= 320, `${name}: ${JSON.stringify(box)}`);
            await page.keyboard.press('Escape');
        }
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
            false,
        );
    }));
