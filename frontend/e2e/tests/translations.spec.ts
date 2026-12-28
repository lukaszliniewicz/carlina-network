import { expect, test, type Page } from '@playwright/test';
import { AS, ITEMS, refusal, serveProvider } from '../fixtures/translations';

// TR-32b: the Network's Translations screens and the reader's "Suggest a correction", in the
// app's frame, against a stand-in for the review provider (e2e/fixtures/translations.ts).
// Each act's request body is checked exactly: the provider allows only its own keys.

const HASH = 'a'.repeat(64);
const open = (page: Page, query: string) => page.goto(`/translations.html${query}`);
const entry = (search: string) => `&entry=${encodeURIComponent(search)}`;
const where = (page: Page) => page.getByTestId('location');
const status = (page: Page) => page.locator('.iarf-review-actions [role="status"]');
const editorField = (page: Page, passage: string) =>
    page
        .getByRole('region', { name: passage })
        .locator('.iarf-review-passage__target textarea.iarf-review-field');

test.describe('the entry', () => {
    test('a reviewer finds Translations in both sidebars; it opens the app screen', async ({
        page,
    }) => {
        await serveProvider(page);
        for (const surface of ['shell', 'app']) {
            await open(page, `?surface=${surface}&entry=${encodeURIComponent('?language=de')}`);
            const link = page
                .getByRole('complementary', { name: 'User navigation' })
                .getByRole('link', { name: 'Translations', exact: true });
            await expect(link).toHaveAttribute('href', '/network/translations');
        }
        const sidebar = page.getByRole('complementary', { name: 'User navigation' });
        await sidebar.hover();
        await sidebar.getByRole('link', { name: 'Translations', exact: true }).click();
        await expect(where(page)).toHaveText('/network/translations?language=pl');
        await expect(page.getByRole('heading', { level: 1, name: 'Translations' })).toBeVisible();
    });

    test('where the site declares a workbench, the entry is a plain link and the address goes there', async ({
        page,
    }) => {
        await serveProvider(page);
        await page.route('**/translations/pl/', (route) =>
            route.fulfill({ contentType: 'text/html', body: '<h1>Workbench</h1>' }),
        );
        await open(page, '?surface=none&view=post');
        const workbench = new URL('/translations/pl/', page.url()).href;
        for (const surface of ['shell', 'app']) {
            await open(
                page,
                `?surface=${surface}&workbench=${encodeURIComponent(workbench)}&view=post`,
            );
            const link = page
                .getByRole('complementary', { name: 'User navigation' })
                .getByRole('link', { name: 'Translations', exact: true });
            await expect(link).toHaveAttribute('href', workbench);
        }
        await open(page, `?surface=none&workbench=${encodeURIComponent(workbench)}`);
        await expect(page).toHaveURL(workbench);
        await expect(page.getByRole('heading', { name: 'Workbench' })).toBeVisible();
    });

    test('without a role there is no entry, and the page says how to become a reviewer', async ({
        page,
    }) => {
        const { sent } = await serveProvider(page);
        for (const surface of ['shell', 'app']) {
            await open(page, `?surface=${surface}&reviewer=0`);
            await expect(
                page.getByRole('complementary', { name: 'User navigation' }).getByRole('link', {
                    name: 'E-Learning',
                }),
            ).toBeVisible();
            await expect(
                page
                    .getByRole('complementary', { name: 'User navigation' })
                    .getByRole('link', { name: 'Translations', exact: true }),
            ).toHaveCount(0);
        }
        await expect(page.getByText(/^Reviewers read this site’s translations/)).toBeVisible();
        await expect(page.getByRole('link', { name: 'Write to us' })).toHaveAttribute(
            'href',
            'mailto:help@example.test',
        );
        expect(sent.filter((each) => each.path === '/summary')).toHaveLength(0);
    });

    test('a refused summary says the same, signed out asks to sign in', async ({ page }) => {
        await serveProvider(page, ({ path }) =>
            path === '/summary' ? refusal(403, 'review_forbidden') : undefined,
        );
        await open(page, '?surface=none');
        await expect(page.getByText(/^Reviewers read this site’s translations/)).toBeVisible();
        await open(page, '?surface=none&user=0');
        await expect(page.getByText('Sign in to review translations.')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Sign in' })).toHaveAttribute(
            'href',
            /\/wp-login\.php\?redirect_to=/,
        );
    });
});

test.describe('the start and the queue', () => {
    test('the start shows each kind with what is left and done, in the person’s languages', async ({
        page,
    }) => {
        await serveProvider(page);
        await open(page, '?surface=none');
        await expect(where(page)).toHaveText('/network/translations?language=pl');
        await expect(
            page.getByRole('navigation', { name: 'Language' }).getByRole('link'),
        ).toHaveText(['Polski', 'Deutsch']);
        await expect(page.getByText('You are an editor for Polish.')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Everything in Polish' })).toBeVisible();
        const rows = page.locator('.iarf-review-row');
        await expect(rows).toHaveCount(3);
        for (const words of ['2 to review', '6 reviewed', '1 handed in', '1 with suggestions'])
            await expect(rows.nth(0)).toContainText(words);
        await expect(rows.nth(2)).toContainText(
            'Courses and sessions are reviewed in the course workspace.',
        );
        await page.getByRole('link', { name: 'Deutsch' }).click();
        await expect(page.getByText('You are a reviewer for German.')).toBeVisible();
        await expect(page.getByText('Nothing left to review.')).toBeVisible();
    });

    test('the queue filters, searches and pages, with course rows opening their own screen', async ({
        page,
    }) => {
        const { sent } = await serveProvider(page);
        await open(page, `?surface=none${entry('?language=pl&filter=all')}`);
        await expect(page.locator('.iarf-review-row')).toHaveCount(4);
        const course = page.locator('.iarf-review-row', { hasText: 'Wolność religijna' });
        await expect(course).toContainText(
            'Courses and sessions are reviewed in the course workspace.',
        );
        await expect(
            course.getByRole('link', { name: 'Open Opens another screen' }),
        ).toHaveAttribute(
            'href',
            /\/courses\/religious-freedom\/manage\/translations\?language=pl$/,
        );
        await expect(course.locator('a.iarf-review-row__title')).toHaveCount(0);
        const meeting = page.locator('.iarf-review-row', { hasText: 'Zebranie w Warszawie' });
        await expect(meeting).toContainText('A meeting in Warsaw');
        await expect(meeting).toContainText('To review');
        await expect(meeting).toContainText('Feed posts');
        const pager = page.getByRole('navigation', { name: 'Page 1 of 2' });
        // Nowhere to go stays in place, announced as unavailable.
        await expect(pager.getByRole('button', { name: 'Previous' })).toHaveAttribute(
            'aria-disabled',
            'true',
        );
        await pager.getByRole('link', { name: 'Next' }).click();
        await expect(where(page)).toHaveText('/network/translations?language=pl&filter=all&page=2');
        await expect(page.locator('.iarf-review-row')).toHaveCount(1);
        await expect(
            page
                .getByRole('navigation', { name: 'Page 2 of 2' })
                .getByRole('button', { name: 'Next' }),
        ).toHaveAttribute('aria-disabled', 'true');
        await page.getByRole('searchbox', { name: 'Search titles' }).fill('meeting');
        await page.getByRole('button', { name: 'Search' }).click();
        await expect(where(page)).toHaveText(
            '/network/translations?language=pl&filter=all&q=meeting',
        );
        await expect(page.locator('.iarf-review-row')).toHaveCount(1);
        const searched = sent.filter((each) => each.path === '/items').at(-1)!;
        expect(Object.fromEntries(searched.search)).toMatchObject({
            language: 'pl',
            search: 'meeting',
            page: '1',
        });
        await page.getByRole('link', { name: /^Handed in/ }).click();
        await expect(where(page)).toHaveText(
            '/network/translations?language=pl&filter=submitted&q=meeting',
        );
    });

    test('Looks right on several rows says each row’s result', async ({ page }) => {
        const { posts } = await serveProvider(page);
        await open(page, `?surface=none${entry('?language=pl&filter=all&q=a')}`);
        await page.getByRole('checkbox', { name: 'Select Zebranie w Warszawie' }).check();
        await page.getByRole('checkbox', { name: 'Select Modlitwa za pokój' }).check();
        await expect(page.getByText('2 selected')).toBeVisible();
        await page.getByRole('button', { name: 'Looks right' }).click();
        await expect(page.getByText('Confirmed')).toBeVisible();
        await expect(page.locator('.iarf-review-result--refused')).toHaveText(
            'Someone changed it meanwhile',
        );
        expect(posts().at(-1)!.body).toEqual({
            language: 'pl',
            items: [
                { ref: 'activity.12', revision: 3 },
                { ref: 'event.9', revision: 3 },
            ],
        });
    });
});

test.describe('an item', () => {
    const itemEntry = (ref: string) =>
        `?surface=none${entry(`?language=pl&kind=activity&filter=to_review&ref=${ref}`)}`;

    test('an editor confirms unchanged model text, then moves to the next item', async ({
        page,
    }) => {
        const { posts } = await serveProvider(page);
        await open(page, itemEntry('activity.12'));
        await expect(
            page.getByRole('heading', { level: 1, name: 'Zebranie w Warszawie' }),
        ).toBeVisible();
        const actions = page.locator('.iarf-review-actions__buttons button');
        await expect(actions).toHaveText(['Looks right', 'Skip']);
        await page.getByRole('button', { name: 'Looks right' }).click();
        await expect(where(page)).toHaveText(
            '/network/translations?language=pl&kind=activity&filter=to_review&ref=activity.15',
        );
        await expect(page.getByText('Marked as right.')).toBeVisible();
        expect(posts()[0]!.path).toBe('/items/activity.12');
        expect(posts()[0]!.body).toEqual({
            language: 'pl',
            source_hash: HASH,
            revision: 3,
            intent: 'mark_reviewed',
        });
    });

    test('changed text can be saved for later, then published as a person', async ({ page }) => {
        const { posts } = await serveProvider(page);
        await open(page, itemEntry('activity.12'));
        await editorField(page, 'Title').fill('Spotkanie w Warszawie');
        await expect(page.locator('.iarf-review-actions__buttons button')).toHaveText([
            'Publish corrections',
            'Save for later',
            'Skip',
        ]);
        await expect(page.getByRole('region', { name: /^Title/ })).toContainText('Changed');
        await page.getByRole('button', { name: 'Save for later' }).click();
        await expect(status(page)).toHaveText('Saved.');
        expect(posts()[0]!.body).toEqual({
            language: 'pl',
            source_hash: HASH,
            revision: 3,
            intent: 'save',
            passages: [
                { key: 'title', fingerprint: '1111111111111111', text: 'Spotkanie w Warszawie' },
            ],
        });
        await editorField(page, 'Title').fill('Spotkanie w stolicy');
        await page.keyboard.press('Control+Enter');
        await expect(page.getByText('Published.')).toBeVisible();
        expect(posts()[1]!.body).toEqual({
            language: 'pl',
            source_hash: HASH,
            revision: 4,
            intent: 'publish',
            as: 'person',
            passages: [
                { key: 'title', fingerprint: '1111111111111111', text: 'Spotkanie w stolicy' },
            ],
        });
    });

    test('a reviewer hands corrections in', async ({ page }) => {
        const { posts } = await serveProvider(page, ({ method, path }) =>
            method === 'GET' && path === '/items/activity.12'
                ? { json: { ...ITEMS['activity.12'], ...AS.reviewer } }
                : undefined,
        );
        await open(page, itemEntry('activity.12'));
        await expect(page.locator('.iarf-review-actions__buttons button')).toHaveText(['Skip']);
        await editorField(page, 'Title').fill('Spotkanie w Warszawie');
        await page.getByRole('button', { name: 'Hand in corrections' }).click();
        await expect(
            page.getByText('Handed in. An editor will read your corrections.'),
        ).toBeVisible();
        expect(posts()[0]!.body).toEqual({
            language: 'pl',
            source_hash: HASH,
            revision: 3,
            intent: 'submit',
            passages: [
                { key: 'title', fingerprint: '1111111111111111', text: 'Spotkanie w Warszawie' },
            ],
            note: '',
        });
    });

    test('an editor accepts what was handed in, or sends it back with a note', async ({ page }) => {
        const { posts } = await serveProvider(page);
        await open(page, itemEntry('activity.15'));
        await expect(page.getByText('Handed in by Ana Kowalska')).toBeVisible();
        await expect(page.getByText('Their note: Please check the title.')).toBeVisible();
        await expect(page.locator('.iarf-review-actions__buttons button')).toHaveText([
            'Accept and publish',
            'Send back',
        ]);
        await page.getByRole('button', { name: 'Send back' }).click();
        const dialog = page.getByRole('dialog', { name: 'Send back' });
        await expect(dialog.getByRole('button', { name: 'Send back' })).toBeDisabled();
        await dialog.getByLabel('What should be changed?').fill('  The title needs a verb.  ');
        await dialog.getByRole('button', { name: 'Send back' }).click();
        await expect(page.getByText('Sent back with your note.')).toBeVisible();
        expect(posts()[0]!.body).toEqual({
            language: 'pl',
            source_hash: HASH,
            revision: 3,
            intent: 'return',
            note: 'The title needs a verb.',
        });
        await open(page, itemEntry('activity.15'));
        await page.getByRole('button', { name: 'Accept and publish' }).click();
        await expect(page.getByText('Accepted and published.')).toBeVisible();
        expect(posts()[1]!.body).toEqual({
            language: 'pl',
            source_hash: HASH,
            revision: 3,
            intent: 'accept',
            passages: [],
        });
    });

    test('read only for this person: no editor, and the reader’s form instead', async ({
        page,
    }) => {
        const { posts } = await serveProvider(page, ({ method, path }) =>
            method === 'GET' && path === '/items/activity.15'
                ? { json: { ...ITEMS['activity.15'], ...AS.readOnly } }
                : undefined,
        );
        await open(page, itemEntry('activity.15'));
        await expect(page.locator('.iarf-review-passage__target textarea')).toHaveCount(0);
        await expect(page.locator('.iarf-review-actions__buttons button')).toHaveText([
            'Suggest a correction',
        ]);
        await page.getByRole('button', { name: 'Suggest a correction' }).click();
        await expect(page.getByRole('dialog', { name: 'Suggest a correction' })).toBeVisible();
        expect(posts()).toHaveLength(0);
    });

    test('staff may withdraw live text and delete a draft, after the app’s confirmation', async ({
        page,
    }) => {
        const { posts } = await serveProvider(page, ({ method, path }) =>
            method === 'GET' && path === '/items/activity.12'
                ? {
                      json: {
                          ...ITEMS['activity.12'],
                          ...AS.staff,
                          written_as: 'model',
                          flags: { source_changed: false, has_draft: true, submitted: false },
                      },
                  }
                : undefined,
        );
        await open(page, itemEntry('activity.12'));
        await page.getByRole('button', { name: 'Withdraw from the site' }).click();
        const confirm = page.getByRole('alertdialog').or(page.getByRole('dialog')).last();
        await expect(confirm).toContainText('Take this translation off the site?');
        await confirm.getByRole('button', { name: 'Withdraw from the site' }).click();
        await expect(page.getByText('Withdrawn.')).toBeVisible();
        expect(posts()[0]!.body).toEqual({
            language: 'pl',
            source_hash: HASH,
            revision: 3,
            intent: 'withdraw',
        });
        await page.getByRole('button', { name: 'Delete the draft' }).click();
        const second = page.getByRole('alertdialog').or(page.getByRole('dialog')).last();
        await second.getByRole('button', { name: 'Delete the draft' }).click();
        await expect(page.getByText('Draft deleted.')).toBeVisible();
        expect(posts()[1]!.body).toEqual({
            language: 'pl',
            source_hash: HASH,
            revision: 3,
            intent: 'discard',
        });
    });

    test('courses open the course workspace', async ({ page }) => {
        await serveProvider(page);
        await open(page, `?surface=none${entry('?language=pl&ref=course.4')}`);
        await expect(
            page.getByText('Courses and sessions are reviewed in the course workspace.'),
        ).toBeVisible();
        await expect(page.getByRole('link', { name: 'Open Opens another screen' })).toHaveAttribute(
            'href',
            /manage\/translations\?language=pl$/,
        );
        await expect(page.locator('.iarf-review-passages')).toHaveCount(0);
    });

    test('a refusal keeps the typed text: a rejected passage says why, a conflict reloads', async ({
        page,
    }) => {
        let refuse = 'review_passages_invalid';
        await serveProvider(page, ({ method, path }) => {
            if (method !== 'POST' || path !== '/items/activity.12') return undefined;
            if (refuse === 'review_passages_invalid')
                return refusal(422, refuse, {
                    passages: [{ key: 'title', reason: 'empty', text: '', placed: null }],
                });
            return refusal(409, 'review_conflict', {
                // As the provider echoes it: found by fingerprint where it was.
                passages: [{ key: 'title', reason: 'moved', text: 'Mój tytuł', placed: 'title' }],
            });
        });
        await open(page, itemEntry('activity.12'));
        await editorField(page, 'Title').fill(' ');
        await page.getByRole('button', { name: 'Publish corrections' }).click();
        await expect(
            page.getByRole('alert').filter({ hasText: 'This cannot be empty.' }),
        ).toBeVisible();
        await expect(editorField(page, 'Title')).toBeFocused();
        refuse = 'review_conflict';
        await editorField(page, 'Title').fill('Mój tytuł');
        await page.getByRole('button', { name: 'Publish corrections' }).click();
        await expect(page.getByText(/^Someone saved this while you were working/)).toBeVisible();
        const kept = page.getByRole('region', { name: /^Title/ }).locator('.iarf-review-kept');
        await expect(kept).toContainText('Your earlier text:');
        await expect(kept).toContainText('Mój tytuł');
        await expect(editorField(page, 'Title')).toHaveValue('Zebranie w Warszawie');
        await expect(page.getByText(/The English was rearranged/)).toHaveCount(0);
    });
});

test.describe('readers’ suggestions beside their passage', () => {
    test('Use this loads the suggestion; publishing marks it applied', async ({ page }) => {
        const { posts } = await serveProvider(page);
        await open(page, `?surface=none${entry('?language=pl&ref=activity.12')}`);
        const aside = page.getByRole('complementary', { name: 'Suggested by Piotr Nowak' });
        await expect(aside).toContainText('Their note: The usual word is spotkanie.');
        await aside.getByRole('button', { name: 'Use this' }).click();
        await expect(editorField(page, 'Title')).toHaveValue('Spotkanie w Warszawie');
        await expect(editorField(page, 'Title')).toBeFocused();
        await page.getByRole('button', { name: 'Publish corrections' }).click();
        await expect(page.getByText('Published.')).toBeVisible();
        expect(posts().map((each) => [each.path, each.body])).toEqual([
            [
                '/items/activity.12',
                {
                    language: 'pl',
                    source_hash: HASH,
                    revision: 3,
                    intent: 'publish',
                    as: 'person',
                    passages: [
                        {
                            key: 'title',
                            fingerprint: '1111111111111111',
                            text: 'Spotkanie w Warszawie',
                        },
                    ],
                },
            ],
            ['/suggestions/41', { state: 'applied' }],
        ]);
    });

    test('Dismiss asks for an optional note and declines it', async ({ page }) => {
        const { posts } = await serveProvider(page);
        await open(page, `?surface=none${entry('?language=pl&ref=activity.12')}`);
        await page
            .getByRole('complementary', { name: 'Suggested by Piotr Nowak' })
            .getByRole('button', { name: 'Dismiss' })
            .click();
        const dialog = page.getByRole('dialog', { name: 'Dismiss this suggestion?' });
        await dialog.getByLabel('Note (optional)').fill('We keep zebranie here.');
        await dialog.getByRole('button', { name: 'Dismiss' }).click();
        await expect(
            page.getByRole('complementary', { name: 'Suggested by Piotr Nowak' }),
        ).toHaveCount(0);
        await expect(page.getByText('Dismissed.')).toBeVisible();
        expect(posts()[0]).toMatchObject({
            path: '/suggestions/41',
            body: { state: 'declined', note: 'We keep zebranie here.' },
        });
    });
});

test.describe('earlier versions', () => {
    test('each version says how it went live; one is shown and restored', async ({ page }) => {
        const { posts } = await serveProvider(page);
        await open(page, `?surface=none${entry('?language=pl&ref=activity.12')}`);
        await page.getByRole('link', { name: 'Earlier versions' }).click();
        await expect(where(page)).toHaveText(
            '/network/translations?language=pl&ref=activity.12&view=versions',
        );
        const rows = page.locator('.iarf-review-row');
        await expect(rows.nth(0)).toContainText('Published by a model');
        await expect(rows.nth(0)).toContainText('Live now');
        await expect(rows.nth(1)).toContainText('Written by Ana Kowalska, accepted by Ana Example');
        await expect(rows.nth(0).getByRole('button', { name: 'Restore this version' })).toHaveCount(
            0,
        );
        await rows.nth(1).getByRole('link', { name: 'Show this version' }).click();
        await expect(where(page)).toHaveText(
            '/network/translations?language=pl&ref=activity.12&view=versions&version=22',
        );
        await expect(page.locator('.iarf-review-passage__target').first()).toContainText(
            'Spotkanie w Warszawie',
        );
        await page.getByRole('button', { name: 'Restore this version' }).click();
        await expect(where(page)).toHaveText('/network/translations?language=pl&ref=activity.12');
        await expect(page.getByText('Restored. Check it and publish it.')).toBeVisible();
        expect(posts()[0]).toMatchObject({
            path: '/items/activity.12/history/22/restore',
            body: { language: 'pl', revision: 3 },
        });
    });

    test('restoring over a waiting draft asks first', async ({ page }) => {
        const { posts } = await serveProvider(page);
        await open(page, `?surface=none${entry('?language=pl&ref=activity.15&view=versions')}`);
        await page
            .locator('.iarf-review-row')
            .nth(1)
            .getByRole('button', { name: 'Restore this version' })
            .click();
        const confirm = page.getByRole('alertdialog').or(page.getByRole('dialog')).last();
        await expect(confirm).toContainText(
            'A draft is waiting. Restoring this version replaces it.',
        );
        await confirm.getByRole('button', { name: 'Cancel' }).click();
        expect(posts()).toHaveLength(0);
    });
});

test.describe('Suggest a correction on a translated post', () => {
    test('offered while the translation shows; sent, then resent as already sent', async ({
        page,
    }) => {
        let created = false;
        const { posts } = await serveProvider(page, ({ method, path }) => {
            if (method !== 'POST' || path !== '/suggestions') return undefined;
            const status = created ? 200 : 201;
            created = true;
            return {
                status,
                json: {
                    contract: 1,
                    suggestion: { id: 77, language: 'pl', ref: 'activity.12', key: 'title' },
                },
            };
        });
        await open(page, '?surface=none&view=post');
        const post = page.getByTestId('post');
        await post.getByRole('button', { name: 'Suggest a correction' }).click();
        const form = page.getByRole('dialog', { name: 'Suggest a correction' });
        await form.getByLabel('Find the words you saw').fill('zebranie');
        await expect(form.getByText('1 part matches.')).toBeVisible();
        await expect(form.getByRole('button', { name: 'Cancel' })).toHaveCount(0);
        // The other part is a link in the part's line; the closing row holds Send alone.
        await form.getByRole('button', { name: /Zebranie w Warszawie/ }).click();
        await expect(form.locator('.iarf-review-dialog__buttons button')).toHaveText(['Send']);
        await form.getByRole('button', { name: 'Choose another part' }).click();
        await form.getByRole('button', { name: /Zebranie w Warszawie/ }).click();
        await form.locator('.iarf-review-passage__target textarea').fill('Spotkanie w Warszawie');
        await form.getByLabel('Note (optional)').fill('Spotkanie is the usual word.');
        await form.getByRole('button', { name: 'Send' }).click();
        await expect(
            form.getByText(/^Thank you\. Your suggestion has gone to the editors\./),
        ).toBeVisible();
        expect(posts()[0]!.body).toEqual({
            language: 'pl',
            ref: 'activity.12',
            key: 'title',
            fingerprint: '1111111111111111',
            live_fingerprint: '3333333333333333',
            text: 'Spotkanie w Warszawie',
            note: 'Spotkanie is the usual word.',
        });
        await form.getByRole('button', { name: 'Suggest another correction' }).click();
        await form.getByRole('button', { name: /Zebranie w Warszawie/ }).click();
        await form.locator('.iarf-review-passage__target textarea').fill('Spotkanie w Warszawie');
        await form.getByRole('button', { name: 'Send' }).click();
        await expect(
            form.getByText('You have already sent this suggestion. The editors have it.'),
        ).toBeVisible();
        await form.getByRole('button', { name: 'Close' }).click();
        await expect(form).toBeHidden();
        await expect(post.getByRole('button', { name: 'Suggest a correction' })).toBeFocused();
        expect(posts()).toHaveLength(2);
    });

    test('the form closes from its corner, with Escape or on the backdrop, keeping the text', async ({
        page,
    }) => {
        await serveProvider(page);
        await open(page, '?surface=none&view=post');
        const post = page.getByTestId('post');
        const form = page.getByRole('dialog', { name: 'Suggest a correction' });
        const action = post.getByRole('button', { name: 'Suggest a correction' });
        await action.click();
        await form.getByRole('button', { name: /Zebranie w Warszawie/ }).click();
        await form.locator('.iarf-review-passage__target textarea').fill('Spotkanie w Warszawie');
        await page.keyboard.press('Escape');
        await expect(form).toBeHidden();
        await expect(action).toBeFocused();
        await action.click();
        // The part with text waiting opens again, with the text.
        await expect(form.locator('.iarf-review-passage__target textarea')).toHaveValue(
            'Spotkanie w Warszawie',
        );
        await page.mouse.click(4, 4);
        await expect(form).toBeHidden();
        await action.click();
        await form.getByRole('button', { name: 'Choose another part' }).click();
        await form.getByRole('button', { name: /Spotkaliśmy/ }).click();
        // The words take focus, not an empty gap outside the paragraph.
        await expect(form.locator('.iarf-review-gap:focus')).toHaveText('Spotkaliśmy się w ');
        await form.getByRole('button', { name: 'Close' }).click();
        await expect(form).toBeHidden();
    });

    test('offered where the feed marks the post, asking nothing until the form opens', async ({
        page,
    }) => {
        const { sent } = await serveProvider(page);
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        const reads = () => sent.filter((each) => each.path === '/suggestions/passages').length;
        await open(page, '?surface=none&view=post');
        const post = page.getByTestId('post');
        const action = post.getByRole('button', { name: 'Suggest a correction' });
        await expect(action).toBeVisible();
        await page.waitForLoadState('networkidle');
        expect(reads()).toBe(0);
        await post.getByRole('button', { name: 'Show original' }).click();
        await expect(action).toHaveCount(0);
        for (const query of ['&suggestible=0', '&user=0']) {
            await open(page, `?surface=none&view=post${query}`);
            await expect(page.getByText('Translated from English')).toBeVisible();
            await expect(page.getByRole('button', { name: 'Show original' })).toBeVisible();
            await expect(page.getByRole('button', { name: 'Suggest a correction' })).toHaveCount(0);
        }
        await open(page, '?surface=none&view=post');
        await action.click();
        await expect(page.getByRole('dialog', { name: 'Suggest a correction' })).toBeVisible();
        await expect.poll(reads).toBe(1);
        expect(errors).toEqual([]);
    });

    test('a post refused on opening says so in one line, and the action goes', async ({ page }) => {
        let answer: 403 | 404 | 'odd' = 403;
        await serveProvider(page, ({ path }) => {
            if (path !== '/suggestions/passages') return undefined;
            // A body that is not the route's (a proxy's, say) fails the form, never the page.
            if (answer === 'odd') return { json: [] };
            return refusal(answer, answer === 404 ? 'review_not_found' : 'review_forbidden');
        });
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(String(error)));
        const post = page.getByTestId('post');
        const form = page.getByRole('dialog', { name: 'Suggest a correction' });
        for (const refused of [403, 404] as const) {
            answer = refused;
            await open(page, '?surface=none&view=post');
            await post.getByRole('button', { name: 'Suggest a correction' }).click();
            await expect(form.getByRole('alert')).toHaveText(
                'Corrections cannot be suggested on this post.',
            );
            // Nothing else to do: the corner's Close is the form's only button.
            await expect(form.getByRole('button')).toHaveCount(1);
            await expect(form.getByRole('button', { name: 'Close' })).toBeFocused();
            await form.getByRole('button', { name: 'Close' }).click();
            await expect(form).toBeHidden();
            await expect(post.getByRole('button', { name: 'Suggest a correction' })).toHaveCount(0);
            await expect(post.getByRole('button', { name: 'Show original' })).toBeFocused();
        }
        answer = 'odd';
        await open(page, '?surface=none&view=post');
        await post.getByRole('button', { name: 'Suggest a correction' }).click();
        await expect(form.getByRole('alert')).toHaveText('This page could not be loaded.');
        await expect(page.getByText('Translated from English')).toBeVisible();
        expect(errors).toEqual([]);
    });
});
