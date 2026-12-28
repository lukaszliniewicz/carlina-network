/**
 * Source of fixture F (`tests/fixtures/lms-page/fixture.html`): one document
 * holding every construct of an LMS text, as ProseMirror JSON. F itself is what
 * the page schema's getHTML() writes for it, so shared nodes come out exactly as
 * the shared editor renders them; nothing in F is written by hand.
 *
 * Regenerate F after changing this file or the schema:
 *   UPDATE_LMS_PAGE_FIXTURE=1 npm run test:lms-page-vocabulary
 */

const text = (value, ...marks) => ({
    type: 'text',
    text: value,
    ...(marks.length ? { marks } : {}),
});
const mark = (type, attrs) => (attrs ? { type, attrs } : { type });
const block = (type, content = [], attrs) => ({
    type,
    ...(attrs ? { attrs } : {}),
    ...(content.length ? { content } : {}),
});
const p = (...content) => block('paragraph', content);
const heading = (level, ...content) => block('heading', content, { level });
const li = (...content) => block('listItem', content);
const cell = (type, attrs, ...content) => block(type, content.length ? content : [p()], attrs);

/** Heading ids by contract 4.2: what the PHP normaliser writes. */
// WordPress remove_accents() transliterates these letters instead of dropping them
// (the combining-mark strip below cannot): the same table the PHP slug sees.
const TRANSLITERATED = { ł: 'l', ß: 'ss', ø: 'o', æ: 'ae', œ: 'oe', đ: 'd', ð: 'd', þ: 'th' };
export const pageHeadingSlug = (value) =>
    value
        .toLowerCase()
        .replace(/[łßøæœđðþ]/g, (letter) => TRANSLITERATED[letter])
        .normalize('NFD')
        .replace(/\p{M}+/gu, '')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 60)
        .replace(/^-+|-+$/g, '');

const nodeText = (node) =>
    node.type === 'text' ? node.text : (node.content || []).map(nodeText).join('');

export const assignPageHeadingIds = (doc) => {
    const used = new Set();
    let position = 0;
    const visit = (node) => {
        if (node.type === 'heading') {
            position += 1;
            const slug = pageHeadingSlug(nodeText(node));
            const base = slug.length < 3 ? `h-s${position}` : `h-${slug}`;
            let id = base;
            for (let suffix = 2; used.has(id); suffix += 1) id = `${base}-${suffix}`;
            used.add(id);
            node.attrs = { ...node.attrs, id };
        }
        (node.content || []).forEach(visit);
    };
    visit(doc);
    return doc;
};

const link = (href, title) =>
    mark('link', {
        href,
        target: '_blank',
        rel: 'noopener noreferrer nofollow',
        class: 'text-primary hover:underline',
        title: title ?? null,
    });

export const buildFixtureDocument = () =>
    assignPageHeadingIds({
        type: 'doc',
        content: [
            heading(2, text('Reading '), text('the', mark('italic')), text(' sources')),
            p(
                text('Plain text with '),
                text('bold', mark('bold')),
                text(', '),
                text('italic', mark('italic')),
                text(', '),
                text('struck', mark('strike')),
                text(', '),
                text('inline code', mark('code')),
                text(', E = mc'),
                text('2', mark('superscript')),
                text(', H'),
                text('2', mark('subscript')),
                text('O, Tom & Jerry < 3 > 2, 10 km from Łódź.'),
                block('hardBreak'),
                text('A second line with a '),
                text('link', link('https://example.org/reading?a=1&b=2', 'Reading list > week 1')),
                text(' and a '),
                text('mail link', link('mailto:office@example.org', 'Write to the office')),
                text('.'),
            ),
            p(
                text('The speaker turns to this at '),
                text('09:42', mark('lmsSeek', { seek: '582', slot: null })),
                text(' and, in the second session, at '),
                text('1:18:02', mark('lmsSeek', { seek: '4682', slot: '44' }), mark('bold')),
                text('. See '),
                text(
                    'chapter two of the reader',
                    mark('lmsMaterial', {
                        resourceId: '137',
                        page: '16',
                        href: 'https://example.org/library/137/',
                    }),
                ),
                text(' and '),
                text(
                    'the handout',
                    mark('lmsMaterial', {
                        resourceId: '138',
                        page: null,
                        href: '/learning/materials/138',
                    }),
                ),
                text('. We meet again at '),
                block('localTime', [], {
                    instant: '2026-12-10T14:00:00.000Z',
                    sourceLocal: '10-12-2026 15:00',
                    sourceTimezone: 'Europe/Warsaw',
                }),
                text('.'),
            ),
            heading(3, text('Café conversations')),
            block('bulletList', [
                li(p(text('First point')), block('orderedList', [li(p(text('Nested step')))])),
                li(p(text('Second point')), block('bulletList', [li(p(text('Nested point')))])),
            ]),
            block('orderedList', [li(p(text('Third item'))), li(p(text('Fourth item')))], {
                start: 3,
                type: null,
            }),
            block('blockquote', [p(text('A quotation in its own words.'))]),
            block('richQuote', [p(text('Quoted from a post in the feed.'))], {
                activityId: '4521',
                authorName: 'Jane Doe',
            }),
            heading(4, text('Q1')),
            block('table', [
                block('tableRow', [
                    cell('tableHeader', { colwidth: [200] }, p(text('Tradition'))),
                    cell('tableHeader', { colwidth: [150], align: 'center' }, p(text('Founded'))),
                ]),
                block('tableRow', [
                    cell('tableCell', { colwidth: [200] }, p(text('Brahmo Samaj'))),
                    cell('tableCell', { colwidth: [150], align: 'right' }, p(text('1828'))),
                ]),
            ]),
            block('table', [
                block('tableRow', [
                    cell('tableCell', {}, p(text('A default table'))),
                    cell('tableCell', {}, p(text('without widths'))),
                ]),
            ]),
            block('mermaid', [], {
                source: 'graph TD\n  A[Encounter] --> B{Dialogue}\n  B --> C[Change]',
                title: 'Three models',
                caption: 'How encounter leads to change.',
                description: 'A flowchart from encounter through dialogue to change.',
            }),
            // Figures (P6): at the text's width without a caption, wide with one, and small
            // with an empty description (a decorative image).
            block('pageFigure', [], { attachmentId: '4127', alt: 'The meeting house at dusk' }),
            block('pageFigure', [], {
                attachmentId: '4128',
                alt: 'A map of the three routes',
                caption: 'Routes "north" & "south" > the old road.',
                width: 'wide',
            }),
            block('pageFigure', [], { attachmentId: '4129', alt: '', width: 'small' }),
            block('codeBlock', [text('const minutes = Math.max(1, Math.ceil(words / 220));')], {
                language: 'typescript',
            }),
            block('codeBlock', [text('Plain preformatted text\n  keeps its spaces.')]),
            block('horizontalRule'),
            heading(2, text('Reading the sources')),
            block('iframe', [], { src: 'https://www.youtube.com/embed/M7lc1UVf-VE' }),
            heading(
                3,
                text(
                    'A heading long enough to be cut at sixty characters exactly, and trimmed again',
                ),
            ),
            p(text('The end.')),
        ],
    });
