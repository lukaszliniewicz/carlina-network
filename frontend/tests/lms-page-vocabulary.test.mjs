/**
 * LMS page vocabulary: the page schema, the plugin's vocabulary file, the PHP
 * normaliser and sanitizePageHtml agree on fixture F
 * (P2 contract, section 3).
 *
 *   npm run test:lms-page-vocabulary
 *   UPDATE_LMS_PAGE_FIXTURE=1 npm run test:lms-page-vocabulary   (rewrites F)
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { buildFixtureDocument } from './helpers/lms-page-fixture-source.mjs';
import {
    fixturePath,
    frontendRoot,
    loadPageSchema,
    repoRoot,
    vocabularyPath,
} from './helpers/lms-page-schema.mjs';

const harness = path.join(repoRoot, 'tests/lms_page_normalizer_cli.php');
const vocabulary = JSON.parse(fs.readFileSync(vocabularyPath, 'utf8'));
// Shared with tests/lms_page_normalizer_test.php, which applies them to the PHP rule.
const embedCases = JSON.parse(
    fs.readFileSync(path.join(repoRoot, 'tests/fixtures/lms-page/embed-cases.json'), 'utf8'),
);

// A quoted post as course texts stored it before the heading was written at display time. The editor
// no longer writes it, so F does not hold it, but stored texts do and must still load.
const storedQuoteHeading =
    '<blockquote data-activity-id="4521" data-author="Sam" class="iarf-rich-quote">' +
    '<div class="iarf-quote-header" contenteditable="false"><strong>Sam</strong><span> wrote:</span></div>' +
    '<div class="iarf-quote-content"><p>Quoted from a post in the feed.</p></div></blockquote>';

let loaded;
let fixture;

// F is what the normaliser stores for what the page schema writes: the editor
// writes a literal ">" in attribute values (as browsers serialise them) and the
// normaliser stores "&gt;", so F holds the stored spelling.
let generated;

before(async () => {
    loaded = await loadPageSchema();
    generated = loaded.pageSchema.renderPageHtml(buildFixtureDocument());
    if (process.env.UPDATE_LMS_PAGE_FIXTURE === '1') {
        const stored = normalise(generated);
        assert.equal(
            stored.status,
            0,
            `normaliser refused the generated fixture: ${stored.stderr}`,
        );
        fs.mkdirSync(path.dirname(fixturePath), { recursive: true });
        fs.writeFileSync(fixturePath, `${stored.stdout.replace(/\n$/, '')}\n`);
    }
    fixture = fs.readFileSync(fixturePath, 'utf8').replace(/\n$/, '');
});

after(() => loaded?.close());

const normalise = (html) => {
    assert.ok(
        fs.existsSync(harness),
        `PHP normaliser harness missing: ${path.relative(repoRoot, harness)} (packet B1, contract section 4).`,
    );
    const run = spawnSync('php', [harness], { cwd: frontendRoot, input: html, encoding: 'utf8' });
    return { status: run.status, stdout: run.stdout, stderr: run.stderr };
};

const parse = (html) => {
    const template = loaded.dom.window.document.createElement('template');
    template.innerHTML = html;
    return template.content;
};

const serialise = (html) => {
    const holder = loaded.dom.window.document.createElement('div');
    holder.append(parse(html).cloneNode(true));
    return holder.innerHTML;
};

test('F is what the normaliser stores for what the page schema writes for the fixture source', () => {
    const stored = normalise(generated);
    assert.equal(stored.status, 0, `normaliser refused the generated fixture: ${stored.stderr}`);
    assert.equal(
        stored.stdout.replace(/\n$/, ''),
        fixture,
        'F is stale: run UPDATE_LMS_PAGE_FIXTURE=1 npm run test:lms-page-vocabulary',
    );
    assert.equal(
        serialise(generated),
        serialise(fixture),
        'F is not the document the schema wrote',
    );
    assert.ok(
        fixture.includes('title="Reading list &gt; week 1"'),
        'F lacks an attribute value holding ">" (stored as &gt;)',
    );
});

test('(1) the PHP normaliser leaves F unchanged, byte for byte', () => {
    const result = normalise(fixture);
    assert.equal(result.status, 0, `normaliser refused F: ${result.stderr}`);
    assert.equal(result.stdout.replace(/\n$/, ''), fixture);
});

test('(2) the page schema loads F and writes E; normalising E gives F', () => {
    const written = loaded.pageSchema.renderPageHtml(fixture);
    // Same document; the spelling of ">" in attribute values may differ (see above).
    assert.equal(serialise(written), serialise(fixture), 'the page schema does not reproduce F');
    const result = normalise(written);
    assert.equal(result.status, 0, `normaliser refused E: ${result.stderr}`);
    assert.equal(result.stdout.replace(/\n$/, ''), fixture);
});

test('a quote stored with its heading is kept, and the editor keeps its author and words', () => {
    const stored = normalise(storedQuoteHeading);
    assert.equal(stored.status, 0, `normaliser refused the stored quote: ${stored.stderr}`);
    assert.equal(stored.stdout.replace(/\n$/, ''), storedQuoteHeading);
    assert.equal(
        serialise(loaded.sanitizePageHtml(storedQuoteHeading)),
        serialise(storedQuoteHeading),
    );
    const quote = parse(loaded.pageSchema.renderPageHtml(storedQuoteHeading));
    assert.equal(quote.querySelector('blockquote').getAttribute('data-author'), 'Sam');
    assert.equal(
        quote.querySelector('.iarf-quote-content').textContent,
        'Quoted from a post in the feed.',
    );
});

test("(3) sanitizePageHtml(F) leaves F's document unchanged", () => {
    assert.equal(serialise(loaded.sanitizePageHtml(fixture)), serialise(fixture));
});

test('the PHP normaliser refuses a mention and an image', () => {
    for (const html of [
        '<p><span class="mention" data-type="mention" data-id="5" data-label="Jane">@Jane</span></p>',
        '<p><img src="https://example.org/a.png" alt=""></p>',
    ]) {
        const result = normalise(html);
        assert.equal(result.status, 2, `expected a refusal for ${html}, got: ${result.stdout}`);
        assert.equal(JSON.parse(result.stderr).code, 'page_markup_refused', result.stderr);
    }
});

test('sanitizePageHtml drops what the vocabulary does not list', () => {
    const html =
        '<p data-x="1" onclick="alert(1)">a<img src="x"><script>alert(1)</script>' +
        '<a href="javascript:alert(1)">b</a></p>' +
        '<div class="aspect-video w-full my-3 iarf-iframe-wrapper"><iframe src="https://evil.example/embed"></iframe></div>' +
        '<div class="aspect-video w-full my-3 iarf-iframe-wrapper"><iframe src="http://www.youtube.com/embed/x"></iframe></div>';
    const clean = parse(loaded.sanitizePageHtml(html));
    assert.equal(clean.querySelector('img, script, iframe, [onclick], [data-x]'), null);
    assert.equal(clean.querySelector('a').getAttribute('href'), null);
});

test('the embed rule matches the shared cases in the sanitiser and the page schema', () => {
    assert.ok(embedCases.length >= 16, 'the shared embed cases did not load');
    const escape = (value) =>
        value.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
    for (const { src, accepted } of embedCases) {
        const label = `${JSON.stringify(src)} (${accepted ? 'accepted' : 'refused'})`;
        assert.equal(loaded.isPageEmbedUrl(src), accepted, `isPageEmbedUrl differs for ${label}`);
        const html =
            '<div class="aspect-video w-full my-3 iarf-iframe-wrapper">' +
            `<iframe src="${escape(src)}" frameborder="0" allowfullscreen="true" class="w-full h-full rounded-lg"></iframe></div>`;
        // DOMPurify trims attribute values before the rule sees them, so the sanitiser
        // judges and keeps the trimmed address; whatever it keeps passes the rule.
        const trimmed = src.trim();
        const kept = parse(loaded.sanitizePageHtml(html)).querySelector('iframe');
        assert.equal(
            Boolean(kept),
            loaded.isPageEmbedUrl(trimmed),
            `sanitizePageHtml differs for ${label}`,
        );
        if (kept)
            assert.equal(kept.getAttribute('src'), trimmed, `sanitizePageHtml changed ${label}`);
        const written = parse(loaded.pageSchema.renderPageHtml(html)).querySelector('iframe');
        assert.equal(Boolean(written), accepted, `the page schema differs for ${label}`);
    }
});

test('the shared editor writes the shared nodes of F exactly as F has them', () => {
    const { Editor, sharedExtensions } = loaded;
    const shared = (html) => {
        const editor = new Editor({
            element: null,
            extensions: sharedExtensions.createRichTextExtensions({
                mentionSuggestion: { items: () => [] },
            }),
            content: html,
        });
        try {
            return editor.getHTML();
        } finally {
            editor.destroy();
        }
    };
    const root = parse(fixture);
    const samples = [...root.children]
        // Image figures (P6) exist only in texts; the shared editor's figure is Mermaid's.
        .filter((element) =>
            element.matches(
                'div.tableWrapper, figure.iarf-mermaid, pre, blockquote, div, ul, ol, hr',
            ),
        )
        .map((element) => element.outerHTML);
    samples.push(
        ...[...root.querySelectorAll('a.text-primary, time.iarf-local-time')].map(
            (element) => `<p>${element.outerHTML}</p>`,
        ),
    );
    assert.ok(samples.length >= 12, `only ${samples.length} shared constructs found in F`);
    for (const sample of samples) assert.equal(shared(sample), sample);
});

// Structure check of F against the vocabulary, and the "no dead vocabulary" rule:
// every entry, class and style pattern in the file is used by F at least once.
const entryFor = (element, allowed) => {
    const tag = element.localName;
    const classes = [...element.classList];
    const entries = Object.entries(vocabulary.elements).filter(([, rule]) => rule.tag === tag);
    const match =
        entries.find(([, rule]) => rule.match_class && classes.includes(rule.match_class)) ||
        entries.find(([, rule]) => !rule.match_class);
    return match && allowed.has(match[0]) ? match : null;
};

const expand = (children) =>
    new Set(
        children.flatMap((child) =>
            child.startsWith('@') ? vocabulary.groups[child.slice(1)] : [child],
        ),
    );

const styleDeclarations = (value) =>
    value
        .split(';')
        .map((declaration) => declaration.trim())
        .filter(Boolean);

test('F and the stored quote conform to the vocabulary and use every entry, class and style', () => {
    const used = new Map();
    const usedClasses = new Set();
    const usedStyles = new Set();
    const walk = (node, children, place) => {
        for (const child of node.childNodes) {
            if (child.nodeType === 3) {
                assert.ok(
                    children.includes('#text') || !child.data.trim(),
                    `text not allowed in ${place}`,
                );
                continue;
            }
            const match = entryFor(child, expand(children));
            assert.ok(match, `<${child.localName}> not allowed in ${place}`);
            const [key, rule] = match;
            used.set(key, (used.get(key) || 0) + 1);
            const attributes = rule.attributes || {};
            for (const { name, value } of child.attributes) {
                const attribute = attributes[name];
                assert.ok(attribute, `${key}: attribute ${name} not listed`);
                if (attribute.kind === 'classes') {
                    for (const token of value.split(/\s+/).filter(Boolean)) {
                        const byValue = attribute.values.includes(token);
                        const pattern = attribute.patterns.find((item) =>
                            new RegExp(item).test(token),
                        );
                        assert.ok(byValue || pattern, `${key}: class ${token} not listed`);
                        usedClasses.add(`${key} ${byValue ? token : pattern}`);
                    }
                } else if (attribute.kind === 'style') {
                    for (const declaration of styleDeclarations(value)) {
                        const pattern = attribute.patterns.find((item) =>
                            new RegExp(item).test(declaration),
                        );
                        assert.ok(pattern, `${key}: style ${declaration} not listed`);
                        usedStyles.add(`${key} ${pattern}`);
                    }
                } else if (attribute.kind === 'pattern') {
                    assert.match(value, new RegExp(attribute.pattern), `${key}: ${name}`);
                } else if (attribute.kind === 'enum') {
                    assert.ok(attribute.values.includes(value), `${key}: ${name}="${value}"`);
                }
            }
            for (const name of rule.required_attributes || []) {
                assert.ok(child.hasAttribute(name), `${key}: required ${name} missing`);
            }
            walk(child, rule.children, `${place} > ${key}`);
        }
    };
    walk(parse(fixture), vocabulary.root.children, 'body');
    walk(parse(storedQuoteHeading), vocabulary.root.children, 'body');

    for (const [key, rule] of Object.entries(vocabulary.elements)) {
        assert.ok(
            used.has(key),
            `vocabulary entry ${key} does not appear in F or the stored quote`,
        );
        for (const attribute of Object.values(rule.attributes || {})) {
            if (attribute.kind === 'classes') {
                for (const item of [...attribute.values, ...attribute.patterns]) {
                    assert.ok(usedClasses.has(`${key} ${item}`), `${key}: class ${item} unused`);
                }
            }
            if (attribute.kind === 'style') {
                for (const item of attribute.patterns) {
                    assert.ok(usedStyles.has(`${key} ${item}`), `${key}: style ${item} unused`);
                }
            }
        }
    }
    for (const [group, members] of Object.entries(vocabulary.groups)) {
        for (const member of members) {
            assert.ok(vocabulary.elements[member], `group ${group} names unknown entry ${member}`);
        }
    }
});

test('F carries the contract 4.2 heading ids', () => {
    const ids = [...parse(fixture).querySelectorAll('h2, h3, h4')].map((heading) => heading.id);
    assert.deepEqual(ids, [
        'h-reading-the-sources',
        'h-cafe-conversations',
        'h-s3',
        'h-reading-the-sources-2',
        'h-a-heading-long-enough-to-be-cut-at-sixty-characters-exactly',
    ]);
});

/* Figures (lessons plan P6). */

const SIGNED = 'https://network.invalid/wp-json/iarf/v1/assets/9b2f/large?v=1&amp;signature=ab12';
const readFigure =
    `<figure class="iarf-figure" data-iarf-width="wide"><img data-iarf-attachment-id="4128" alt="A map" src="${SIGNED}" ` +
    `data-iarf-full-src="${SIGNED.replace('/large', '/original')}" width="1200" height="400" ` +
    'data-iarf-media-kind="diagram" loading="lazy" decoding="async"><figcaption>Routes.</figcaption></figure>';

test('a figure as read is written back without what the read added', () => {
    assert.equal(
        loaded.pageSchema.renderPageHtml(readFigure),
        '<figure class="iarf-figure" data-iarf-width="wide"><img data-iarf-attachment-id="4128" alt="A map"><figcaption>Routes.</figcaption></figure>',
    );
    // At the text's width the width is not written; with no caption there is no caption element.
    assert.equal(
        loaded.pageSchema.renderPageHtml(
            '<figure class="iarf-figure" data-iarf-width="text"><img data-iarf-attachment-id="7" alt=""><figcaption>  </figcaption></figure>',
        ),
        '<figure class="iarf-figure"><img data-iarf-attachment-id="7" alt=""></figure>',
    );
    // A figure that names no attachment is not a figure.
    assert.equal(
        loaded.pageSchema.renderPageHtml(
            '<figure class="iarf-figure"><img src="https://example.org/a.png" alt="x"></figure>',
        ),
        '<p></p>',
    );
});

test('the editor keeps what the read gave it to show a figure, and nothing of it is stored', () => {
    const editor = loaded.pageSchema.createPageEditor(readFigure);
    try {
        const figure = editor.state.doc.firstChild;
        assert.equal(figure.type.name, 'pageFigure');
        assert.equal(figure.attrs.src, SIGNED.replace('&amp;', '&'));
        assert.equal(figure.attrs.mediaKind, 'diagram');
        assert.equal(figure.attrs.naturalWidth, 1200);
        assert.ok(!editor.getHTML().includes('src='));
    } finally {
        editor.destroy();
    }
});

test("sanitizePageHtml keeps a figure's read attributes, and only this site's media addresses", () => {
    const clean = parse(loaded.sanitizePageHtml(readFigure)).querySelector('img');
    assert.equal(clean.getAttribute('src'), SIGNED.replace('&amp;', '&'));
    assert.equal(clean.getAttribute('data-iarf-media-kind'), 'diagram');
    assert.equal(clean.getAttribute('width'), '1200');

    const hostile = parse(
        loaded.sanitizePageHtml(
            '<figure class="iarf-figure"><img data-iarf-attachment-id="1" alt="a" src="https://evil.example/x.png" data-iarf-full-src="javascript:alert(1)" width="99999999" data-iarf-media-kind="script"></figure>' +
                `<p>loose <img src="${SIGNED}" alt="b"></p>` +
                `<p data-iarf-full-src="${SIGNED}" loading="lazy">text</p>`,
        ),
    );
    const image = hostile.querySelector('figure img');
    assert.equal(image.getAttribute('src'), null, 'an address elsewhere is dropped');
    assert.equal(image.getAttribute('data-iarf-full-src'), null);
    assert.equal(image.getAttribute('width'), null);
    assert.equal(image.getAttribute('data-iarf-media-kind'), null);
    assert.equal(hostile.querySelectorAll('img').length, 1, 'an image outside a figure is dropped');
    assert.equal(hostile.querySelector('p[data-iarf-full-src], p[loading]'), null);
});
