import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { expect } from '@playwright/test';
import { field, member, open, save } from './helpers/managed-profile-fixture.mjs';

const link = (id, service, name, value = '') =>
    field(id, `profile.${service}`, name, 'text', value, {
        type: 'url',
        value_kind: 'url',
        semantic_role: `link.${service}`,
    });
const languages = JSON.parse(
    readFileSync(
        new URL(
            '../../wp-content/plugins/iarf-network/inc/profiles/data/languages.json',
            import.meta.url,
        ),
        'utf8',
    ),
).map(({ name }, index) => ({ id: 500 + index, name }));

async function edit(fields, options, check) {
    const data = member();
    data.xprofile_groups[0].fields = fields;
    const session = await open({ member: data, own: true, ...options });
    try {
        await check(session);
        assert.deepEqual(session.errors, []);
        assert.equal(
            await session.page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
            false,
        );
    } finally {
        await session.context.close();
    }
}

test('only links in use take a row; adding one opens it and puts the cursor there', () =>
    edit(
        [
            link(1, 'website', 'Website', 'https://example.org/'),
            link(2, 'linkedin', 'LinkedIn'),
            field(3, 'profile.other', 'Interests', 'text', 'Rivers'),
            link(4, 'orcid', 'ORCID'),
        ],
        { width: 390 },
        async ({ page, calls, data }) => {
            await expect(page.getByRole('textbox')).toHaveCount(2);
            await expect(page.getByRole('textbox', { name: 'Website' })).toHaveValue(
                'https://example.org/',
            );
            await page.getByRole('button', { name: 'LinkedIn', exact: true }).click();
            const box = page.getByRole('textbox', { name: 'LinkedIn' });
            await expect(box).toBeFocused();
            await box.fill('@ada');
            await page.getByRole('button', { name: 'Remove Website' }).click();
            await expect(page.getByRole('textbox', { name: 'Website' })).toHaveCount(0);
            await expect(page.getByRole('button', { name: 'Website', exact: true })).toBeVisible();

            await save(page).click();
            await expect(page.getByText('Editor closed.')).toBeVisible();
            assert.deepEqual(calls, [
                {
                    fields: { 'profile.website': '', 'profile.linkedin': '@ada' },
                    ...data.profile_catalogue,
                },
            ]);
        },
    ));

test('a row that was opened and left empty is nothing to save', () =>
    edit([link(1, 'facebook', 'Facebook')], {}, async ({ page }) => {
        await page.getByRole('button', { name: 'Facebook', exact: true }).click();
        await expect(save(page)).toBeDisabled();
    }));

test('a refused address is explained beside its own row and kept', () =>
    edit(
        [link(1, 'linkedin', 'LinkedIn', 'https://www.linkedin.com/in/ada')],
        {
            respond: () => ({
                status: 400,
                data: {
                    code: 'profile_values_invalid',
                    message: 'Check the fields below.',
                    data: {
                        status: 400,
                        errors: { 'profile.linkedin': 'Enter an address for this service.' },
                        codes: { 'profile.linkedin': 'profile_link_wrong_host' },
                    },
                },
            }),
        },
        async ({ page }) => {
            const box = page.getByRole('textbox', { name: 'LinkedIn' });
            await box.fill('https://example.org/ada');
            await save(page).click();
            await expect(page.getByText('Enter an address for this service.')).toBeVisible();
            await expect(box).toHaveValue('https://example.org/ada');
            await expect(box).toHaveAttribute('aria-invalid', 'true');
        },
    ));

test('languages are found by the reader’s own word and stored by their English name', () =>
    edit(
        [
            field(1, 'profile.languages', 'Języki', 'multi_choice', ['Polish'], {
                semantic_role: 'languages',
                options: languages,
            }),
        ],
        { locale: 'pl_PL' },
        async ({ page, calls }) => {
            const search = page.getByRole('combobox', { name: 'Języki' });
            await expect(page.getByRole('listitem').filter({ hasText: /^polski$/i })).toBeVisible();
            await search.fill('niem');
            await page.getByRole('option', { name: 'niemiecki', exact: true }).click();
            await search.fill('polsk');
            await expect(page.getByRole('option')).toHaveCount(0);
            await search.fill('francuski');
            await search.press('Enter');
            await page.getByRole('button', { name: 'Remove polski' }).click();
            await save(page).click();
            await expect(page.getByText('Editor closed.')).toBeVisible();
            assert.deepEqual(calls[0].fields, { 'profile.languages': ['German', 'French'] });
        },
    ));
