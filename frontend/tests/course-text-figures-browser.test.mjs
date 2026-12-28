import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { startTextsFixture } from './helpers/course-texts-fixture.mjs';

// Figures in a course text (lessons plan P6) in the release build: an image at its own size up to
// the column, small and wide, a photo held below a screen and a diagram never shrunk by height,
// the caption under its image, a visible way to open any figure larger (always on a phone, the
// Mermaid diagram's included), a figure the reader may not see, addresses that expired, and the
// white paper under an uploaded diagram in dark mode. Invented pictures, drawn as SVG.

const desktop = { width: 1440, height: 900 };
const phone = { width: 375, height: 812 };
const textAddress = '/network/courses/1/content/unit-20/text/601/';

/** The pictures the fixture serves, by name: width, height and a colour. */
const PICTURES = {
    photo: [800, 500, '#2f6f4e'],
    lamp: [300, 200, '#b7791f'],
    routes: [1200, 400, '#1f4e79'],
    banner: [600, 1600, '#7b341e'],
};
const svg = ([width, height, colour], diagram) =>
    `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}">` +
    (diagram
        ? `<rect x="20" y="20" width="${width / 4}" height="${height / 3}" fill="none" stroke="${colour}" stroke-width="6"/>`
        : `<rect width="${width}" height="${height}" fill="${colour}"/>`) +
    '</svg>';

const asset = (name, profile, version) =>
    `/wp-json/iarf/v1/assets/${name}/${profile}?v=${version}&amp;signature=${'a'.repeat(64)}`;
const figure = (id, name, { alt, caption, width, kind = 'image', version = 1 } = {}) => {
    const [w, h] = PICTURES[name];
    return (
        `<figure class="iarf-figure"${width ? ` data-iarf-width="${width}"` : ''}>` +
        `<img data-iarf-attachment-id="${id}" alt="${alt}" src="${asset(name, kind === 'diagram' ? 'original' : 'large', version)}" ` +
        `data-iarf-full-src="${asset(name, 'original', version)}" width="${w}" height="${h}" ` +
        `data-iarf-media-kind="${kind}" loading="lazy" decoding="async">` +
        (caption ? `<figcaption>${caption}</figcaption>` : '') +
        '</figure>'
    );
};
const mermaid =
    '<figure class="iarf-mermaid"><div class="iarf-mermaid-header"><span class="iarf-mermaid-badge">Diagram</span>' +
    '<strong class="iarf-mermaid-title">Two steps</strong></div><div class="iarf-mermaid-stage">' +
    '<pre class="iarf-mermaid-source"><code class="language-mermaid">graph LR\n  A[Meet] --> B[Talk]</code></pre></div></figure>';

const body = (version = 1) =>
    '<p>Before the pictures.</p>' +
    figure(11, 'photo', {
        alt: 'The meeting house',
        caption: 'The meeting house in spring, seen from the lane that leads up from the river.',
        version,
    }) +
    figure(12, 'lamp', {
        alt: 'A lamp',
        caption: 'The lamp that is lit at the start of every meeting, kept by the oldest member.',
        width: 'small',
        version,
    }) +
    figure(13, 'routes', {
        alt: 'Three routes',
        caption: 'Three routes.',
        width: 'wide',
        kind: 'diagram',
        version,
    }) +
    figure(14, 'banner', { alt: 'A tall banner', version }) +
    '<figure class="iarf-figure"><img data-iarf-attachment-id="15" alt="A removed picture" data-iarf-missing="1"></figure>' +
    '<figure class="iarf-figure"><img data-iarf-attachment-id="16" alt="Elsewhere" src="https://evil.example/x.png"></figure>' +
    `<p>A loose image: <img src="${asset('photo', 'large', version)}" alt="loose"></p>` +
    mermaid +
    '<p>After the pictures.</p>';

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

/** A fixture whose text 601 holds the figures; `expireFirst` makes the first read's addresses fail. */
async function figuresFixture({ expireFirst = false } = {}) {
    let reads = 0;
    const assets = [];
    const fixture = await startTextsFixture({
        texts: {
            601: {
                syllabus_id: 20,
                title: 'Pictures',
                minutes: 2,
                body: () => body(++reads),
            },
        },
        handleExtra: (request, response, url) => {
            const match = /^\/wp-json\/iarf\/v1\/assets\/([a-z]+)\/([a-z]+)$/.exec(url.pathname);
            if (!match || !PICTURES[match[1]]) return false;
            assets.push(`${match[1]}/${match[2]}?v=${url.searchParams.get('v')}`);
            if (expireFirst && url.searchParams.get('v') === '1') {
                response.writeHead(404, { 'Content-Type': 'application/json' });
                response.end('{"code":"media_not_found"}');
                return true;
            }
            response.writeHead(200, { 'Content-Type': 'image/svg+xml' });
            response.end(svg(PICTURES[match[1]], match[1] === 'routes'));
            return true;
        },
    });
    fixtures.push(fixture);
    return { fixture, assets, reads: () => reads };
}

async function open(fixture, { viewport = desktop, ...contextOptions } = {}) {
    const context = await browser.newContext({
        viewport,
        serviceWorkers: 'block',
        locale: 'en-GB',
        timezoneId: 'UTC',
        reducedMotion: 'reduce',
        ...contextOptions,
    });
    const page = await context.newPage();
    const errors = [];
    const offSite = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    page.on('request', (request) => {
        if (!request.url().startsWith(fixture.origin) && !request.url().startsWith('data:'))
            offSite.push(request.url());
    });
    await page.goto(`${fixture.origin}${textAddress}`);
    await page.locator('.course-text-body figure.iarf-figure').first().waitFor();
    return { context, page, errors, offSite };
}

async function done({ context, page, errors, offSite }) {
    assert.ok(
        await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
        'the page never scrolls sideways',
    );
    assert.deepEqual(errors, []);
    assert.deepEqual(
        offSite.filter((url) => url.includes('evil.example')),
        [],
        'no image is fetched from elsewhere',
    );
    await context.close();
}

const loaded = (page, alt) =>
    page.waitForFunction((text) => {
        const image = [...document.querySelectorAll('.course-text-body img')].find(
            (element) => element.alt === text,
        );
        return image instanceof HTMLImageElement && image.complete && image.naturalWidth > 0;
    }, alt);

const boxOf = (page, selector) =>
    page.locator(selector).evaluate((element) => {
        const box = element.getBoundingClientRect();
        return { left: box.left, right: box.right, width: box.width, height: box.height };
    });

test('each figure keeps its own size within its measure; the caption wraps under its image', async () => {
    const { fixture } = await figuresFixture();
    const session = await open(fixture);
    const { page } = session;
    for (const alt of ['The meeting house', 'A lamp', 'Three routes', 'A tall banner'])
        await page
            .locator(`img[alt="${alt}"]`)
            .scrollIntoViewIfNeeded()
            .then(() => loaded(page, alt));

    const column = await boxOf(page, '.course-text-body');
    const photo = await boxOf(page, 'img[alt="The meeting house"]');
    assert.ok(Math.abs(photo.width - column.width) <= 1, 'a wider photo fills the column');
    const lamp = await boxOf(page, 'img[alt="A lamp"]');
    assert.equal(Math.round(lamp.width), 300, 'a small image is never enlarged');
    const caption = await boxOf(page, 'img[alt="A lamp"] + figcaption');
    assert.ok(caption.width <= lamp.width + 1, 'the caption is no wider than its image');
    assert.ok(caption.height > 30, 'a long caption wraps rather than widening the figure');

    // Wide: past the column on both sides, centred on it, no wider than the image.
    const routes = await boxOf(page, 'img[alt="Three routes"]');
    assert.ok(
        routes.width > column.width + 100,
        `wide ${routes.width}px, column ${column.width}px`,
    );
    assert.ok(routes.width <= 960 + 1);
    assert.ok(
        Math.abs((routes.left + routes.right) / 2 - (column.left + column.right) / 2) <= 2,
        'centred on the column',
    );

    // A tall photo is held below most of a screen, and keeps its proportions.
    const banner = await boxOf(page, 'img[alt="A tall banner"]');
    assert.ok(banner.height <= 576 + 1, `banner ${banner.height}px high`);
    assert.ok(Math.abs(banner.width / banner.height - 600 / 1600) < 0.02);

    // Not seen: removed, or an address that is not this site's media; a loose image is dropped.
    const missing = page.locator('.course-text-body .iarf-figure-missing');
    assert.equal(await missing.count(), 2);
    assert.equal(
        await missing.first().getAttribute('aria-label'),
        'Image not available: A removed picture',
    );
    assert.equal(await page.locator('.course-text-body img[alt="Elsewhere"]').count(), 0);
    assert.equal(await page.locator('.course-text-body img[alt="loose"]').count(), 0);
    await done(session);
});

test('a figure opens larger: from its button, shown on hover, or from the image', async () => {
    const { fixture } = await figuresFixture();
    const session = await open(fixture);
    const { page } = session;
    const first = page.locator('.course-text-body figure.iarf-figure').first();
    await loaded(page, 'The meeting house');
    const button = first.getByRole('button', { name: 'Enlarge the image: The meeting house' });
    assert.equal(await button.evaluate((element) => getComputedStyle(element).opacity), '0');
    await first.hover();
    await page.waitForFunction(
        (element) => getComputedStyle(element).opacity === '1',
        await button.elementHandle(),
    );
    await button.click();
    const dialog = page.getByRole('dialog');
    await dialog.waitFor();
    await page.waitForFunction(() =>
        /\/assets\/photo\/original/.test(document.querySelector('[role="dialog"] img')?.src || ''),
    );
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'detached' });

    // The image itself opens the same viewer, at its own place among the text's figures.
    await page.locator('img[alt="Three routes"]').click();
    await dialog.waitFor();
    await page.waitForFunction(() =>
        /\/assets\/routes\/original/.test(document.querySelector('[role="dialog"] img')?.src || ''),
    );
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'detached' });

    // The keyboard reaches the button, and it shows.
    await page.mouse.move(5, 5);
    await button.focus();
    await page.waitForFunction(
        (element) => getComputedStyle(element).opacity === '1',
        await button.elementHandle(),
    );
    await done(session);
});

test('on a phone every figure says it opens larger: images and Mermaid diagrams alike', async () => {
    const { fixture } = await figuresFixture();
    const session = await open(fixture, { viewport: phone, hasTouch: true, isMobile: true });
    const { page } = session;
    const button = page.getByRole('button', { name: 'Enlarge the image: A lamp' });
    await button.scrollIntoViewIfNeeded();
    const size = await button.evaluate((element) => {
        const box = element.getBoundingClientRect();
        return { width: box.width, height: box.height, opacity: getComputedStyle(element).opacity };
    });
    assert.equal(size.opacity, '1');
    assert.ok(size.width >= 44 && size.height >= 44, `${size.width}x${size.height}px`);
    await button.tap();
    const dialog = page.getByRole('dialog');
    await dialog.waitFor();
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'detached' });

    // A diagram is drawn when it comes into view.
    await page.locator('.course-text-body figure.iarf-mermaid').scrollIntoViewIfNeeded();
    const diagram = page.getByRole('button', { name: 'Open diagram viewer: Two steps' });
    await diagram.waitFor();
    const diagramButton = await diagram.evaluate((element) => {
        const box = element.getBoundingClientRect();
        return { width: box.width, height: box.height, opacity: getComputedStyle(element).opacity };
    });
    assert.equal(diagramButton.opacity, '1');
    assert.ok(diagramButton.width >= 44 && diagramButton.height >= 44);
    await diagram.tap();
    await dialog.waitFor();
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'detached' });
    await done(session);
});

test('addresses that expired during a long read are asked for again once', async () => {
    const { fixture, assets, reads } = await figuresFixture({ expireFirst: true });
    const session = await open(fixture);
    const { page } = session;
    await loaded(page, 'The meeting house');
    assert.equal(reads(), 2, 'one more read of the text, no more');
    assert.ok(assets.some((entry) => entry === 'photo/large?v=2'));
    await page.waitForTimeout(500);
    assert.equal(reads(), 2);
    await done(session);
});

test('in dark mode an uploaded diagram keeps a white paper; a photo has none', async () => {
    const { fixture } = await figuresFixture();
    const session = await open(fixture, { colorScheme: 'dark' });
    const { page } = session;
    await page.locator('[data-iarf-mode="dark"]').first().waitFor({ state: 'attached' });
    const backgrounds = await page.evaluate(() =>
        ['Three routes', 'The meeting house'].map(
            (alt) =>
                getComputedStyle(document.querySelector(`.course-text-body img[alt="${alt}"]`))
                    .backgroundColor,
        ),
    );
    assert.deepEqual(backgrounds, ['rgb(255, 255, 255)', 'rgba(0, 0, 0, 0)']);
    await done(session);
});
