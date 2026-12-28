import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import {
    api,
    field,
    member,
    open,
    ownPicture,
    pictureFile,
    resetApi,
    startMemberPage,
    stopMemberPage,
} from './helpers/member-page-fixture.mjs';

before(startMemberPage);
after(stopMemberPage);
beforeEach(resetApi);

const facts = (page) => page.locator('.profile-facts li').allInnerTexts();
const actions = (page) => page.locator('.profile-actions button').allInnerTexts();

test('the header reads answers by role and shows them in the reader’s words', async () => {
    const page = await open(
        member(
            {
                member_types_display: ['Staff'],
                member_badges: [{ id: 'guest', label: 'Gość', icon: 'handshake' }],
                entity_links: { chapter: '/chapters/netherlands' },
            },
            [
                field('function', 'Funkcja', 'Individual giving lead'),
                field('pronouns', 'Zaimki', 'she/her'),
                field('country', 'Kraj', 'United Kingdom'),
                field('chapter', 'Oddział', 'Dutch Chapter', { display_value: 'Oddział <b>' }),
                field('organisation', 'Organizacja', 'Zaproszony gość', { value_is_status: true }),
            ],
        ),
    );
    // A job title is never read as a membership answer.
    assert.equal(await page.locator('.profile-role').innerText(), 'Individual giving lead');
    assert.equal(await page.locator('.profile-pronouns').innerText(), 'she/her');
    assert.equal(await page.locator('.profile-badge').innerText(), 'Staff');
    assert.deepEqual(await facts(page), ['United Kingdom', 'Gość', 'Oddział <b>']);
    assert.equal(
        await page.getByRole('link', { name: 'Oddział <b>' }).getAttribute('href'),
        `${api.origin}/chapters/netherlands`,
    );
    await page.close();
});

test('a field without a role never reaches the header, whatever its name', async () => {
    const page = await open(
        member({ profile_semantics_managed: false }, [field(null, 'Function', 'Treasurer')]),
    );
    assert.equal(await page.locator('.profile-role').count(), 0);
    assert.deepEqual(await facts(page), []);
    await page.getByRole('term').filter({ hasText: 'Function' }).waitFor();
    await page.close();
});

test('initials stand in for a missing photo and for one that does not load', async () => {
    for (const avatar of ['', '/missing.jpg']) {
        const page = await open(member({ avatar }));
        await page.locator('.profile-photo--initials').waitFor();
        assert.equal(await page.locator('.profile-photo--initials').innerText(), 'ML');
        await page.close();
    }
});

test('the cover spans the window, and photo, tabs and text share one column', async () => {
    for (const [width, column] of [
        [1920, 1100],
        [768, 720],
        [390, 358],
    ]) {
        const page = await open(member({ member_types_display: ['Staff', 'Trustee'] }), { width });
        const measured = await page.evaluate(() => {
            const inner = (selector) => {
                const element = document.querySelector(selector);
                const style = getComputedStyle(element);
                return Math.round(
                    element.clientWidth -
                        parseFloat(style.paddingLeft) -
                        parseFloat(style.paddingRight),
                );
            };
            return {
                cover: document.querySelector('.profile-cover').clientWidth,
                identity: inner('.profile-identity'),
                body: inner('.profile-body'),
                overflow: document.documentElement.scrollWidth - window.innerWidth,
            };
        });
        assert.deepEqual(measured, { cover: width, identity: column, body: column, overflow: 0 });
        await page.close();
    }
});

test('one button takes a friendship through each of its steps', async () => {
    const page = await open(member({}));
    const step = async (name, next, request) => {
        await page.getByRole('button', { name, exact: true }).click();
        await page.getByRole('button', { name: next, exact: true }).waitFor();
        assert.ok(api.requests.includes(`POST friends/${request}`), request);
        api.requests = [];
    };
    assert.deepEqual(await actions(page), ['Message', 'Add Friend', 'Report']);
    await step('Add Friend', 'Cancel request', 'add');
    await step('Cancel request', 'Add Friend', 'remove');
    await page.close();

    const asked = await open(member({ friendship_status: 'awaiting_response' }));
    await asked.getByRole('button', { name: 'Accept friend request' }).click();
    await asked.getByRole('button', { name: 'Friends', exact: true }).click();
    await asked.getByRole('button', { name: 'Add Friend' }).waitFor();
    assert.deepEqual(await asked.evaluate(() => window.notices), ['Remove this friend?']);
    await asked.close();
});

test('a refused friendship request says so and leaves the button as it was', async () => {
    api.refuseFriendship = true;
    const page = await open(member({ friendship_status: 'pending' }));
    await page.getByRole('button', { name: 'Cancel request' }).click();
    await page.waitForFunction(() => window.notices.length > 0);
    assert.deepEqual(await page.evaluate(() => window.notices), ['Refused by the server.']);
    assert.ok(await page.getByRole('button', { name: 'Cancel request' }).isEnabled());
    await page.close();
});

test('Message opens the conversation there already is', async () => {
    const page = await open(member({}));
    await page.getByRole('button', { name: 'Message' }).click();
    await page.getByText('Messages ?thread_id=5').waitFor();
    await page.close();
});

test('your own page has your sections and Edit, other people’s do not', async () => {
    const page = await open(member({ id: 7, friendship_status: null }), { suffix: '/groups/x' });
    // A section opens below one row; the cover belongs to the profile and activity.
    assert.equal(await page.locator('.profile-cover').count(), 0);
    assert.equal(await page.getByRole('heading', { level: 1 }).count(), 1);
    assert.ok((await page.locator('.profile-tabs').boundingBox()).y < 60);
    const tabs = page.getByRole('navigation', { name: 'Profile sections' });
    const groups = tabs.getByRole('link', { name: /^Groups\s*2 invitations$/ });
    await groups.waitFor();
    assert.equal(await groups.getAttribute('aria-current'), 'page');
    assert.ok(await tabs.getByRole('link', { name: 'Settings' }).count());
    await page.getByRole('heading', { level: 1 }).getByRole('link').click();
    await page.locator('.profile-cover').first().waitFor();
    assert.deepEqual(await actions(page), ['Edit Profile', 'See what others see']);
    await page.getByRole('button', { name: 'Edit Profile' }).click();
    await page.waitForURL('**/members/maria?edit=1');
    await page.close();

    api.requests = [];
    const other = await open(member({}));
    assert.deepEqual(api.requests, ['GET members/maria']);
    assert.equal(await other.getByRole('link', { name: 'Settings' }).count(), 0);
    await other.close();

    const admin = await open(member({}), { suffix: '#admin' });
    assert.deepEqual(await actions(admin), ['Message', 'Add Friend', 'Edit Profile', 'Report']);
    await admin.close();
});

const coverOn = (page) =>
    page.locator('.profile-header > .profile-cover > svg').evaluate((art) => art.innerHTML.length);

test('you choose your cover among drawn ones, and nobody else is offered that', async () => {
    const page = await open(member({ id: 7 }));
    const before = await coverOn(page);
    const change = page.getByRole('button', { name: 'Change cover', exact: true });
    await change.click();
    const dialog = page.getByRole('dialog', { name: 'Choose a cover' });
    // Whoever has not chosen has one all the same, and it is the one ticked.
    assert.equal(await dialog.getByRole('radio').count(), 8);
    assert.equal(await dialog.getByRole('radio', { checked: true }).count(), 1);
    await dialog.getByText('Tide', { exact: true }).click();
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(await coverOn(page), before);

    api.refuseCover = true;
    await change.click();
    await dialog.getByText('Tide', { exact: true }).click();
    await dialog.getByRole('button', { name: 'Save cover' }).click();
    await dialog.getByRole('alert').filter({ hasText: 'Refused by the server.' }).waitFor();
    assert.deepEqual(await page.evaluate(() => window.notices), []);
    assert.equal(await dialog.getByRole('radio', { name: 'Tide' }).isChecked(), true);
    api.refuseCover = false;
    await dialog.getByRole('button', { name: 'Save cover' }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.notEqual(await coverOn(page), before);
    assert.ok(api.requests.includes('PUT members/7/cover'));
    await page.close();

    const somebody = await open(member());
    assert.equal(await somebody.getByRole('button', { name: /^Change/ }).count(), 0);
    await somebody.close();
    const administrator = await open(member(), { suffix: '#admin' });
    assert.deepEqual(
        await administrator
            .getByRole('button', { name: /^Change/ })
            .evaluateAll((all) => all.map((one) => one.getAttribute('aria-label'))),
        ['Change profile photo'],
    );
    await administrator.close();
});

test('a cover this version does not know falls back to the member’s own', async () => {
    const usual = await open(member());
    const expected = await coverOn(usual);
    await usual.close();
    const page = await open(member({ cover: { art: 'from-the-future' } }));
    assert.equal(await coverOn(page), expected);
    await page.close();
});

const pictureOn = (page) => page.locator('.profile-header > .profile-cover > img');

test('your own picture is placed, stored and shown where you put it', async () => {
    const page = await open(member({ id: 7 }));
    const change = page.getByRole('button', { name: 'Change cover', exact: true });
    await change.click();
    const input = page.getByLabel('Your own picture', { exact: true });
    const placer = page.getByRole('dialog', { name: 'Place your picture' });

    await input.setInputFiles(await pictureFile(page, 1000, 600));
    await placer.getByRole('alert').filter({ hasText: 'too small' }).waitFor();
    assert.equal(await placer.getByRole('button', { name: 'Save cover' }).isEnabled(), false);
    await placer.getByRole('button', { name: 'Back' }).click();

    // Made in the page: handing the browser ten megabytes takes seconds on a busy machine.
    await input.evaluate((field) => {
        const files = new DataTransfer();
        const heavy = new Uint8Array(10 * 1024 * 1024 + 1);
        files.items.add(new File([heavy], 'heavy.jpg', { type: 'image/jpeg' }));
        field.files = files.files;
        field.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await page
        .getByRole('dialog', { name: 'Choose a cover' })
        .getByRole('alert')
        .filter({ hasText: 'larger than 10 MB' })
        .waitFor();

    await input.setInputFiles(await pictureFile(page, 1600, 900));
    const frame = placer.getByRole('group', { name: 'Your cover: drag the picture to place it' });
    await placer.getByText('On a phone').waitFor();
    await frame.focus();
    await page.keyboard.press('Shift+ArrowDown');
    // The picture is taller than the frame, so it cannot move sideways.
    await page.keyboard.press('ArrowLeft');
    await placer.getByRole('button', { name: 'Save cover' }).click();
    await placer.waitFor({ state: 'hidden' });
    assert.ok(api.requests.includes('POST members/7/cover/picture'));
    const shown = pictureOn(page);
    assert.equal(await shown.evaluate((img) => img.style.objectPosition), '50% 40%');
    assert.equal(await shown.getAttribute('alt'), '');

    await change.click();
    const chooser = page.getByRole('dialog', { name: 'Choose a cover' });
    assert.equal(await chooser.getByRole('radio', { checked: true }).count(), 0);
    await chooser.getByRole('button', { name: 'Move your picture' }).click();
    // It can be moved once it has loaded.
    await placer.getByText('On a phone').waitFor();
    await frame.focus();
    await page.keyboard.press('ArrowUp');
    await placer.getByRole('button', { name: 'Save cover' }).click();
    await placer.waitFor({ state: 'hidden' });
    assert.equal(await shown.evaluate((img) => img.style.objectPosition), '50% 42%');

    await change.click();
    await chooser.getByText('Tide', { exact: true }).click();
    await chooser.getByText('Saving a drawing deletes your own picture.').waitFor();
    await chooser.getByRole('button', { name: 'Save cover' }).click();
    await chooser.waitFor({ state: 'hidden' });
    assert.equal(await shown.count(), 0);
    await page.close();
});

test('an administrator can take a picture down, and one that does not load leaves a drawing', async () => {
    const page = await open(member({ cover: { picture: ownPicture } }), { suffix: '#admin' });
    await page.getByRole('button', { name: 'Remove cover picture' }).click();
    await pictureOn(page).waitFor({ state: 'detached' });
    assert.ok(api.requests.includes('DELETE members/12/cover'));
    assert.equal(await page.getByRole('button', { name: 'Remove cover picture' }).count(), 0);
    await page.close();

    const visitor = await open(
        member({ cover: { picture: { ...ownPicture, url: '/missing.jpg' } } }),
    );
    await visitor.locator('.profile-header > .profile-cover > svg').waitFor();
    assert.equal(await visitor.getByRole('button', { name: /cover/ }).count(), 0);
    await visitor.close();
});

test('a photo the server refuses says so inside the window that holds it', async () => {
    const page = await open(member({ id: 7 }));
    api.refuseAvatar = true;
    await page
        .locator('input[type=file][accept^="image/*"]')
        .setInputFiles(await pictureFile(page, 800, 800));
    const cropper = page.getByRole('dialog', { name: 'Crop Profile Picture' });
    await cropper.getByRole('button', { name: 'Save Photo' }).click();
    await cropper.getByRole('alert').filter({ hasText: 'Refused by the server.' }).waitFor();
    assert.deepEqual(await page.evaluate(() => window.notices), []);
    await page.close();
});
