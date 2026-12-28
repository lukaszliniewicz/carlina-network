import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { useForm, useWatch } from 'react-hook-form';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
// Required, as the compiled editor requires it: both must share one copy of the client's context.
const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let dom, Occurrences, media;
before(async () => {
    dom = new JSDOM('<html lang="en"><body></body></html>', { url: 'https://library.invalid' });
    new Function('window', wpI18nStubScript)(dom.window);
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.HTMLElement = dom.window.HTMLElement;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    const compiled = await build({
        stdin: {
            contents: `export {default as Occurrences} from './components/OccurrenceList'; export * from './courseEditorMedia';`,
            resolveDir: path.join(frontend, 'src/features/lms/pages/CourseWizard'),
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        loader: { '.css': 'empty' },
        external: ['react', 'react/jsx-runtime', 'react-hook-form', '@tanstack/react-query'],
        plugins: [
            {
                name: 'passive-editor-children',
                setup(builder) {
                    builder.onResolve(
                        {
                            filter: /(?:SessionSubtitles|SessionContributorSelector|SessionCoverEditor|Resource(?:DocumentOptionsPanel|Composer|InstructionsEditor|ReadingStartsEditor)|YouTubeMetadataFields|\/Icon)$/,
                        },
                        ({ path: name }) => ({ path: name, namespace: 'passive-child' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'passive-child' }, () => ({
                        contents: 'export default function Child(){return null}',
                        loader: 'js',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'passive-feedback',
                    }));
                    builder.onLoad({ filter: /^feedback$/, namespace: 'passive-feedback' }, () => ({
                        contents:
                            'export const toast={warning(){},error(){},success(){}};export const confirmDialog=async()=>true;',
                        loader: 'js',
                    }));
                },
            },
        ],
        logLevel: 'silent',
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ Occurrences, ...media } = module.exports);
});
after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.HTMLElement;
    delete globalThis.IS_REACT_ACT_ENVIRONMENT;
});

const ready = (overrides = {}) => ({
    id: 77,
    entity_type: 'syllabus',
    entity_id: 10,
    role: 'main',
    language_code: 'en',
    timeline_group: 'original',
    readiness_status: 'ready',
    sources: [{ id: 8, provider: 'local', library_version_id: 501, readiness_status: 'ready' }],
    ...overrides,
});

test('editor presence requires exact canonical identity, role, readiness and source', () => {
    assert.equal(media.editorMediaTrack([], 'syllabus', 10), undefined);
    for (const track of [
        ready({ entity_id: 11 }),
        ready({ entity_type: 'attachment' }),
        ready({ id: 0 }),
        ready({ readiness_status: 'draft' }),
        ready({ role: undefined, version_role: 'main' }),
        ready({ sources: [{ library_version_id: 501, readiness_status: 'processing' }] }),
        ready({
            sources: [
                {
                    provider: 'youtube',
                    provider_ref: 'bad',
                    url: 'https://youtube.invalid/abcdefghijk',
                    readiness_status: 'ready',
                },
            ],
        }),
        ready({ role: 'dub', dub_mode: 'alternate_audio' }),
    ])
        assert.equal(media.editorMediaTrack([track], 'syllabus', 10), undefined);
    const dub = ready({ role: 'dub', dub_mode: 'separate_video' });
    assert.deepEqual(media.editorMediaTrack([dub], 'syllabus', 10), dub);
    assert.equal(media.editorMediaTrack([dub], 'attachment', 10), undefined);
    const recording = ready();
    assert.deepEqual(media.editorMediaTrack([recording], 'syllabus', 10), recording);
});

test('metadata retains independent links and removes only its response delivery proxy', () => {
    assert.equal(
        media.editableMaterialUrl({ context: 'link', url: 'https://reference.invalid' }),
        'https://reference.invalid',
    );
    assert.equal(
        media.editableMaterialUrl({ context: 'resource', url: 'https://reference.invalid' }),
        'https://reference.invalid',
    );
    assert.equal(
        media.editableMaterialUrl({
            context: 'resource',
            url: 'https://library.invalid/course/download?_wpnonce=current',
            download_url: 'https://library.invalid/course/download',
        }),
        '',
    );
});

async function render(tracks, operation) {
    const element = document.createElement('div');
    document.body.append(element);
    const root = createRoot(element);
    const calls = [];
    function Harness() {
        const form = useForm({
            defaultValues: {
                items: [
                    {
                        occurrences: [
                            {
                                id: 10,
                                title: 'Occurrence',
                                file_version_id: 999,
                                youtube_id: 'legacyonly1',
                                attachments: [
                                    {
                                        id: 12,
                                        context: 'link',
                                        title: 'Reference',
                                        url: 'https://reference.invalid',
                                    },
                                ],
                            },
                        ],
                    },
                ],
                course_materials: [],
            },
        });
        const occurrences = useWatch({ control: form.control, name: 'items.0.occurrences' });
        return React.createElement(Occurrences, {
            courseId: 42,
            expectedRevision: 7,
            onRevision() {},
            onSubtitleBusyChange() {},
            subtitleBusy: false,
            subtitleLanguages: [],
            nestIndex: 0,
            timezone: 'UTC',
            onChangeTimezone() {},
            control: form.control,
            register: form.register,
            setValue: form.setValue,
            occurrences,
            mediaTracks: tracks,
            directUploadMutation: { isPending: false },
            removeTypedMedia: async (...args) => {
                calls.push(args);
                return true;
            },
            uploadState: { gdrive: 0, youtube: 0 },
            onAdoptDrive() {},
        });
    }
    try {
        await act(async () =>
            root.render(
                React.createElement(
                    QueryClientProvider,
                    { client: new QueryClient() },
                    React.createElement(Harness),
                ),
            ),
        );
        await operation(element, calls);
        for (const input of element.querySelectorAll('input[type="hidden"]'))
            assert.doesNotMatch(
                input.name,
                /file_version_id|subtitle_version_id|gdrive_file_id|youtube_id|is_encrypted/,
            );
    } finally {
        await act(async () => root.unmount());
        element.remove();
    }
}

test('rendered occurrence ignores flat-only state while retaining link metadata', async () => {
    await render([], async (element, calls) => {
        assert.equal(element.querySelector('[aria-label="Remove recording from draft"]'), null);
        assert.equal(
            element.querySelector('input[name$=".url"]')?.value,
            'https://reference.invalid',
        );
        assert.deepEqual(calls, []);
    });
});

test('rendered recording removal passes the canonical track identity', async () => {
    await render([ready()], async (element, calls) => {
        const remove = element.querySelector('[aria-label="Remove recording from draft"]');
        assert.ok(remove);
        await act(async () =>
            remove.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true })),
        );
        assert.deepEqual(calls, [[10, 77, 'recording']]);
    });
});

test('a stored recording of a time still says that YouTube is preparing its video', async () => {
    const key = 'iarf:lms:youtube-pending:0:42:syllabus:10';
    dom.window.localStorage.setItem(
        key,
        JSON.stringify({
            course_id: 42,
            entity_type: 'syllabus',
            entity_id: 10,
            role: 'main',
            language: 'en',
            timeline_group: 'original',
            library_version_id: 501,
            provider_ref: 'abcdefghijk',
        }),
    );
    globalThis.localStorage = dom.window.localStorage;
    try {
        await render([ready()], async (element) => {
            assert.ok(element.querySelector('[aria-label="Remove recording from draft"]'));
            assert.match(element.textContent, /YouTube is still preparing the video/);
        });
    } finally {
        dom.window.localStorage.removeItem(key);
        delete globalThis.localStorage;
    }
});
