import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import { courseViewFiles, readCourseView } from './helpers/course-view-source.mjs';

// Source contracts for the reading side of course texts (lessons plan P3).
const root = new URL('../src/features/lms/pages/CourseView/', import.meta.url);
const read = (relative) => fs.readFileSync(new URL(relative, root), 'utf8');
const textsDir = new URL('texts/', root);
const textFiles = fs
    .readdirSync(textsDir)
    .filter((name) => /\.(ts|tsx)$/.test(name))
    .map((name) => `texts/${name}`);
const learnerFiles = [...textFiles, 'ReturnToReading.tsx'];

test('a course text reaches the DOM through one sink, and only after the page policy', () => {
    const sinks = learnerFiles.filter((file) => read(file).includes('dangerouslySetInnerHTML'));
    assert.deepEqual(sinks, ['texts/CourseTextBody.tsx']);
    const body = read('texts/CourseTextBody.tsx');
    assert.match(
        body,
        /import \{ sanitizePageHtml \} from '@\/shared\/security\/sanitizePageHtml'/,
    );
    // The quote headings are written from text nodes onto the cleaned string.
    assert.match(
        body,
        /prepareTextHtml\(addQuoteHeadings\(sanitizePageHtml\(body\)\), resolvers, headingOffset\)/,
    );
    assert.equal(body.match(/dangerouslySetInnerHTML/g)?.length, 1);
    assert.match(body, /dangerouslySetInnerHTML=\{\{ __html: html \}\}/);
    // Nothing else in the texts writes markup into the page.
    for (const file of learnerFiles.filter((name) => name !== 'texts/prepareTextHtml.ts'))
        assert.doesNotMatch(read(file), /\.(inner|outer)HTML\s*=|insertAdjacentHTML/, file);
    // prepareTextHtml parses the sanitised string in an inert template and nothing else.
    const prepare = read('texts/prepareTextHtml.ts');
    assert.equal(prepare.match(/\.innerHTML\s*=/g)?.length, 1);
    assert.match(prepare, /template\.innerHTML = sanitized/);
});

test('the course page loads the texts as their own chunks', () => {
    const staticImports = courseViewFiles.flatMap((file) =>
        [
            ...readCourseView(file).matchAll(
                /^import (?!type)[^;]+ from '\.{1,2}\/texts\/([^'.]+)(?:\.ts)?';$/gm,
            ),
        ].map(([, source]) => source),
    );
    assert.deepEqual([...new Set(staticImports)].sort(), ['courseTexts', 'textIndex']);
    assert.match(read('CourseTextRoute.tsx'), /import\('\.\/texts\/CourseTextPage'\)/);
    // P11: a unit's page lists its texts as rows that open the reader, and reads none in place.
    // The rows need the reading time only, which the outline already carries.
    const unitPage = read('CourseUnitPage.tsx');
    assert.doesNotMatch(unitPage, /\.\/texts\//);
    const readings = read('CourseUnitReadings.tsx');
    assert.deepEqual(
        [...readings.matchAll(/^import ([^;]+) from '(\.\/texts\/[^']+)';$/gm)].map(
            ([, names, source]) => [names, source],
        ),
        [['{ readingTimeLabel }', './texts/courseTexts']],
    );
    assert.doesNotMatch(readings, /useCourseText|CourseTextBody/);
    assert.doesNotMatch(read('texts/textIndex.ts'), /^import (?!type)/m);
});

test('decision 18: a learner sees a text as its title and its reading time, never a word for it', () => {
    const strings = learnerFiles.flatMap((file) =>
        [...read(file).matchAll(/\b(?:__|_n|_x)\(\s*(['"])((?:\\.|(?!\1).)*)\1/g)].map(
            ([, , text]) => ({ file, text }),
        ),
    );
    assert.ok(strings.length > 15, 'the learner strings were found');
    const allowed = new Set(['On this page']);
    const named = strings.filter(
        ({ text }) =>
            !allowed.has(text) && /\b(pages?|texts?|lesson texts?|readings?)\b/i.test(text),
    );
    assert.deepEqual(named, []);
    for (const { file, text } of strings) assert.doesNotMatch(text, /\u2014/, `${file}: ${text}`);
});
