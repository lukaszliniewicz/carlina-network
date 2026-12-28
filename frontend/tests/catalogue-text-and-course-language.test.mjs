import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let dom, root, container, modules;
const originalTimezone = process.env.TZ;

before(async () => {
    process.env.TZ = 'Europe/London';
    dom = new JSDOM('<html lang="en-GB"><body><div id="root"></div></body></html>', {
        url: 'https://network.invalid/network/courses/',
        locale: 'en-GB',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = {
        root: '/wp-json/',
        app_root: '/network',
        localeContext: { htmlLang: 'en-GB' },
        interface_language: 'en-GB',
        locale: 'en_GB',
        public_content_languages: ['en', 'pl'],
    };
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    // React's legacy input polyfill probes attachEvent on the focused element.
    dom.window.HTMLElement.prototype.attachEvent = () => {};
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        navigator: { language: 'en-GB', languages: ['en-GB'] },
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    const compiled = await build({
        entryPoints: {
            CatalogueHeader: path.join(
                frontend,
                'src/features/lms/pages/CourseCatalog/CatalogueHeader.tsx',
            ),
            CatalogueIntroEditor: path.join(
                frontend,
                'src/features/lms/pages/CourseCatalog/CatalogueIntroEditor.tsx',
            ),
            CourseGrid: path.join(frontend, 'src/features/lms/pages/CourseCatalog/CourseGrid.tsx'),
            UpcomingSessionsRibbon: path.join(
                frontend,
                'src/features/lms/pages/CourseCatalog/UpcomingSessionsRibbon.tsx',
            ),
            courseTextLanguage: path.join(frontend, 'src/features/lms/utils/courseTextLanguage.ts'),
        },
        bundle: true,
        write: false,
        outdir: 'fixture-out',
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime'],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'catalogue-boundaries',
                setup(builder) {
                    const fixtures = [
                        [/^react-router$/, 'react-router'],
                        [/CourseCardCalendarAction$/, 'course-card-calendar-action'],
                        [/CourseLeaveButton$/, 'course-leave-button'],
                        [/MediaLibraryModal$/, 'media-library-modal'],
                        [/RichTextEditor$/, 'rich-text-editor'],
                        [/CoverPositionDialog$/, 'cover-position-dialog'],
                    ];
                    for (const [filter, name] of fixtures) {
                        const namespace = `fixture:${name}`;
                        builder.onResolve({ filter }, () => ({ path: name, namespace }));
                    }
                    const contents = {
                        'react-router': `
                            import React from 'react';
                            export const Link = ({ to, children, ...props }) =>
                                React.createElement('a', { href: typeof to === 'string' ? to : '#', ...props }, children);
                            export const useNavigate = () => () => {};
                            export const useSearchParams = () => [new URLSearchParams(), () => {}];
                        `,
                        'course-card-calendar-action':
                            'export default function Action() { return null; }',
                        'course-leave-button': 'export default function Leave() { return null; }',
                        'media-library-modal': 'export default function Media() { return null; }',
                        'rich-text-editor': `
                            import React from 'react';
                            export default function RichTextEditor({ value, onChange, placeholder }) {
                                return React.createElement('textarea', {
                                    'data-editor': 'rich',
                                    value,
                                    placeholder,
                                    onChange: (event) => onChange(event.target.value),
                                });
                            }
                        `,
                        'cover-position-dialog': 'export default function Cover() { return null; }',
                    };
                    for (const name of Object.keys(contents)) {
                        builder.onLoad({ filter: /.*/, namespace: `fixture:${name}` }, () => ({
                            loader: 'jsx',
                            contents: contents[name],
                        }));
                    }
                },
            },
        ],
    });
    modules = {};
    for (const output of compiled.outputFiles) {
        if (!output.path.endsWith('.js')) continue;
        const name = path.basename(output.path, '.js');
        const module = { exports: {} };
        new Function('require', 'module', 'exports', output.text)(require, module, module.exports);
        modules[name] = module.exports;
    }
    container = dom.window.document.getElementById('root');
    root = createRoot(container);
});

after(async () => {
    await act(() => root?.unmount());
    dom?.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.navigator;
    delete globalThis.IS_REACT_ACT_ENVIRONMENT;
    process.env.TZ = originalTimezone;
});

const render = async (element) => {
    await act(() => root.render(element));
    return container;
};

const headerDraft = (title) => ({
    title,
    imageAttachmentId: 0,
    imageUrl: '',
    imagePosition: { x: 50, y: 50 },
    overlayColor: '#000000',
    overlayIntensity: 80,
});

/* N2: the catalogue header prefers the localised values ------------------- */
test('the catalogue header prefers the display title and intro with their language', async () => {
    const rendered = await render(
        React.createElement(modules.CatalogueHeader.default, {
            header: headerDraft('Stored catalogue title'),
            description: '<p>Stored introduction.</p>',
            titleDisplay: 'Przechowany tytuł katalogu',
            descriptionDisplay: '<p>Przechowywane wprowadzenie.</p>',
            titleLanguage: 'pl',
            descriptionLanguage: 'pl',
        }),
    );
    const heading = rendered.querySelector('h1');
    assert.equal(heading.textContent.trim(), 'Przechowany tytuł katalogu');
    assert.equal(heading.getAttribute('lang'), 'pl');
    const intro = rendered.querySelector('.catalogue-hero-description');
    assert.match(intro.textContent, /Przechowywane wprowadzenie\./);
    assert.equal(intro.getAttribute('lang'), 'pl');
});

test('an English display language adds no lang and keeps the stored title', async () => {
    const rendered = await render(
        React.createElement(modules.CatalogueHeader.default, {
            header: headerDraft('Stored catalogue title'),
            description: '<p>Stored introduction.</p>',
            titleDisplay: 'Stored catalogue title',
            descriptionDisplay: '<p>Stored introduction.</p>',
            titleLanguage: 'en',
            descriptionLanguage: 'en',
        }),
    );
    assert.equal(rendered.querySelector('h1').getAttribute('lang'), null);
    assert.equal(rendered.querySelector('h1').textContent.trim(), 'Stored catalogue title');
});

test('a translated title beside an untranslated intro marks each with its own language', async () => {
    const rendered = await render(
        React.createElement(modules.CatalogueHeader.default, {
            header: headerDraft('Stored catalogue title'),
            description: '<p>Edited introduction.</p>',
            titleDisplay: 'Przechowany tytuł katalogu',
            descriptionDisplay: '<p>Edited introduction.</p>',
            titleLanguage: 'pl',
            descriptionLanguage: 'en',
        }),
    );
    assert.equal(rendered.querySelector('h1').getAttribute('lang'), 'pl');
    assert.equal(rendered.querySelector('.catalogue-hero-description').getAttribute('lang'), null);
});

test('the header preview while editing shows the stored source, not a translation', async () => {
    const rendered = await render(
        React.createElement(modules.CatalogueHeader.default, {
            header: headerDraft('Draft catalogue title'),
            description: '<p>Draft introduction.</p>',
            titleDisplay: 'Przechowany tytuł katalogu',
            descriptionDisplay: '<p>Przechowywane wprowadzenie.</p>',
            titleLanguage: 'pl',
            descriptionLanguage: 'pl',
            editing: true,
        }),
    );
    const heading = rendered.querySelector('h1');
    assert.equal(heading.textContent.trim(), 'Draft catalogue title');
    assert.equal(heading.getAttribute('lang'), null);
    assert.match(
        rendered.querySelector('.catalogue-hero-description').textContent,
        /Draft introduction\./,
    );
    assert.ok(rendered.querySelector('.catalogue-hero-preview-note'), 'the preview is marked');
});

test('the catalogue editor edits the stored source fields', async () => {
    const rendered = await render(
        React.createElement(modules.CatalogueIntroEditor.default, {
            value: '<p>Stored introduction.</p>',
            header: headerDraft('Stored catalogue title'),
            onHeaderChange: () => {},
            getPreviewAspectRatio: () => 3,
            editMode: 'code',
            onModeChange: () => {},
            onChange: () => {},
            onCancel: () => {},
            onSave: () => {},
            saving: false,
        }),
    );
    assert.equal(
        rendered.querySelector('textarea').value,
        '<p>Stored introduction.</p>',
        'the code editor holds the stored intro HTML',
    );
    assert.equal(rendered.querySelector('input[type="text"]').value, 'Stored catalogue title');
});

/* N3: course card excerpts keep block boundaries ------------------------- */
const course = (extra = {}) => ({
    id: 11,
    slug: 'contemporary-witness',
    title: 'Contemporary Witness',
    description:
        '<p>Contemporary Witness</p><p>This four-session course introduces the tradition.</p>',
    type: 'cohort',
    status: 'published',
    access_mode: 'public',
    source_language: 'pl',
    resolved_language: 'pl',
    contributors: [],
    organisers: [],
    available_languages: [],
    feature_flags: {},
    ...extra,
});

test('a card excerpt separates adjacent paragraphs with one space', async () => {
    const rendered = await render(
        React.createElement(modules.CourseGrid.default, {
            items: [course()],
            scope: 'all',
            contentLanguage: 'pl',
            contentLanguages: [],
            isApprovedMember: false,
        }),
    );
    const excerpt = rendered.querySelector('div.line-clamp-3');
    assert.ok(excerpt, 'the excerpt is rendered');
    assert.equal(
        excerpt.textContent,
        'Contemporary Witness This four-session course introduces the tradition.',
    );
    assert.ok(!excerpt.textContent.includes('WitnessThis'), 'paragraphs do not run together');
});

test('a card excerpt separates table and definition cells', async () => {
    const rendered = await render(
        React.createElement(modules.CourseGrid.default, {
            items: [
                course({
                    description:
                        '<table><tr><td>Week one</td><td>Origins</td></tr></table><dl><dt>Tutor</dt><dd>R. Smith</dd></dl>',
                }),
            ],
            scope: 'all',
            contentLanguage: 'pl',
            contentLanguages: [],
            isApprovedMember: false,
        }),
    );
    assert.equal(
        rendered.querySelector('div.line-clamp-3').textContent,
        'Week one Origins Tutor R. Smith',
    );
});

/* N5: course text in another language carries its lang -------------------- */
test('course card title and excerpt carry the resolved content language', async () => {
    const rendered = await render(
        React.createElement(modules.CourseGrid.default, {
            items: [course()],
            scope: 'all',
            contentLanguage: 'pl',
            contentLanguages: [],
            isApprovedMember: false,
        }),
    );
    assert.equal(rendered.querySelector('h3').getAttribute('lang'), 'pl');
    assert.equal(rendered.querySelector('div.line-clamp-3').getAttribute('lang'), 'pl');
});

test('course text language uses the resolved read, falls back to the source, and skips the interface language', () => {
    const { courseContentLanguage, courseTextLanguage } = modules.courseTextLanguage;
    assert.equal(courseContentLanguage({ resolved_language: 'pl', source_language: 'en' }), 'pl');
    assert.equal(courseContentLanguage({ source_language: 'en' }), 'en');
    assert.equal(courseContentLanguage({}), '');
    assert.equal(courseContentLanguage({ resolved_language: 'und' }), '');
    assert.equal(courseTextLanguage({ resolved_language: 'pl' }, 'en-GB'), 'pl');
    assert.equal(courseTextLanguage({ source_language: 'en' }, 'en-GB'), undefined);
    assert.equal(courseTextLanguage({ resolved_language: 'pl-PL' }, 'pl-GB'), undefined);
});

test('the course page title carries the shown content language', async () => {
    const source = await readFile(
        path.join(frontend, 'src/features/lms/pages/CourseView/header/CoursePageHeader.tsx'),
        'utf8',
    );
    // The banner's h1 is the course's title, or a unit's on its page (lessons plan 6.2).
    const mount = source.slice(
        source.indexOf('<CourseBannerTitle'),
        source.indexOf('/>', source.indexOf('<CourseBannerTitle')),
    );
    assert.match(mount, /lang=\{courseTextLanguage\(course, interfaceLocale\)\}/);
    const banner = await readFile(
        path.join(frontend, 'src/features/lms/pages/CourseView/CourseBannerTitle.tsx'),
        'utf8',
    );
    const headings = banner
        .split('<h1')
        .slice(1)
        .map((part) => part.slice(0, part.indexOf('</h1>')));
    assert.equal(headings.length, 2);
    // The course's title in the course's language; a unit's in its own, which can fall back.
    assert.match(headings[0], /lang=\{lang\}/);
    assert.match(headings[0], /\{course\.title\}/);
    assert.match(headings[1], /lang=\{titleLang\(unit\)\}/);
    assert.match(headings[1], /\{unit\.title\}/);
    const about = await readFile(
        path.join(frontend, 'src/features/lms/pages/CourseView/tabs/AboutDescription.tsx'),
        'utf8',
    );
    const description = about.slice(
        about.indexOf('html={course.description}') - 200,
        about.indexOf('html={course.description}') + 200,
    );
    assert.match(description, /lang=\{courseTextLanguage\(course, interfaceLocale\)\}/);
});

/* N4: the Coming up ribbon uses the viewer's time zone ------------------- */
test('the Coming up ribbon formats session times in the viewer time zone', async () => {
    const rendered = await render(
        React.createElement(modules.UpcomingSessionsRibbon.default, {
            courses: [
                course({
                    // Ahead of any test run: the ribbon leaves out meetings that have ended.
                    next_session_time: '2036-11-15T09:00:00Z',
                    is_completed: 0,
                }),
            ],
        }),
    );
    const when = Array.from(rendered.querySelectorAll('span')).find((node) =>
        node.textContent.includes('GMT'),
    );
    assert.ok(when, 'the session time is rendered');
    assert.match(when.textContent, /09:00 GMT/);
    assert.ok(!/BST|GMT\+/.test(when.textContent), 'the site zone offset is not shown');
    const titles = Array.from(rendered.querySelectorAll('span[lang]')).map((node) =>
        node.getAttribute('lang'),
    );
    assert.ok(
        titles.length >= 2 && titles.every((lang) => lang === 'pl'),
        'course and session titles carry the course language',
    );
});

/* N4: list thumbnails of past courses take a picture sized to their slot -- */
test('a list thumbnail offers the stored sizes, and its sizes match the slot widths', async () => {
    const rendered = await render(
        React.createElement(modules.CourseGrid.default, {
            items: [
                course({
                    catalogue_image_url: 'https://network.invalid/cover-large.jpg',
                    catalogue_image_srcset:
                        'https://network.invalid/cover-medium.jpg 768w, https://network.invalid/cover-large.jpg 1024w',
                    catalogue_image_sizes: '(max-width: 1024px) 100vw, 1024px',
                    catalogue_image_width: 1024,
                    catalogue_image_height: 1536,
                }),
            ],
            scope: 'all',
            contentLanguage: 'pl',
            contentLanguages: [],
            isApprovedMember: false,
            layout: 'list',
        }),
    );
    const picture = rendered.querySelector('.catalogue-list-thumb img');
    assert.ok(picture, 'the list row has its picture');
    assert.equal(
        picture.getAttribute('srcset'),
        'https://network.invalid/cover-medium.jpg 768w, https://network.invalid/cover-large.jpg 1024w',
        'the row offers the stored variants, so a small slot can take the medium one',
    );
    assert.equal(picture.getAttribute('sizes'), '(max-width: 479px) 5rem, 7rem');
    const css = await readFile(
        path.join(frontend, 'src/features/lms/pages/CourseCatalog/catalogueList.css'),
        'utf8',
    );
    assert.match(css, /\.iarf-network \.catalogue-list-thumb \{[^}]*width: 7rem;/);
    assert.match(
        css,
        /@media \(max-width: 479px\) \{\s*\.iarf-network \.catalogue-list-thumb \{\s*width: 5rem;/,
        'the phone slot is 5rem, as the sizes attribute says',
    );
});
