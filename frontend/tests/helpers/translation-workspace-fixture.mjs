import { createServer } from 'node:http';
import { createHash } from 'node:crypto';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { wpI18nStubScript } from './wp-i18n-stub.mjs';

/**
 * The real translation workspace, bundled from source, over a scripted LMS API that keeps
 * the server's rules: one course revision that every write checks and moves on, source
 * hashes, one localization row per item and language, and `wp_kses_post`'s self-closing
 * breaks, and `sanitize_text_field` on titles. `server` is the state the tests read and change, as another person would.
 */
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const entry = `
import { createRoot } from 'react-dom/client';
import { useState } from 'react';
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import { BrowserRouter } from 'react-router';
import TranslationWorkspace from '@/features/lms/pages/CourseWizard/components/TranslationWorkspace';
import { mountFeedbackSystem } from '@/shared/feedback/mountFeedbackSystem';
import { installUnsavedWorkGuard } from '@/shared/unsaved/unsavedWork';
import client from '@/api/client';
import './src/shared/appearance/appearance.css';

installUnsavedWorkGuard();
mountFeedbackSystem();
const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } } });
window.fixtureQueries = queryClient;
window.fixtureExits = 0;

function Page() {
    const { data } = useQuery({
        queryKey: ['lms-course', 1],
        queryFn: () => client.get('iarf-lms/v1/courses/1').then((res) => res.data),
    });
    const [revision, setRevision] = useState(0);
    if (!data) return null;
    return (
        <TranslationWorkspace
            course={{ ...data, content_revision: Math.max(revision, data.content_revision) }}
            asyncPublicationEnabled={false}
            forceFullViewport
            onRevision={(next) => setRevision((current) => Math.max(current, next))}
            onExitToSource={() => { window.fixtureExits += 1; }}
        />
    );
}

const host = document.getElementById('root');
host.className = 'iarf-network';
host.setAttribute('data-iarf-appearance', 'v1');
createRoot(host).render(
    <QueryClientProvider client={queryClient}>
        <BrowserRouter><Page /></BrowserRouter>
    </QueryClientProvider>,
);
`;

export const hashOf = (...parts) => createHash('sha256').update(parts.join('\u0000')).digest('hex');
const kses = (html) => String(html).replace(/<br>/g, '<br />');
const textField = (value) =>
    String(value)
        .replace(/<[^>]*>/g, '')
        .replace(/\s+/g, ' ')
        .trim();

let bundle;
async function bundled() {
    bundle ??= (async () => {
        const directory = await mkdtemp(path.join(tmpdir(), 'iarf-translation-workspace-'));
        await build({
            stdin: { contents: entry, sourcefile: 'entry.tsx', resolveDir: root, loader: 'tsx' },
            bundle: true,
            splitting: true,
            format: 'esm',
            jsx: 'automatic',
            outdir: directory,
            entryNames: 'main',
            alias: { '@': path.join(root, 'src') },
            loader: { '.css': 'css', '.scss': 'empty', '.svg': 'dataurl' },
            define: { 'process.env.NODE_ENV': '"production"', 'import.meta.env': '{}' },
            logLevel: 'silent',
        });
        process.on('exit', () => void rm(directory, { recursive: true, force: true }));
        return directory;
    })();
    return bundle;
}

export async function removeWorkspaceBundle() {
    if (bundle) await rm(await bundle, { recursive: true, force: true });
    bundle = undefined;
}

export async function startTranslationWorkspaceFixture({
    course: courseOverrides = {},
    description = '<p>Source one.</p><p>Source two.</p>',
    translations = {},
    languages = ['de', 'fr'],
    capabilities = {},
    sessions = [{ id: 10, title: 'First session', description: '<p>About the session.</p>' }],
    canManage = true,
    headings = null,
    texts = [],
    readable = null,
    invitations = [],
} = {}) {
    const directory = await bundled();
    const server = {
        revision: 5,
        source: {
            'course:1': { title: 'Paths of encounter', description },
            ...Object.fromEntries(
                sessions.map((s) => [
                    `syllabus:${s.id}`,
                    { title: s.title, description: s.description },
                ]),
            ),
        },
        /** language -> key -> localization row */
        rows: {},
        headings,
        /** The item keys this translator's read holds; all when null. */
        readable,
        /** Translated texts: id -> { title, body, status }. */
        texts: Object.fromEntries(texts.map((text) => [text.id, { ...text }])),
        /** Every write that reached the API, in order. */
        writes: [],
        reads: [],
        /** Set to a promise to hold the answers of writes back. */
        hold: null,
        unknown: [],
        /** The translator invitations the course lists, in the server's row shape. */
        invitations: invitations.map((row) => ({ ...row })),
    };
    const sourceHash = (key) => hashOf(server.source[key].title, server.source[key].description);
    for (const [language, rows] of Object.entries(translations)) {
        server.rows[language] = {};
        for (const [key, row] of Object.entries(rows))
            server.rows[language][key] = {
                title: '',
                description: '',
                review_notes: '',
                status: 'draft',
                source_hash: sourceHash(key),
                ...row,
            };
    }
    /** A save made by somebody else. */
    server.saveElsewhere = (language, key, change) => {
        server.rows[language] ??= {};
        server.rows[language][key] = {
            title: '',
            description: '',
            review_notes: '',
            status: 'draft',
            source_hash: sourceHash(key),
            ...server.rows[language][key],
            ...change,
        };
        server.revision += 1;
    };

    const localization = (language, key) => {
        const row = server.rows[language]?.[key];
        if (!row) return null;
        const [entity_type, id] = key.split(':');
        return {
            ...row,
            entity_type,
            entity_id: Number(id),
            language,
            language_code: language,
            workflow_status: row.status,
            is_stale: row.source_hash !== sourceHash(key),
            revision: 1,
        };
    };
    const unit = (language, key) => {
        const [entity_type, id] = key.split(':');
        const row = server.rows[language]?.[key];
        return {
            entity_type,
            entity_id: Number(id),
            source: { language: 'en', ...server.source[key] },
            source_hash: sourceHash(key),
            target: {
                exists: Boolean(row),
                title: row?.title ?? '',
                description: row?.description ?? '',
                review_notes: row?.review_notes ?? '',
                status: row?.status ?? 'missing',
                is_stale: Boolean(row) && row.source_hash !== sourceHash(key),
            },
        };
    };
    const course = () => ({
        id: 1,
        slug: 'paths',
        source_language: 'en',
        content_revision: server.revision,
        ...server.source['course:1'],
        available_languages: languages.map((language) => ({ language, delivery_level: 'text' })),
        syllabus: sessions.map((s) => ({
            id: s.id,
            ...server.source[`syllabus:${s.id}`],
            attachments: [],
            occurrences: [],
        })),
        course_materials: [],
        media_tracks: [],
        ...(server.headings || texts.length
            ? {
                  feature_flags: { course_structure: true },
                  structure: {
                      pages: texts.map((text) => ({
                          id: text.id,
                          syllabus_id: 10,
                          title: `Text ${text.id}`,
                      })),
                  },
              }
            : {}),
        capabilities: {
            can_manage_course: canManage,
            can_translate: true,
            can_submit_review: true,
            can_approve: true,
            ...capabilities,
        },
        ...courseOverrides,
    });

    const answer = async (req, url, body) => {
        const route = url.pathname.replace('/wp-json/', '');
        const method = req.headers['x-http-method-override'] || req.method;
        if (method === 'GET') server.reads.push(route);
        const conflict = () =>
            body.expected_revision !== server.revision && [
                409,
                {
                    code: 'course_revision_conflict',
                    message: 'The course changed after it was read.',
                    data: { status: 409, content_revision: server.revision },
                },
            ];
        const revoked = route.match(/translation-invitations\/(\d+)$/);
        if (revoked && method === 'DELETE') {
            const id = Number(revoked[1]);
            server.writes.push({ kind: 'invitation-revoke', id });
            const row = server.invitations.find((invitation) => invitation.id === id);
            if (!row)
                return [404, { code: 'translation_invitation_not_found', data: { status: 404 } }];
            row.status = 'revoked';
            row.revoked_at = '2035-01-18 10:00:00';
            return [200, { success: true, invite_id: id, status: 'revoked' }];
        }
        if (method === 'GET') {
            if (route === 'iarf-lms/v1/courses/1') return [200, course()];
            if (/content-languages|lms\/v1\/languages/.test(route))
                return [
                    200,
                    [
                        { code: 'en', english_name: 'English' },
                        { code: 'de', english_name: 'German' },
                        { code: 'fr', english_name: 'French' },
                    ],
                ];
            if (route === 'iarf-lms/v1/courses/1/languages')
                return [
                    200,
                    {
                        content_revision: server.revision,
                        languages: languages.map((language) => ({
                            language,
                            delivery_level: 'text',
                            completion_percent: 0,
                        })),
                    },
                ];
            if (route.endsWith('/translation-assignees'))
                return [200, { users: [{ id: 9, display_name: 'Ada' }] }];
            if (route.endsWith('/translation-invitations'))
                return [200, { invitations: server.invitations }];
            if (route === 'iarf-lms/v1/courses/1/localizations') {
                const language = url.searchParams.get('language');
                return [
                    200,
                    {
                        content_revision: server.revision,
                        localizations: Object.keys(server.rows[language] ?? {}).map((key) =>
                            localization(language, key),
                        ),
                        source_entities: Object.keys(server.source).map((key) => ({
                            entity_type: key.split(':')[0],
                            entity_id: Number(key.split(':')[1]),
                            source_hash: sourceHash(key),
                        })),
                    },
                ];
            }
            const workspace = route.match(/translation-workspace\/([\w-]+)$/);
            if (workspace) {
                const type = url.searchParams.get('entity_type');
                const id = url.searchParams.get('entity_id');
                const units = Object.keys(server.source)
                    .filter((key) => !server.readable || server.readable.includes(key))
                    .filter((key) => !type || key === `${type}:${id}`)
                    .map((key) => unit(workspace[1], key));
                return [200, { content_revision: server.revision, units, total_pages: 1 }];
            }
        }
        if (/structure\/translations(\/de)?$/.test(route)) {
            if (method === 'GET')
                return [
                    200,
                    {
                        course_id: 1,
                        content_revision: server.revision,
                        language: 'de',
                        sections: server.headings ?? [],
                    },
                ];
            server.writes.push({ kind: 'headings', ...body });
            await server.hold;
            const refused = conflict();
            if (refused) return refused;
            for (const entry of body.sections)
                Object.assign(
                    server.headings.find((row) => row.id === entry.id),
                    entry,
                );
            server.revision += 1;
            return [
                200,
                {
                    course_id: 1,
                    content_revision: server.revision,
                    language: 'de',
                    sections: server.headings,
                },
            ];
        }
        const text = route.match(/pages\/(\d+)\/translations(?:\/([\w-]+))?(\/status)?$/);
        if (text) {
            const [, id, language, status] = text;
            const stored = server.texts[id];
            const row = () => ({
                page_id: Number(id),
                language,
                ...stored,
                body_hash: hashOf(stored.body),
                stale: false,
                can_submit: true,
                can_approve: true,
                outline: [],
                source: { title: `Text ${id}`, body: '<p>Source.</p>', body_hash: hashOf('s') },
            });
            if (!language)
                return [200, { translations: [{ language: 'de', status: stored.status }] }];
            if (method === 'GET') return [200, row()];
            server.writes.push({ kind: 'text-status', ...body });
            const refused = conflict();
            if (refused) return refused;
            if (status) stored.status = body.status;
            server.revision += 1;
            return [200, { ...row(), content_revision: server.revision, checks: [], removed: [] }];
        }
        if (route === 'iarf-lms/v1/courses/1/languages' && method !== 'GET') {
            server.writes.push({ kind: 'languages', ...body });
            server.revision += 1;
            return [200, { content_revision: server.revision, languages: body.languages }];
        }
        const save = route.match(/localizations\/(\w+)\/(\d+)\/([\w-]+)$/);
        const status = route.match(/localizations\/(\w+)\/(\d+)\/([\w-]+)\/transition$/);
        const source = route.match(/translation-source\/(\w+)\/(\d+)$/);
        if (status && method === 'POST') {
            const [, type, id, language] = status;
            server.writes.push({ kind: 'status', key: `${type}:${id}`, language, ...body });
            const refused = conflict();
            if (refused) return refused;
            server.rows[language][`${type}:${id}`].status = body.status;
            // As the server does: a transition that sends notes stores them, and one that sends none keeps the stored ones.
            if (typeof body.review_notes === 'string')
                server.rows[language][`${type}:${id}`].review_notes = body.review_notes.trim();
            server.revision += 1;
            return [200, { status: body.status, content_revision: server.revision }];
        }
        if (save && method !== 'GET') {
            const [, type, id, language] = save;
            const key = `${type}:${id}`;
            server.writes.push({ kind: 'target', key, language, ...body });
            await server.hold;
            const refused = conflict();
            if (refused) return refused;
            if (body.source_hash !== sourceHash(key))
                return [409, { code: 'localization_source_changed', data: { status: 409 } }];
            server.rows[language] ??= {};
            server.rows[language][key] = {
                status: 'draft',
                title: textField(body.title),
                description: kses(body.description),
                review_notes: (body.review_notes ?? '').trim(),
                source_hash: body.source_hash,
            };
            server.revision += 1;
            return [
                200,
                { content_revision: server.revision, localization: localization(language, key) },
            ];
        }
        if (source && method !== 'GET') {
            const key = `${source[1]}:${source[2]}`;
            server.writes.push({ kind: 'source', key, ...body });
            await server.hold;
            const refused = conflict();
            if (refused) return refused;
            server.source[key] = {
                title: textField(body.title),
                description: kses(body.description),
            };
            server.revision += 1;
            return [
                200,
                {
                    ...server.source[key],
                    source_hash: sourceHash(key),
                    content_revision: server.revision,
                },
            ];
        }
        server.unknown.push(`${method} ${route}`);
        return [404, { code: 'rest_no_route' }];
    };

    const http = createServer(async (req, res) => {
        const url = new URL(req.url, 'http://fixture');
        if (url.pathname.startsWith('/wp-json/')) {
            let text = '';
            for await (const chunk of req) text += chunk;
            const [code, data] = await answer(req, url, text ? JSON.parse(text) : {});
            res.writeHead(code, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify(data));
            return;
        }
        const file = path.join(directory, path.basename(url.pathname));
        if (/\.(js|css)$/.test(url.pathname)) {
            res.setHeader(
                'Content-Type',
                url.pathname.endsWith('.js') ? 'text/javascript' : 'text/css',
            );
            res.end(await readFile(file).catch(() => ''));
            return;
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><head><link rel="stylesheet" href="/main.css"></head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',nonce:'fixture',user_id:7,app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => http.listen(0, '127.0.0.1', resolve));

    return {
        server,
        origin: `http://127.0.0.1:${http.address().port}`,
        close: () => {
            http.closeAllConnections();
            return new Promise((resolve) => http.close(resolve));
        },
    };
}
