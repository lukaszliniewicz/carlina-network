import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { startTextEditorFixture } from './helpers/text-editor-fixture.mjs';
import { caretAfter } from './helpers/text-editor-page.mjs';

// Figures in the text editor (lessons plan P6) in the release build: the Image button uploads in
// three steps and inserts the figure where the caret is, showing the image; what is saved is the
// stored form only; a description is asked for unless the image is decorative; double-click
// edits; an SVG the server refuses says why. Invented text and a scripted API.

const desktop = { width: 1440, height: 900 };
const editorPath = '/network/courses/1/manage/texts/1/';
const PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    'base64',
);
const START = '<h2 id="h-start">Start</h2><p>Before the image.</p><p>After the image.</p>';

let browser;
const fixtures = [];
before(async () => {
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    for (const fixture of fixtures) {
        await fixture.close();
        assert.deepEqual(fixture.violations, []);
    }
});

const fixtureWith = async (options) => {
    const fixture = await startTextEditorFixture({ body: START, ...options });
    fixtures.push(fixture);
    return fixture;
};

async function open(fixture) {
    const context = await browser.newContext({
        viewport: desktop,
        locale: 'en-GB',
        timezoneId: 'UTC',
        serviceWorkers: 'block',
    });
    const errors = [];
    const page = await context.newPage();
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${fixture.origin}${editorPath}`);
    await page.locator('.iarf-text-editor-body').waitFor();
    return { context, page, errors };
}

async function done({ context, errors }) {
    assert.deepEqual(errors, []);
    await context.close();
}

const saved = (page) =>
    page.waitForFunction(() =>
        /^Saved \d{1,2}:\d{2}$/.test(
            document
                .querySelector('.iarf-text-editor header [role="status"]')
                ?.textContent?.trim() ?? '',
        ),
    );

test('Image uploads, inserts the figure at the caret and saves only its stored form', async () => {
    const fixture = await fixtureWith();
    const session = await open(fixture);
    const { page } = session;
    await caretAfter(page, 'Before the image.');
    await page.getByRole('button', { name: 'Image', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Add an image' });
    await dialog.waitFor();
    const insert = dialog.getByRole('button', { name: 'Insert' });
    assert.ok(await insert.isDisabled(), 'nothing to insert yet');

    await dialog.getByLabel('Image').setInputFiles({
        name: 'meeting-house.png',
        mimeType: 'image/png',
        buffer: PNG,
    });
    await dialog.locator('img').waitFor();
    assert.ok(await insert.isDisabled(), 'a description, or decorative, is asked for first');
    await dialog.getByLabel('Description').fill('The meeting house');
    await dialog.getByLabel('Caption (optional)').fill('In spring.');
    await dialog.getByRole('radio', { name: 'Wide' }).check();
    await insert.click();
    await dialog.waitFor({ state: 'detached' });

    // Three steps, the bytes to the ticket's own address with its token.
    assert.equal(fixture.figureUploads.starts.length, 1);
    const start = fixture.figureUploads.starts[0];
    assert.equal(start.file_name, 'meeting-house.png');
    assert.equal(start.file_type, 'image/png');
    assert.equal(start.file_size, PNG.length);
    assert.match(start.idempotency_key, /^figure-/);
    assert.match(start.checksum_sha256, /^[0-9a-f]{64}$/);
    assert.equal('language' in start, false, 'the source text names no language');
    assert.deepEqual(fixture.figureUploads.bytes, [
        { size: PNG.length, token: 't'.repeat(64), type: 'image/png' },
    ]);
    assert.equal(fixture.figureUploads.completes.length, 1);

    // The figure stands after the paragraph the caret was in, showing the upload's preview.
    const figure = page.locator('.iarf-text-editor-body figure.iarf-figure');
    await figure.locator('img[src*="fixture-figure.svg"]').waitFor();
    assert.equal(await figure.locator('figcaption').innerText(), 'In spring.');
    assert.deepEqual(
        await page
            .locator('.iarf-text-editor-body > *')
            .evaluateAll((nodes) => nodes.map((node) => node.tagName.toLowerCase())),
        ['h2', 'p', 'figure', 'p', 'p'],
    );

    await page.keyboard.press('Control+s');
    await saved(page);
    const body = fixture.puts.at(-1).body;
    assert.ok(
        body.includes(
            '<figure class="iarf-figure" data-iarf-width="wide"><img data-iarf-attachment-id="901" alt="The meeting house"><figcaption>In spring.</figcaption></figure>',
        ),
        body,
    );
    assert.ok(!body.includes('fixture-figure.svg'), 'no address is saved');
    await done(session);
});

test('double-click edits a figure; decorative leaves the description empty', async () => {
    const fixture = await fixtureWith({
        body: `${START}<figure class="iarf-figure"><img data-iarf-attachment-id="77" alt="A lamp" src="/fixture-figure.svg?v=read" width="640" height="400" data-iarf-media-kind="image"></figure>`,
    });
    const session = await open(fixture);
    const { page } = session;
    const image = page.locator('.iarf-text-editor-body figure.iarf-figure img');
    await image.waitFor();
    await image.dblclick();
    const dialog = page.getByRole('dialog', { name: 'Edit the image' });
    await dialog.waitFor();
    assert.equal(await dialog.getByLabel('Description').inputValue(), 'A lamp');
    await dialog.getByLabel('Decorative', { exact: false }).check();
    await dialog.getByRole('radio', { name: 'Small' }).check();
    await dialog.getByRole('button', { name: 'Update' }).click();
    await dialog.waitFor({ state: 'detached' });
    assert.equal(fixture.figureUploads.starts.length, 0, 'an edit uploads nothing');
    await page
        .locator('.iarf-text-editor-body .iarf-figure-editing-meta', { hasText: 'No description' })
        .waitFor();

    await page.keyboard.press('Control+s');
    await saved(page);
    assert.ok(
        fixture.puts
            .at(-1)
            .body.includes(
                '<figure class="iarf-figure" data-iarf-width="small"><img data-iarf-attachment-id="77" alt=""></figure>',
            ),
    );
    await done(session);
});

test('an SVG the server refuses says why, and the dialog stays open with the choice', async () => {
    const fixture = await fixtureWith({
        figureCompleteResponses: [
            {
                status: 422,
                body: {
                    code: 'figure_svg_rejected',
                    message: 'Rejected.',
                    data: { status: 422 },
                },
            },
        ],
    });
    const session = await open(fixture);
    const { page } = session;
    await caretAfter(page, 'Before the image.');
    await page.getByRole('button', { name: 'Image', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Add an image' });
    await dialog.getByLabel('Image').setInputFiles({
        name: 'map.svg',
        mimeType: 'image/svg+xml',
        buffer: Buffer.from(
            '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>x()</script></svg>',
        ),
    });
    await dialog.getByLabel('Description').fill('A map');
    await dialog.getByRole('button', { name: 'Insert' }).click();
    await dialog.getByRole('alert').filter({ hasText: 'carries scripts' }).waitFor();
    assert.equal(await page.locator('.iarf-text-editor-body figure.iarf-figure').count(), 0);
    // Trying again is the same upload, under the same key.
    await dialog.getByRole('button', { name: 'Insert' }).click();
    await dialog.waitFor({ state: 'detached' });
    assert.equal(fixture.figureUploads.starts.length, 2);
    assert.equal(
        fixture.figureUploads.starts[0].idempotency_key,
        fixture.figureUploads.starts[1].idempotency_key,
    );

    // A file of another kind is refused before any upload.
    await page.locator('.iarf-text-editor-body p', { hasText: 'After the image.' }).click();
    await page.getByRole('button', { name: 'Image', exact: true }).click();
    const again = page.getByRole('dialog', { name: 'Add an image' });
    await again.getByLabel('Image').setInputFiles({
        name: 'notes.pdf',
        mimeType: 'application/pdf',
        buffer: Buffer.from('%PDF-1.4'),
    });
    await again
        .getByText('Choose a JPEG, PNG, GIF, WebP or AVIF image', { exact: false })
        .waitFor();
    assert.ok(await again.getByRole('button', { name: 'Insert' }).isDisabled());
    await done(session);
});
