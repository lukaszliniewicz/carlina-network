import assert from 'node:assert/strict';
import test from 'node:test';
import {
    LINK_PICTURE_WAIT_MS,
    keepRestoredLinkPicture,
    linkCardHtml,
    linkPostPayload,
    pictureIdOf,
    requestLinkPictureCopy,
    waitForLinkPictureCopy,
    type LinkPreviewPicture,
} from '../src/shared/components/linkPreviewPicture.ts';

const previewPicture = 'https://images.example.test/photo.png';
const copiedAttachment = {
    id: 4242,
    url: '/wp-json/iarf/v1/media/4242/file',
    type: 'image',
    name: 'link-preview.png',
};

test('the picture copy is requested from the preview address and a failure is no picture', async () => {
    const asked: string[] = [];
    const copied = await requestLinkPictureCopy(previewPicture, async (url) => {
        asked.push(url);
        return copiedAttachment;
    });
    assert.deepEqual(asked, [previewPicture]);
    assert.deepEqual(copied, copiedAttachment);

    assert.equal(
        await requestLinkPictureCopy(previewPicture, async () => {
            throw new Error('the server refused the picture');
        }),
        null,
    );
    assert.equal(
        await requestLinkPictureCopy(previewPicture, () => Promise.reject(new Error('offline'))),
        null,
    );
    assert.equal(
        await requestLinkPictureCopy(previewPicture, async () => ({
            id: 1,
            url: '',
            type: 'image',
        })),
        null,
        'an attachment without an address is no picture',
    );
});

test('the card shows only the copy, and escapes the address it is given', () => {
    const card = {
        url: 'https://example.com/article',
        domain: 'example.com',
        title: 'An article',
        description: 'A short summary',
    };

    const withoutCopy = linkCardHtml({ ...card, pictureUrl: null });
    assert.ok(!withoutCopy.includes('<img'), 'no copy means no picture in the card');
    assert.ok(!withoutCopy.includes(previewPicture), 'the preview address never reaches the card');

    const withCopy = linkCardHtml({ ...card, pictureUrl: copiedAttachment.url });
    assert.ok(withCopy.includes(`<img src="${copiedAttachment.url}"`));
    assert.ok(!withCopy.includes(previewPicture));

    const hostile = linkCardHtml({ ...card, pictureUrl: 'x" onerror="alert(1)' });
    assert.ok(
        !hostile.includes('onerror="alert(1)"'),
        'a quote in the address cannot end the attribute',
    );
    assert.ok(hostile.includes('&quot;'));
});

test('a post waits five seconds at most for a picture that is still being copied', async () => {
    assert.equal(LINK_PICTURE_WAIT_MS, 5000);

    const started = Date.now();
    assert.equal(await waitForLinkPictureCopy(new Promise(() => {}), 30), null);
    assert.ok(Date.now() - started >= 25, 'the wait lasts for the limit');

    assert.deepEqual(
        await waitForLinkPictureCopy(Promise.resolve(copiedAttachment), 1000),
        copiedAttachment,
    );

    const late = new Promise<typeof copiedAttachment>((resolve) => {
        setTimeout(() => resolve(copiedAttachment), 80);
    });
    assert.equal(
        await waitForLinkPictureCopy(late, 20),
        null,
        'a copy that comes after the wait is not used',
    );
});

test('a restored picture is kept only while its copy still exists', async () => {
    const picture: LinkPreviewPicture = { sourceUrl: previewPicture, attachment: copiedAttachment };
    const probed: string[] = [];

    assert.equal(
        await keepRestoredLinkPicture(picture, async (url) => {
            probed.push(url);
            return false;
        }),
        null,
        'a copy cleaned up in the meantime means no picture',
    );
    assert.deepEqual(probed, [copiedAttachment.url], 'the copy is checked at its own address');

    assert.equal(await keepRestoredLinkPicture(picture, async () => true), picture);
    assert.equal(
        await keepRestoredLinkPicture(
            { sourceUrl: previewPicture, attachment: { id: 1, url: '', type: 'image' } },
            async () => true,
        ),
        null,
    );
});

test('a link post writes the picture into the content and keeps it out of the attachments', () => {
    const upload = {
        id: 1001,
        url: '/wp-json/iarf/v1/media/1001/file',
        type: 'image',
        name: 'photo.jpg',
    };
    const card = {
        url: 'https://example.com/article',
        domain: 'example.com',
        title: 'An article',
        description: 'A short summary',
        pictureUrl: copiedAttachment.url,
        pictureId: pictureIdOf(copiedAttachment),
    };

    const payload = linkPostPayload('Look at this.', card, [upload]);
    assert.ok(payload.content.startsWith('Look at this.'), 'the text comes first');
    assert.ok(payload.content.includes(`<img src="${copiedAttachment.url}"`));
    assert.ok(
        payload.content.includes('data-iarf-attachment-id="4242"'),
        'the picture carries its id, as the editor writes its own pictures',
    );
    assert.deepEqual(payload.attachments, [upload], 'the copy is not listed with the uploads');

    const withoutCard = linkPostPayload('Only text.', null, [upload]);
    assert.equal(withoutCard.content, 'Only text.');
    assert.deepEqual(withoutCard.attachments, [upload]);
});

test('a card picture without an id has no id attribute, and an id is read from either field', () => {
    const card = {
        url: 'https://example.com/article',
        domain: 'example.com',
        title: 'An article',
        description: '',
        pictureUrl: copiedAttachment.url,
    };
    assert.ok(!linkCardHtml({ ...card, pictureId: null }).includes('data-iarf-attachment-id'));
    assert.ok(!linkCardHtml({ ...card, pictureId: 0 }).includes('data-iarf-attachment-id'));

    assert.equal(pictureIdOf(copiedAttachment), 4242);
    assert.equal(pictureIdOf({ attachment_id: 7, url: '/x', type: 'image' }), 7);
    assert.equal(pictureIdOf({ url: '', type: 'image' }), null);
    assert.equal(pictureIdOf(null), null);
});
