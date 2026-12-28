import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './wp-i18n-stub.mjs';

// The course wizard, built from source and served to a browser, with the REST answers of a
// test course. The page is /network/courses/101/edit; ?step= picks the wizard step and
// ?admin=1 makes the signed-in user a site administrator.

const frontendRoot = path.resolve(import.meta.dirname, '../..');

const ENTRY = `
    import React from 'react';
    import { createRoot } from 'react-dom/client';
    import { BrowserRouter, Route, Routes } from 'react-router';
    import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
    import CourseWizard from './src/features/lms/pages/CourseWizard/index.tsx';
    import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
    import { installUnsavedWorkGuard } from './src/shared/unsaved/unsavedWork.ts';
    installUnsavedWorkGuard();
    window.dirtyReports = [];
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    window.queryClient = client;
    const step = Number(new URLSearchParams(window.location.search).get('step') || 1);
    createRoot(document.getElementById('root')).render(
        <QueryClientProvider client={client}>
            <BrowserRouter>
                <Routes>
                    <Route
                        path="/network/courses/:id/edit"
                        element={
                            <CourseWizard
                                initialStep={step}
                                onDirtyChange={(dirty) => window.dirtyReports.push(dirty)}
                            />
                        }
                    />
                    <Route
                        path="/network/courses/new"
                        element={
                            <CourseWizard
                                initialStep={step}
                                onDirtyChange={(dirty) => window.dirtyReports.push(dirty)}
                            />
                        }
                    />
                </Routes>
            </BrowserRouter>
            <FeedbackHost />
        </QueryClientProvider>,
    );
`;

export const zeroSummary = { create: 0, update: 0, delete: 0, unchanged: 0 };

export const unitFixture = (id, title, extra = {}) => ({
    id,
    title,
    description: '',
    start_time: '2027-01-10T10:00:00Z',
    start_date: '2027-01-10T10:00:00Z',
    duration_minutes: 60,
    recording_plan: 'inherit',
    library_sync_mode: 'owned',
    zoom_meeting_id: '',
    zoom_join_url: '',
    zoom_passcode: '',
    publish_to_calendar: false,
    notify_changes: false,
    contributors: [],
    attachments: [],
    occurrences: [],
    ...extra,
});

/** The course read, as the server sends it, from the test's state. */
export function courseOf(state) {
    return {
        id: 101,
        slug: '101',
        title: 'First course',
        type: 'course',
        status: 'draft',
        timezone: state.timezone || 'UTC',
        source_language: 'en',
        content_revision: state.contentRevision,
        syllabus_revision: state.syllabusRevision,
        structure_revision: state.structureRevision,
        structure: state.structure,
        recording_plan: 'inherit',
        access_mode: 'members',
        units_open: 'all',
        manager_user_id: state.managerUserId ?? 1,
        manager: state.manager ?? null,
        capabilities: { can_manage_course: true, can_manage_completion_rules: true },
        feature_flags: {},
        contributors: [],
        organisers: [],
        syllabus: state.items,
        ...state.courseExtra,
    };
}

export function initialState(items, sections = []) {
    return {
        contentRevision: 91,
        syllabusRevision: 's1',
        revision: 1,
        nextId: 12,
        structureRevision: '',
        structure: sections
            ? { pages: [], sections, no_meeting: [], empty_sections: [] }
            : { pages: [] },
        items,
        saves: [],
    };
}

/** Directory answers for the member picker: two members, and the directory's schema. */
export const directoryMembers = [
    {
        id: 7,
        name: 'Ada Lovelace',
        slug: 'ada-lovelace',
        member_types_display: [],
        directory_details: [],
        directory_summary: '',
        directory_badges: [],
    },
    {
        id: 8,
        name: 'Grace Hopper',
        slug: 'grace-hopper',
        member_types_display: [],
        directory_details: [],
        directory_summary: '',
        directory_badges: [],
    },
];

const directorySchema = {
    schema_version: 1,
    revision: '1',
    filters: [],
    details: [],
    member_types: [],
    defaults: {},
};

/** Starts the wizard server and a browser; close() stops both. */
export async function startWizardServer() {
    const directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-wizard-'));
    await build({
        stdin: {
            contents: ENTRY,
            resolveDir: frontendRoot,
            sourcefile: 'course-wizard-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(frontendRoot, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const server = createServer(async (request, response) => {
        const { pathname } = new URL(request.url, 'http://localhost');
        if (pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><style>/* The two utilities the wizard's file inputs use, as Tailwind defines them. */.hidden{display:none}.sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border-width:0}</style><div id="root"></div><script>${wpI18nStubScript}</script><script>window.IARF_Settings = { root: location.origin + '/wp-json/', nonce: '', user_id: 1, is_site_admin: /[?&]admin=1/.test(location.search) };</script><script type="module" src="/main.js"></script>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const browser = await chromium.launch({ headless: true });
    return {
        origin,
        browser,
        async close() {
            await browser.close();
            await new Promise((resolve) => server.close(resolve));
            await rm(directory, { recursive: true, force: true });
        },
    };
}

/**
 * Opens the wizard in a new page with the course's REST answers. `options.hold` names a
 * request to keep open (its route is returned in state.held) until the test answers it.
 */
export async function openWizard(
    harness,
    state,
    {
        step = 1,
        admin = false,
        open = 0,
        extra = () => null,
        newCourse = false,
        ready = newCourse ? null : 'First course',
    } = {},
) {
    const page = await harness.browser.newPage();
    page.setDefaultTimeout(10_000);
    // The first page of a run waits for the whole build to be read, which takes longer on a busy machine.
    page.setDefaultNavigationTimeout(30_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const dialogs = [];
    page.on('dialog', (dialog) => {
        dialogs.push(dialog.type());
        dialog.dismiss().catch(() => undefined);
    });
    const requests = [];
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname.replace(/^.*\/wp-json\//, '');
        let body = null;
        try {
            body = request.postDataJSON();
        } catch {
            body = null;
        }
        requests.push({ method: request.method(), pathname, body });
        const reply = (body) =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(body),
            });
        const handled = await extra(route, request, pathname);
        if (handled !== null) return handled;
        if (request.method() === 'GET' && pathname === 'iarf-lms/v1/courses/101')
            return reply(courseOf(state));
        if (request.method() === 'GET' && pathname === 'iarf-lms/v1/settings')
            return reply({
                user_id: 1,
                timezone: 'UTC',
                feature_flags: {},
                lms_features: {},
                // A connected site, as IARF runs: the Library, Google Drive, Zoom and YouTube.
                connections: {
                    library: true,
                    google_drive: true,
                    zoom: true,
                    youtube_upload: true,
                },
            });
        if (request.method() === 'GET' && pathname === 'iarf/v1/directory/schema')
            return reply(directorySchema);
        if (request.method() === 'GET' && pathname === 'iarf/v1/directory/members')
            return reply({
                items: directoryMembers,
                total: directoryMembers.length,
                page: 1,
                per_page: 20,
                total_pages: 1,
            });
        if (request.method() === 'POST' && pathname === 'iarf-lms/v1/courses/101/syllabus/preview')
            return reply({
                summary: zeroSummary,
                content_revision: state.contentRevision,
                current_revision: state.syllabusRevision,
            });
        if (request.method() === 'POST' && pathname === 'iarf-lms/v1/courses/101/syllabus')
            return reply({
                mode: 'replace',
                applied_revision: state.syllabusRevision,
                summary: zeroSummary,
                content_revision: state.contentRevision,
                save_state: 'saved',
                queued_work: [],
            });
        if (
            request.method() === 'POST' &&
            pathname === 'iarf-lms/v1/courses/101/delivery/preflight'
        )
            return reply({ ready_to_upload: true, blockers: [] });
        return reply([]);
    });
    const query = `step=${step}${admin ? '&admin=1' : ''}${open ? `&open=${open}` : ''}`;
    const path = newCourse ? '/network/courses/new' : '/network/courses/101/edit';
    await page.goto(`${harness.origin}${path}?${query}`);
    // A step without a text box passes `ready: null` and waits for its own words.
    if (ready !== null)
        await page.waitForFunction(
            (value) => [...document.querySelectorAll('input')].some((node) => node.value === value),
            ready,
        );
    return {
        page,
        errors,
        dialogs,
        requests,
        close: () => page.close(),
    };
}
