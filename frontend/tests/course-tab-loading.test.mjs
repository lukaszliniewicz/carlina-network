import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const courseView = path.join(frontend, 'src/features/lms/pages/CourseView');
const TAB_FILES = [
    'CourseDiscussionTab',
    'CourseParticipantsTab',
    'CourseNotificationsTab',
    'CourseLearningTabs',
];

test('the first code of the course page leaves out the tabs that are not open', async () => {
    const built = await build({
        absWorkingDir: frontend,
        entryPoints: [path.join(courseView, 'index.tsx')],
        bundle: true,
        splitting: true,
        format: 'esm',
        write: false,
        outdir: 'course-view-estimate',
        metafile: true,
        platform: 'browser',
        jsx: 'automatic',
        logLevel: 'silent',
        alias: { '@': path.join(frontend, 'src') },
        loader: {
            '.css': 'empty',
            '.png': 'empty',
            '.jpg': 'empty',
            '.webp': 'empty',
            '.svg': 'empty',
            '.woff': 'empty',
            '.woff2': 'empty',
        },
        define: { 'process.env.NODE_ENV': '"production"' },
    });
    const entry = Object.values(built.metafile.outputs).find((output) =>
        output.entryPoint?.endsWith('CourseView/index.tsx'),
    );
    assert.ok(entry, 'the course page is an entry with its own first code');
    const firstCode = Object.keys(entry.inputs);
    assert.ok(
        firstCode.some((input) => input.endsWith('tabs/CourseAboutTab.tsx')),
        'the about tab, the tab a visitor sees first, is in the first code',
    );
    for (const tab of TAB_FILES) {
        assert.ok(
            !firstCode.some((input) => input.endsWith(`tabs/${tab}.tsx`)),
            `${tab} is not in the first code, so it loads when its tab opens or is reached`,
        );
    }
});

/* The preload: a tab's code starts when the pointer or the keyboard reaches its link. */
const loaded = [];
const settle = () => new Promise((resolve) => setTimeout(resolve, 10));
const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://network.invalid/network/courses/',
});
let preload;

before(async () => {
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        writable: true,
        value: dom.window,
    });
    Object.defineProperty(globalThis, 'document', {
        configurable: true,
        writable: true,
        value: dom.window.document,
    });
    globalThis.__courseTabsLoaded = loaded;
    const built = await build({
        absWorkingDir: frontend,
        entryPoints: [path.join(courseView, 'courseTabLoaders.ts')],
        bundle: true,
        write: false,
        format: 'cjs',
        platform: 'node',
        external: ['react'],
        logLevel: 'silent',
        alias: { '@': path.join(frontend, 'src') },
        plugins: [
            {
                name: 'course-tab-stubs',
                setup(builder) {
                    builder.onResolve(
                        {
                            filter: /\/tabs\/(CourseDiscussionTab|CourseParticipantsTab|CourseNotificationsTab|CourseLearningTabs)$/,
                        },
                        (args) => ({ path: path.basename(args.path), namespace: 'tab-stub' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'tab-stub' }, (args) => {
                        // Evaluating a tab module is what loading its code means here.
                        if (args.path === 'CourseNotificationsTab')
                            return { loader: 'js', contents: "throw new Error('offline');" };
                        const body =
                            args.path === 'CourseLearningTabs'
                                ? 'export const CourseWorkTab = () => null;\nexport const CourseProgressTab = () => null;\n'
                                : 'export default function Tab() { return null; }\n';
                        return {
                            loader: 'js',
                            contents: `globalThis.__courseTabsLoaded.push(${JSON.stringify(args.path)});\n${body}`,
                        };
                    });
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', built.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    preload = module.exports;
});

after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.__courseTabsLoaded;
});

const SLUG = '/network/courses/contemporary-witness';
const tabs = [
    { id: 'about', href: `${SLUG}/` },
    { id: 'discussion', href: `${SLUG}/discussion/` },
    { id: 'students', href: `${SLUG}/students/` },
    { id: 'notifications', href: `${SLUG}/notifications/` },
    { id: 'work', href: `${SLUG}/work/` },
];

/** A link as the course header draws it; the returned text is where the pointer or focus lands. */
function link(href, text) {
    const anchor = dom.window.document.createElement('a');
    anchor.setAttribute('href', href);
    const label = dom.window.document.createElement('span');
    label.textContent = text;
    anchor.append(label);
    dom.window.document.body.append(anchor);
    return label;
}

test('no tab code loads before a link is reached', async () => {
    await settle();
    assert.deepEqual(loaded, []);
});

test('the pointer reaching the discussion link starts its code, and only that', async () => {
    preload.preloadCourseTabFromEvent(link(tabs[1].href, 'News & Discussion'), tabs);
    await settle();
    assert.deepEqual(loaded, ['CourseDiscussionTab']);
});

test('keyboard focus on the participants link starts its code as well', async () => {
    preload.preloadCourseTabFromEvent(link(tabs[2].href, 'Participants'), tabs);
    await settle();
    assert.deepEqual(loaded, ['CourseDiscussionTab', 'CourseParticipantsTab']);
});

test('reaching a link again does not load a tab twice', async () => {
    preload.preloadCourseTabFromEvent(link(tabs[1].href, 'News & Discussion'), tabs);
    await settle();
    assert.deepEqual(loaded, ['CourseDiscussionTab', 'CourseParticipantsTab']);
});

test('a link that is not a course tab, or no link at all, starts nothing', async () => {
    preload.preloadCourseTabFromEvent(link('/network/messages/', 'Messages'), tabs);
    preload.preloadCourseTabFromEvent(null, tabs);
    await settle();
    assert.deepEqual(loaded, ['CourseDiscussionTab', 'CourseParticipantsTab']);
});

test('the learning tabs share one module, and a failed early load stays silent', async () => {
    preload.preloadCourseTab('work');
    preload.preloadCourseTab('progress');
    preload.preloadCourseTab('notifications');
    await settle();
    assert.deepEqual(loaded, [
        'CourseDiscussionTab',
        'CourseParticipantsTab',
        'CourseLearningTabs',
    ]);
});
