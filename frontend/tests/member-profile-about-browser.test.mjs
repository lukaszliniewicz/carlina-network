import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import {
    field,
    member,
    open,
    resetApi,
    startMemberPage,
    stopMemberPage,
} from './helpers/member-page-fixture.mjs';

before(startMemberPage);
after(stopMemberPage);
beforeEach(resetApi);

const headings = (page) => page.locator('.profile-about h2').allInnerTexts();
const link = (role, name, address) =>
    field(role, name, `<a href="${address}" rel="nofollow">text without https</a>`, {
        type: 'url',
    });

test('each answer appears once: in the header, beside the page, or under its group', async () => {
    const page = await open(
        member({}, [
            field('country', 'Country', 'Poland'),
            field('function', 'Role here', 'Treasurer'),
            field('bio', 'About me', 'I run a library.'),
            field('phone', 'Phone number', '+48 (22) 555 01'),
            field('apps', 'Apps', 'Signal, WhatsApp'),
            field('languages', 'Languages I speak', 'Polish, Igbo'),
            field(null, 'Interests', 'Reading'),
            field(null, 'Nothing here', ''),
        ]),
    );
    assert.deepEqual(await headings(page), ['About', 'Base', 'Contact', 'Languages']);
    const text = await page.locator('.profile-body').innerText();
    for (const shownOnce of ['I run a library.', '+48 (22) 555 01', 'Polish, Igbo', 'Reading'])
        assert.equal(text.split(shownOnce).length, 2, shownOnce);
    for (const inHeader of ['Poland', 'Treasurer', 'Nothing here'])
        assert.ok(!text.includes(inHeader), inHeader);
    assert.equal(
        await page.getByRole('link', { name: '+48 (22) 555 01' }).getAttribute('href'),
        'tel:+482255501',
    );
    assert.match(text, /WhatsApp\s*Signal/);
    await page.close();
});

test('links open the stored address, and one that is not an address is left out', async () => {
    const page = await open(
        member({}, [
            link('link.website', 'Website', 'http://www.example.org/about'),
            link('link.linkedin', 'LinkedIn', 'https://www.linkedin.com/in/ada'),
            field('link.facebook', 'Facebook', 'javascript:alert(1)', { type: 'url' }),
        ]),
    );
    const links = page.locator('.profile-about__side li a');
    assert.deepEqual(await links.allInnerTexts(), ['example.org', 'LinkedIn']);
    assert.equal(await links.first().getAttribute('href'), 'http://www.example.org/about');
    assert.equal(await links.first().getAttribute('rel'), 'nofollow ugc noopener');
    await page.close();
});

test('the sign-in address is shown to its owner and administrators, and says so', async () => {
    const subject = { account_email: 'private@example.org' };
    const owner = await open(member({ ...subject, id: 7 }));
    await owner.getByText('Other members cannot see this address.').waitFor();
    await owner.close();

    const shared = await open(member({ ...subject, id: 7, profile_email: 'ada@example.org' }));
    assert.equal(await shared.getByText('private@example.org').count(), 0);
    await shared.getByRole('link', { name: 'ada@example.org' }).waitFor();
    await shared.close();

    // The server never sends it to anyone else; the page would not print it either.
    const other = await open(member(subject));
    assert.equal(await other.getByText('private@example.org').count(), 0);
    await other.close();
});

test('an empty page invites its owner to write, and shows others the details alone', async () => {
    const own = await open(member({ id: 7 }));
    await own.getByRole('button', { name: 'Write about yourself' }).click();
    await own.waitForURL('**/members/maria?edit=1');
    await own.close();

    const other = await open(member({}));
    assert.deepEqual(await headings(other), ['Contact']);
    assert.equal(await other.locator('.profile-about__main').count(), 0);
    await other.close();
});

test('unsaved profile edits ask before Back or a tab takes the reader away', async () => {
    const about = field('textbox', 'About me', 'Short.', {
        field_key: 'about',
        value_kind: 'text',
        editable: true,
    });
    const page = await open(
        member(
            {
                id: 7,
                profile_catalogue_available: true,
                profile_catalogue: { catalogue_revision: 'a', native_signature: 'b' },
            },
            [about],
        ),
    );
    // Edit pushes `?edit=1`, so Back from the editor returns to the same page without it.
    await page.getByRole('button', { name: 'Edit Profile' }).click();
    await page.waitForURL('**/members/maria?edit=1');
    const aboutMe = page.getByRole('textbox', { name: 'About me' });
    await aboutMe.fill('A long text I should keep.');
    await page.evaluate(() => {
        window.confirmAnswer = false;
    });
    await page.evaluate(() => history.back());
    await page.waitForFunction(() => window.notices.includes('Your changes have not been saved.'));
    assert.equal(await aboutMe.inputValue(), 'A long text I should keep.');

    const tabs = page.getByRole('navigation', { name: 'Profile sections' });
    await tabs.getByRole('link', { name: 'Activity' }).click();
    await page.waitForFunction(
        () =>
            window.notices.filter((notice) => notice === 'Your changes have not been saved.')
                .length === 2,
    );
    assert.equal(await aboutMe.inputValue(), 'A long text I should keep.');
    await page.evaluate(() => {
        window.confirmAnswer = true;
    });
    await tabs.getByRole('link', { name: 'Activity' }).click();
    await page.waitForURL('**/members/maria/activity');
    await page.close();
});
