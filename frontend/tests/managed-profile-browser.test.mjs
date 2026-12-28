import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mkdir } from 'node:fs/promises';
import path from 'node:path';
import { expect } from '@playwright/test';
import { field, member, open, save } from './helpers/managed-profile-fixture.mjs';

for (const width of [1280, 390])
    test(`managed editor ${width}: prefill, no-op and read-only policies`, async () => {
        const { page, context, calls, errors } = await open({ width });
        try {
            await expect(page.getByRole('textbox', { name: 'Full name' })).toHaveValue(
                'Ada Fixture',
            );
            await expect(page.getByRole('textbox', { name: 'About me' })).toHaveValue(
                'I work with people and not machines.',
            );
            await expect(page.getByRole('spinbutton', { name: 'Member number' })).toHaveValue('0');
            await expect(page.getByLabel('Joining date')).toHaveValue('2024-02-29');
            await expect(page.getByRole('combobox', { name: 'Country' })).toHaveValue('US');
            await expect(
                page.getByRole('option', { name: 'US (saved value)', exact: true }),
            ).toBeDisabled();
            await expect(
                page.getByRole('checkbox', { name: 'Reading', exact: true }),
            ).toBeChecked();
            await expect(
                page.getByRole('checkbox', { name: 'Old choice (saved value)', exact: true }),
            ).toBeChecked();
            assert.equal(
                await page
                    .getByRole('textbox', { name: 'Required legacy detail' })
                    .getAttribute('required'),
                null,
            );
            await expect(page.getByText('Preserved archived information')).toBeVisible();
            await expect(page.getByText('Preserved inapplicable information')).toBeVisible();
            await expect(page.getByText('Preserved unknown information')).toBeVisible();
            await expect(page.getByRole('textbox', { name: 'Old note', exact: true })).toHaveCount(
                0,
            );
            await expect(save(page)).toBeDisabled();
            assert.equal(
                await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            if (process.env.IARF_PROFILE_SCREENSHOTS) {
                await mkdir(process.env.IARF_PROFILE_SCREENSHOTS, { recursive: true });
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_PROFILE_SCREENSHOTS,
                        `managed-editor-${width}.png`,
                    ),
                    fullPage: true,
                });
            }
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await expect(page.getByText('Editor closed.')).toBeVisible();
            assert.deepEqual(calls, []);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

test('managed editor accepts a bare website address in its shared URL control', async () => {
    const data = member();
    data.xprofile_groups[0].fields.push(
        field(11, 'profile.website', 'Website', 'url', '', {
            semantic_role: 'link.website',
        }),
    );
    const { page, context, calls, errors } = await open({ member: data });
    try {
        await page.getByRole('button', { name: 'Website', exact: true }).click();
        const website = page.getByLabel('Website', { exact: true });
        assert.equal(await website.getAttribute('type'), 'text');
        assert.equal(await website.getAttribute('inputmode'), 'url');
        await website.fill('example.org');
        await save(page).click();
        await expect(page.getByText('Editor closed.')).toBeVisible();
        assert.deepEqual(calls[0].fields, { 'profile.website': 'example.org' });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('managed editor sends only dirty stable keys and preserves a large number exactly', async () => {
    const { page, context, data, calls, errors } = await open();
    try {
        await page.getByRole('spinbutton', { name: 'Member number' }).fill('9007199254740993');
        await save(page).click();
        await expect(page.getByText('Editor closed.')).toBeVisible();
        assert.deepEqual(calls, [
            { fields: { 'profile.count': '9007199254740993' }, ...data.profile_catalogue },
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('managed editor keeps retired choices until removed and submits native calendar dates', async () => {
    const { page, context, calls } = await open();
    try {
        await page
            .getByRole('checkbox', { name: 'Old choice (saved value)', exact: true })
            .uncheck();
        await expect(
            page.getByRole('checkbox', { name: 'Old choice (saved value)', exact: true }),
        ).toBeDisabled();
        await page.getByLabel('Joining date').fill('2025-01-02');
        await save(page).click();
        await expect(page.getByText('Editor closed.')).toBeVisible();
        assert.deepEqual(calls[0].fields, {
            'profile.date': '2025-01-02',
            'profile.interests': ['Reading'],
        });
    } finally {
        await context.close();
    }
});

test('server validation errors stay beside the edited field and preserve the draft', async () => {
    const { page, context, calls } = await open({
        respond: () => ({
            status: 400,
            data: {
                code: 'profile_values_invalid',
                message: 'Check the highlighted fields.',
                data: {
                    status: 400,
                    errors: { 'profile.bio': 'Please explain this answer.' },
                    codes: { 'profile.bio': 'profile_value_invalid' },
                },
            },
        }),
    });
    try {
        await page.getByRole('textbox', { name: 'About me' }).fill('My unsaved answer');
        await save(page).click();
        await expect(
            page.getByText('Enter a valid value for this field.', { exact: true }),
        ).toBeVisible();
        await expect(page.getByText('Please explain this answer.', { exact: true })).toHaveCount(0);
        await expect(page.getByRole('textbox', { name: 'About me' })).toHaveValue(
            'My unsaved answer',
        );
        await expect(save(page)).toBeEnabled();
        assert.equal(calls.length, 1);
    } finally {
        await context.close();
    }
});

test('partial storage preserves all edits and the retry submits the same patch', async () => {
    const { page, context, calls } = await open({
        respond: (_body, number) =>
            number === 1
                ? {
                      status: 200,
                      data: {
                          success: false,
                          status: 'partial_failure',
                          persisted: ['profile.count'],
                          failed: ['profile.bio'],
                          pending: [],
                          updated: [3],
                          errors: [2],
                          recoverable: true,
                      },
                  }
                : undefined,
    });
    try {
        await page.getByRole('textbox', { name: 'About me' }).fill('Retained draft');
        await page.getByRole('spinbutton', { name: 'Member number' }).fill('2');
        await save(page).click();
        await expect(
            page.getByText('This field could not be saved. Your edit is still here.', {
                exact: true,
            }),
        ).toBeVisible();
        await expect(page.getByRole('textbox', { name: 'About me' })).toHaveValue('Retained draft');
        await save(page).click();
        await expect(page.getByText('Editor closed.')).toBeVisible();
        assert.equal(calls.length, 2);
        assert.deepEqual(calls[0], calls[1]);
    } finally {
        await context.close();
    }
});

test('definition changes preserve the draft, block save and require deliberate reload', async () => {
    const { page, context, data, calls } = await open();
    try {
        await page.getByRole('textbox', { name: 'About me' }).fill('Keep this draft');
        const updated = structuredClone(data);
        updated.profile_catalogue.native_signature = 'c'.repeat(64);
        await page.evaluate((input) => window.fixture.updateMember(input), updated);
        await expect(page.getByRole('alert')).toContainText('Profile fields changed');
        await expect(page.getByRole('textbox', { name: 'About me' })).toHaveValue(
            'Keep this draft',
        );
        await expect(save(page)).toBeDisabled();
        await page.getByRole('button', { name: 'Reload profile fields', exact: true }).click();
        await expect(page.getByText('Editor closed.')).toBeVisible();
        assert.equal(await page.evaluate(() => window.fixture.confirmations.length), 1);
        assert.deepEqual(calls, []);
    } finally {
        await context.close();
    }
});

test('Cancel asks before typed text goes, and keeps it when the answer is no', async () => {
    const { page, context, calls, errors } = await open();
    const cancel = page.getByRole('button', { name: 'Cancel', exact: true });
    try {
        await page.getByRole('textbox', { name: 'About me' }).fill('Not saved yet');
        await page.evaluate(() => {
            window.fixture.answer = false;
        });
        await cancel.click();
        await page.waitForFunction(() => window.fixture.confirmations.length === 1);
        await expect(page.getByRole('textbox', { name: 'About me' })).toHaveValue('Not saved yet');
        await page.evaluate(() => {
            window.fixture.answer = true;
        });
        await cancel.click();
        await expect(page.getByText('Editor closed.')).toBeVisible();
        assert.deepEqual(calls, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a stale response blocks saving while leaving the draft available', async () => {
    const { page, context } = await open({
        respond: () => ({
            status: 409,
            data: {
                code: 'profile_values_conflict',
                message: 'Profile fields changed. Reload the profile before saving.',
                data: { status: 409 },
            },
        }),
    });
    try {
        await page.getByRole('textbox', { name: 'About me' }).fill('Keep this draft');
        await save(page).click();
        await expect(page.getByRole('alert')).toContainText('Profile fields changed');
        await expect(page.getByRole('textbox', { name: 'About me' })).toHaveValue(
            'Keep this draft',
        );
        await expect(save(page)).toBeDisabled();
    } finally {
        await context.close();
    }
});

test('an unavailable catalogue preserves visible data and disables editing', async () => {
    const data = member();
    delete data.profile_catalogue;
    data.profile_catalogue_available = false;
    const { page, context, calls } = await open({ member: data });
    try {
        await expect(page.getByRole('alert')).toContainText('Your saved values remain visible');
        await expect(page.getByRole('textbox', { name: 'Full name' })).toHaveValue('Ada Fixture');
        await expect(page.getByRole('textbox', { name: 'Full name' })).toBeDisabled();
        await expect(save(page)).toBeDisabled();
        assert.deepEqual(calls, []);
    } finally {
        await context.close();
    }
});

test('public profile uses renamed roles and renders remaining custom fields including zero', async () => {
    const data = member();
    delete data.profile_catalogue;
    data.xprofile_groups[0].fields = [
        field(
            2,
            'profile.bio',
            'Renamed biography',
            'textarea',
            'I work with people and not machines.',
            { semantic_role: 'bio' },
        ),
        field(3, 'profile.count', 'Number of projects', 'number', 0),
        field(4, 'profile.custom', 'A custom field', 'text', 'Custom answer'),
        field(5, 'profile.misleading', 'Email', 'text', 'This is a custom note, not an address.'),
    ];
    const { page, context, calls, errors } = await open({
        member: data,
        surface: 'view',
        width: 390,
    });
    try {
        await expect(
            page.getByText('I work with people and not machines.', { exact: true }),
        ).toBeVisible();
        await expect(page.locator('dt').filter({ hasText: 'Number of projects' })).toBeVisible();
        await expect(page.locator('dd').filter({ hasText: /^0$/ })).toBeVisible();
        await expect(page.getByText('Custom answer', { exact: true })).toBeVisible();
        assert.equal(await page.locator('a[href^="mailto:"]').count(), 0);
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth > innerWidth),
            false,
        );
        assert.deepEqual(calls, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the page under a translated header shows the remaining answers in the reader language', async () => {
    const data = member();
    delete data.profile_catalogue;
    data.xprofile_groups = [
        {
            id: 1,
            name: 'Członkostwo',
            fields: [
                field(11, 'iarf.pronouns', 'Zaimki', 'multi_choice', ['He'], {
                    semantic_role: 'pronouns',
                    display_value: ['On'],
                }),
                field(12, 'iarf.chapter', 'Oddział IARF', 'single_choice', 'Japan Chapter', {
                    semantic_role: 'chapter',
                    display_value: 'Oddział <japoński> & przyjaciele',
                }),
                field(
                    13,
                    'iarf.organisation',
                    'Organizacja członkowska IARF',
                    'single_choice',
                    "I'm an individual member",
                    {
                        semantic_role: 'organisation',
                        display_value: 'Jestem członkiem indywidualnym',
                    },
                ),
                field(14, 'profile.colour', 'Ulubiony kolor', 'single_choice', 'Blue', {
                    display_value: 'Niebieski',
                }),
                field(15, 'profile.tags', 'Tagi', 'multi_choice', ['Music', 'Art'], {
                    display_value: ['Muzyka', 'Art'],
                }),
            ],
        },
    ];
    const { page, context, calls, errors } = await open({ member: data, surface: 'view' });
    try {
        await expect(page.locator('dt').filter({ hasText: 'Ulubiony kolor' })).toBeVisible();
        await expect(page.locator('dd').filter({ hasText: /^Niebieski$/ })).toBeVisible();
        await expect(page.locator('dd').filter({ hasText: /^Muzyka, Art$/ })).toBeVisible();
        // Stored words never show, and what the header says is not said again.
        for (const absent of [
            'Blue',
            'He',
            'On',
            'Japan Chapter',
            'Jestem członkiem indywidualnym',
        ])
            assert.equal(await page.getByText(absent, { exact: true }).count(), 0, absent);
        assert.deepEqual(calls, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the remaining profile fields show countries in the reader language', async () => {
    const data = member();
    delete data.profile_catalogue;
    data.xprofile_groups = [
        {
            id: 1,
            name: 'Ogólne',
            fields: [
                field(15, 'iarf.country', 'Kraj', 'text', 'Poland', { semantic_role: 'country' }),
                field(16, 'profile.region', 'Region', 'text', 'Japan'),
            ],
        },
        {
            id: 2,
            name: 'Older fields',
            fields: [
                field(17, null, 'Country', 'text', 'Japan'),
                field(18, null, 'Country of study', 'text', 'Kenya'),
            ],
        },
    ];
    const shown = async (locale) => {
        const { page, context, calls, errors } = await open({
            member: data,
            surface: 'view',
            locale,
        });
        try {
            await expect(page.locator('dt').filter({ hasText: 'Region' })).toBeVisible();
            const values = await page.locator('dd').allTextContents();
            assert.deepEqual(calls, []);
            assert.deepEqual(errors, []);
            return values;
        } finally {
            await context.close();
        }
    };
    // Bound or legacy country fields only; other fields that hold a country name stay as stored.
    // The member's own country is in the header.
    const username = '@fixture-member';
    assert.deepEqual(await shown('pl_PL'), ['Japan', 'Japonia', 'Kenya', username]);
    assert.deepEqual(await shown(), ['Japan', 'Japan', 'Kenya', username]);
});

test('translated option labels keep submitting stored values', async () => {
    const data = member();
    const fields = data.xprofile_groups[0].fields;
    fields[4] = field(5, 'profile.country', 'Kraj', 'single_choice', 'United States', {
        display_value: 'Stany Zjednoczone',
        options: [
            { id: 51, name: 'Stany Zjednoczone', value: 'United States' },
            { id: 52, name: 'Polska', value: 'Poland' },
        ],
    });
    fields[5] = field(6, 'profile.interests', 'Zainteresowania', 'multi_choice', ['Reading'], {
        display_value: ['Czytanie'],
        options: [
            { id: 61, name: 'Czytanie', value: 'Reading' },
            { id: 62, name: 'Muzyka', value: 'Music' },
        ],
    });
    const { page, context, calls, errors } = await open({ member: data });
    try {
        const country = page.getByRole('combobox', { name: 'Kraj' });
        await expect(country).toHaveValue('United States');
        await country.selectOption({ label: 'Polska' });
        await page.getByRole('checkbox', { name: 'Muzyka', exact: true }).check();
        await save(page).click();
        await expect(page.getByText('Editor closed.')).toBeVisible();
        assert.deepEqual(calls.at(-1).fields, {
            'profile.country': 'Poland',
            'profile.interests': ['Reading', 'Music'],
        });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a member without a profile catalogue sees the saved values and cannot edit them', async () => {
    const data = member();
    delete data.profile_catalogue;
    delete data.profile_catalogue_available;
    delete data.profile_semantics_managed;
    const { page, context, calls } = await open({ member: data });
    try {
        await expect(page.getByRole('alert')).toContainText('Profile fields are unavailable');
        await expect(page.getByRole('textbox', { name: 'Full name' })).toHaveValue('Ada Fixture');
        await expect(page.getByRole('textbox', { name: 'Full name' })).toBeDisabled();
        await expect(save(page)).toBeDisabled();
        assert.deepEqual(calls, []);
    } finally {
        await context.close();
    }
});
