import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import {
    api,
    member,
    open,
    resetApi,
    startMemberPage,
    stopMemberPage,
} from './helpers/member-page-fixture.mjs';

before(startMemberPage);
after(stopMemberPage);
beforeEach(resetApi);

const visibility = {
    level: 'loggedin',
    can_change: true,
    choices: ['loggedin', 'friends', 'adminsonly'],
};
const libraryBook = (id, title, item_author) => ({
    id,
    title,
    item_author,
    permalink: `https://library.example/${id}`,
    visibility: 'public',
});
const own = { title: 'Letters from the hill', author: 'Ada Nowak', url: '', why: 'A gift.' };
const titles = (page) => page.locator('.profile-books__title').allInnerTexts();
const opened = (page) => page.getByRole('dialog', { name: 'Recommended books' });

test('a reader sees the member’s order, and only what the Library shows them', async () => {
    api.library = [libraryBook(4, 'The Open Door', 'Li Wei'), libraryBook(9, 'Quiet Work', '')];
    const items = [
        { library_id: 9, why: '' },
        own,
        { library_id: 5, why: 'Hidden from you' },
        { library_id: 4, why: 'It changed my mind.' },
    ];
    const page = await open(member({ recommended_books: { items } }));
    await page.getByText('It changed my mind.').waitFor();
    assert.deepEqual(await titles(page), ['Quiet Work', 'Letters from the hill', 'The Open Door']);
    const text = await page.locator('.profile-books').innerText();
    assert.ok(!/Hidden from you|Unknown/.test(text), text);
    assert.equal(
        await page.getByRole('link', { name: 'The Open Door' }).getAttribute('href'),
        'https://library.example/4',
    );
    assert.equal(await page.getByRole('link', { name: 'Letters from the hill' }).count(), 0);
    assert.equal(await page.getByRole('button', { name: /books/ }).count(), 0);
    // One request for all of them.
    assert.equal(api.requests.filter((request) => request.includes('/items')).length, 1);
    await page.close();
});

test('without the Library, or with an empty list, readers see no section', async () => {
    for (const extra of [{}, { recommended_books: { items: [] } }]) {
        const page = await open(member(extra));
        assert.equal(await page.getByRole('heading', { name: 'Recommended books' }).count(), 0);
        await page.close();
    }
});

test('you add books from the catalogues or by hand, order them, and say who sees them', async () => {
    api.library = [libraryBook(4, 'The Open Door', 'Li Wei')];
    api.catalogue = [
        {
            provider: 'google',
            title: 'Still Water',
            authors: ['T. Okafor', 'M. Sato'],
            isbn13: '9780000000002',
            infoLink: 'https://books.example/still-water',
        },
    ];
    const page = await open(member({ id: 7, recommended_books: { items: [], visibility } }));
    await page.getByRole('button', { name: 'Add books' }).click();
    const dialog = opened(page);
    const search = async (words) => {
        await dialog.getByRole('textbox', { name: 'Book title, author or ISBN' }).fill(words);
        await dialog.getByRole('button', { name: 'Search', exact: true }).click();
    };
    const result = (hasText) => dialog.locator('.composer-book-result', { hasText });
    await search('water');
    await result('Still Water').click();
    await search('open door');
    await result('The Open Door').click();
    // Choosing the same book again changes nothing.
    await search('water');
    await result('Still Water').click();
    await dialog.getByRole('button', { name: 'Enter book details manually' }).click();
    await dialog.getByLabel('Title').fill('Letters from the hill');
    await dialog.getByRole('button', { name: 'Add book', exact: true }).click();

    await dialog.getByRole('button', { name: 'Move The Open Door up' }).click();
    await dialog.getByLabel('Why you recommend Still Water').fill('For slow evenings.');
    await dialog
        .getByRole('button', { name: 'Who can see Recommended books: All members' })
        .click();
    await dialog.getByRole('menuitemradio', { name: /My friends/ }).click();
    await dialog.getByRole('button', { name: 'Save books' }).click();
    await dialog.waitFor({ state: 'hidden' });

    assert.deepEqual(api.saved, {
        level: 'friends',
        items: [
            { library_id: 4, why: '' },
            {
                title: 'Still Water',
                author: 'T. Okafor, M. Sato',
                url: 'https://books.example/still-water',
                why: 'For slow evenings.',
            },
            { title: 'Letters from the hill', author: '', url: '', why: '' },
        ],
    });
    // The search result was enough: no second look-up for publishers and dates.
    assert.ok(!api.requests.some((request) => request.includes('books/import')));
    assert.deepEqual(await titles(page), ['The Open Door', 'Still Water', 'Letters from the hill']);
    await page.close();
});

test('six books are the most, and one the Library dropped can be removed', async () => {
    const items = [
        { library_id: 5, why: '' },
        ...Array.from({ length: 5 }, (_, index) => ({ ...own, title: `Book ${index}` })),
    ];
    const page = await open(member({ id: 7, recommended_books: { items, visibility } }));
    await page.getByRole('button', { name: 'Edit books' }).click();
    const dialog = opened(page);
    await dialog.getByText('Six books is the most you can recommend.').waitFor();
    assert.equal(await dialog.getByRole('button', { name: 'Search', exact: true }).count(), 0);
    await dialog
        .getByRole('button', { name: 'Remove A book that is no longer in the Library' })
        .click();
    await dialog.getByRole('button', { name: 'Search', exact: true }).waitFor();
    await dialog.getByRole('button', { name: 'Save books' }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(api.saved.items.length, 5);
    await page.close();
});

test('while the Library is asked, a reader sees the books section with a loading line', async () => {
    api.library = [libraryBook(4, 'The Open Door', 'Li Wei')];
    let release;
    api.libraryHold = new Promise((resolve) => (release = resolve));
    const page = await open(
        member({ recommended_books: { items: [{ library_id: 4, why: 'It changed my mind.' }] } }),
    );
    await page.getByRole('heading', { name: 'Recommended books' }).waitFor();
    await page.locator('.profile-books').getByText('Loading...').waitFor();
    api.libraryHold = null;
    release();
    await page.getByRole('link', { name: 'The Open Door' }).waitFor();
    await page.close();
});

test('a book added while the Library is asked waits for its answer rather than being called gone', async () => {
    api.library = [libraryBook(4, 'The Open Door', 'Li Wei'), libraryBook(9, 'Quiet Work', '')];
    const items = [{ library_id: 4, why: '' }];
    const page = await open(member({ id: 7, recommended_books: { items, visibility } }));
    await page.getByRole('button', { name: 'Edit books' }).click();
    const dialog = opened(page);
    const row = (title) => dialog.locator('.books-editor__book > strong', { hasText: title });
    await row('The Open Door').waitFor();
    let release;
    api.libraryHold = new Promise((resolve) => (release = resolve));
    await dialog.getByRole('textbox', { name: 'Book title, author or ISBN' }).fill('quiet');
    await dialog.getByRole('button', { name: 'Search', exact: true }).click();
    await dialog.locator('.composer-book-result', { hasText: 'Quiet Work' }).click();
    await row('Loading...').waitFor();
    assert.equal(await row('The Open Door').count(), 1);
    assert.equal(await dialog.getByText('no longer in the Library').count(), 0);
    api.libraryHold = null;
    release();
    await row('Quiet Work').waitFor();
    assert.equal(await dialog.getByText('no longer in the Library').count(), 0);
    await page.close();
});

test('a list the Library cannot answer says so in the editor, and can be asked again', async () => {
    api.library = [libraryBook(4, 'The Open Door', 'Li Wei')];
    api.libraryDown = true;
    const items = [{ library_id: 4, why: '' }];
    const page = await open(member({ id: 7, recommended_books: { items, visibility } }));
    await page.getByRole('button', { name: 'Edit books' }).click();
    const dialog = opened(page);
    // The query retries a few times before it gives up.
    await dialog.getByRole('alert').waitFor({ timeout: 20000 });
    assert.equal(await dialog.getByText('no longer in the Library').count(), 0);
    api.libraryDown = false;
    await dialog.getByRole('button', { name: 'Try again' }).click();
    await dialog.locator('.books-editor__book > strong', { hasText: 'The Open Door' }).waitFor();
    await page.close();
});

test('a book list the server refuses says so inside the editor, which stays open', async () => {
    api.refuseBooks = true;
    const items = [{ title: 'Letters from the hill', author: '', url: '', why: '' }];
    const page = await open(member({ id: 7, recommended_books: { items, visibility } }));
    await page.getByRole('button', { name: 'Edit books' }).click();
    const dialog = opened(page);
    await dialog.getByRole('button', { name: 'Save books' }).click();
    await dialog.getByRole('alert').filter({ hasText: 'Refused by the server.' }).waitFor();
    assert.deepEqual(await page.evaluate(() => window.notices), []);
    api.refuseBooks = false;
    await dialog.getByRole('button', { name: 'Save books' }).click();
    await dialog.waitFor({ state: 'hidden' });
    await page.close();
});
