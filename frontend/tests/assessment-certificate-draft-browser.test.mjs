import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { compile } from '@tailwindcss/node';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The assessment and certificate editors of the course workspace, from source, with their API
// answering two quizzes and two certificate templates. Each editor reports unsaved edits to
// its owner, and choosing or creating another item asks before it replaces the draft.
const root = path.resolve(import.meta.dirname, '..');
let directory,
    server,
    browser,
    origin,
    stylesheet = '';

const assessment = (id, title) => ({
    id,
    course_id: 101,
    assessment_type: 'quiz',
    title,
    instructions: '',
    status: 'draft',
    draft_revision: 1,
    published_revision_id: 0,
    sort_order: id,
    settings: {
        evaluation_mode: 'graded',
        attempt_policy: {
            max_attempts: 1,
            scoring_strategy: 'highest',
            passing_percent: 70,
            time_limit_minutes: 0,
            shuffle_items: false,
            shuffle_options: false,
            feedback_mode: 'after_grading',
        },
        rubric: [],
    },
    items: [],
    points_possible: 0,
    content_revision: 91,
});
// The same quiz with a file question, a written question and a rubric on the written one.
const itemsAssessment = {
    ...assessment(1, 'Quiz one'),
    items: [
        {
            item_uuid: 'file-item',
            item_type: 'file_submission',
            prompt: 'Upload your work',
            guidance: '',
            points: 10,
            settings: {
                required: true,
                max_file_size_mb: 20,
                max_files: 5,
                accepted_file_types: ['pdf'],
            },
            options: [],
        },
        {
            item_uuid: 'essay-item',
            item_type: 'short_answer',
            prompt: 'Explain your answer',
            guidance: '',
            points: 100,
            settings: { required: true },
            options: [],
        },
    ],
    points_possible: 110,
    settings: {
        ...assessment(1, 'Quiz one').settings,
        rubric: [
            {
                criterion_uuid: 'accuracy',
                item_uuid: 'essay-item',
                label: 'Accuracy',
                description: '',
                points: 100,
                levels: [
                    { level_uuid: 'poor', label: 'Poor', description: '', points: 0 },
                    { level_uuid: 'fair', label: 'Fair', description: '', points: 50 },
                    { level_uuid: 'good', label: 'Good', description: '', points: 100 },
                ],
            },
        ],
    },
};
const template = (id, title) => ({
    id,
    title,
    status: 'draft',
    revision_number: 1,
    template_html: '<p>{{course_title}}</p><p>{{credential_label}}</p><p>Body</p>',
    template_styles: '',
    locale: 'en',
    issuer_snapshot: {
        name: 'Issuer',
        website: '',
        recipient_display: 'full_name',
        validity_days: 0,
    },
    checksum: `checksum-${id}`,
});
const starter = {
    title: 'New certificate',
    template_html: '<p></p>',
    template_styles: '',
    locale: 'en',
    issuer_snapshot: {
        name: 'Issuer',
        website: '',
        recipient_display: 'full_name',
        validity_days: 0,
    },
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-draft-owners-'));
    const bundle = await build({
        metafile: true,
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { BrowserRouter, Route, Routes } from 'react-router';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import AssessmentsModule from './src/features/lms/pages/CourseManagementWorkspace/modules/AssessmentsModule.tsx';
                import CertificatesModule from './src/features/lms/pages/CourseManagementWorkspace/modules/CertificatesModule.tsx';
                import CompletionModule from './src/features/lms/pages/CourseManagementWorkspace/modules/CompletionModule.tsx';
                import LearningDesignModule from './src/features/lms/pages/CourseManagementWorkspace/modules/LearningDesignModule.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                window.queryClient = client;
                const course = { id: 101, slug: '101', title: 'First course', source_language: 'en', content_revision: 91, syllabus: [], structure: { pages: [] }, capabilities: { can_manage_course: true }, feature_flags: {} };
                const dirty = (value) => window.dirtyReports.push(value);
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <BrowserRouter>
                            <Routes>
                                <Route path="/network/assessments" element={<AssessmentsModule course={course} courseRevision={91} onRevision={() => undefined} quizzesEnabled assignmentsEnabled onDirtyChange={dirty} />} />
                                <Route path="/network/certificates" element={<CertificatesModule course={course} courseRevision={91} onRevision={() => undefined} canSelectForCourse onDirtyChange={dirty} />} />
                                <Route path="/network/completion" element={<CompletionModule course={course} courseRevision={91} onRevision={() => undefined} />} />
                                <Route path="/network/learning-design" element={<LearningDesignModule course={course} courseRevision={91} onRevision={() => undefined} />} />
                            </Routes>
                        </BrowserRouter>
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'draft-owners-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'draft-owner-api',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /^api$/, namespace: 'fixture' }, () => ({
                        contents: `
                            const assessments = {
                                1: location.search.includes('items') ? ${JSON.stringify(itemsAssessment)} : ${JSON.stringify(assessment(1, 'Quiz one'))},
                                2: ${JSON.stringify(assessment(2, 'Quiz two'))},
                            };
                            const templates = [${JSON.stringify(template(5, 'Certificate A'))}, ${JSON.stringify(template(6, 'Certificate B'))}];
                            const copy = (value) => structuredClone(value);
                            const row = ({ items, settings, ...summary }) => summary;
                            window.calls = [];
                            window.dirtyReports = [];
                            window.searchTerms = [];
                            window.holdSearches = false;
                            export const getAssessments = async () => { if (location.search.includes('listfail') && !window.listFailedOnce) { window.listFailedOnce = true; throw Error('Assessments offline'); } return { assessments: Object.values(assessments).map(row), accepts_files: !location.search.includes('noscanner') }; };
                            export const getAssessmentPlacements = async () => ({ placements: [] });
                            export const getAssessment = async (courseId, id) => {
                                if (window.detailFailNow) throw Error('Assessment offline');
                                return copy(assessments[id]);
                            };
                            export const createAssessment = async (courseId, input) => {
                                window.calls.push(['create', input.assessment_type]);
                                const created = { ...copy(assessments[1]), id: 3, title: 'New quiz', draft_revision: 1 };
                                assessments[3] = created;
                                return copy(created);
                            };
                            export const updateAssessment = (courseId, id, input) => {
                                window.calls.push(['update', id]);
                                const saved = { ...assessments[id], title: input.title, draft_revision: assessments[id].draft_revision + 1 };
                                assessments[id] = saved;
                                if (!window.holdUpdates) return Promise.resolve(copy(saved));
                                return new Promise((resolve) => { window.releaseUpdate = () => resolve(copy(saved)); });
                            };
                            export const deleteAssessment = async () => ({ content_revision: 92 });
                            export const createAssessmentPlacement = async () => ({ content_revision: 92 });
                            export const deleteAssessmentPlacement = async () => ({ content_revision: 92 });
                            export const updateAssessmentPlacement = async () => ({ content_revision: 92 });
                            const awardRows = [
                                { id: 1, award_uuid: 'award-old', recipient_name_snapshot: 'Alex Morgan', credential_mode: 'completion', issued_at: '2026-01-05 10:00:00', expires_at: '2026-12-01 10:00:00', public_code: 'OLDCODE12345678', status: 'expired', replaces_award_uuid: null },
                                { id: 2, award_uuid: 'award-new', recipient_name_snapshot: 'Alex Morgan', credential_mode: 'completion', issued_at: '2026-12-02 10:00:00', expires_at: '2027-12-02 10:00:00', public_code: 'NEWCODE12345678', status: 'issued', replaces_award_uuid: 'award-old' },
                            ];
                            export const getCertificateTemplates = async () => { if (location.search.includes('templatesfail') && !window.templatesFailedOnce) { window.templatesFailedOnce = true; throw Error('Templates offline'); } return { templates: copy(templates), starter: copy(${JSON.stringify(starter)}) }; };
                            export const getCertificateAwards = async () => { if (location.search.includes('awardsfail') && !window.awardsFailedOnce) { window.awardsFailedOnce = true; throw Error('Awards offline'); } return { awards: new URLSearchParams(location.search).has('awards') ? structuredClone(awardRows) : [], total: 0 }; };
                            export const getLearningProfile = async () => {
                                if (window.profileFailNow) throw Error('Profile offline');
                                if (location.search.includes('profilefail') && !window.profileFailedOnce) {
                                    window.profileFailedOnce = true;
                                    throw Error('Profile offline');
                                }
                                if (location.search.includes('noprofile')) return null;
                                return { course_id: 101, certificate_template_id: 5, credential_mode: location.search.includes('awardsfail') || location.search.includes('issue') ? 'completion' : 'none' };
                            };
                            export const updateLearningProfile = async () => ({ content_revision: 92 });
                            export const createCertificateTemplate = async () => copy(templates[0]);
                            export const reviseCertificateTemplate = (courseId, id, input) => {
                                window.calls.push(['revise', id]);
                                const saved = { ...copy(templates[0]), title: input.title };
                                if (!window.holdUpdates) return Promise.resolve(saved);
                                return new Promise((resolve) => { window.releaseUpdate = () => resolve(saved); });
                            };
                            export const publishCertificateTemplate = async () => copy(templates[0]);
                            export const getLearningParticipants = async (courseId, params) => {
                                if (window.pickerFailNow) throw Error('Search offline');
                                const term = String(params.query || '').toLowerCase();
                                const people = [{ user_id: 42, display_name: 'Alex Morgan', email: 'alex@example.test' }, { user_id: 43, display_name: 'Sam Lee', email: 'sam@example.test' }, { user_id: 44, display_name: 'Sam Ames', email: 'ames@example.test' }];
                                window.searchTerms.push(params.query);
                                if (location.search.includes('hidden')) return { items: [{ participant_key: 'a1b2c3d4', display_name: 'Participant A1B2', enrollment_status: 'active' }], next_cursor: null, has_more: false };
                                if (window.holdSearches) await new Promise((resolve) => { window.releaseSearches = resolve; });
                                return { items: people.filter((person) => person.display_name.toLowerCase().includes(term)), next_cursor: null, has_more: false };
                            };
                            export const issueCertificate = async (courseId, input) => {
                                window.calls.push(['issue', input.user_id]);
                                return {};
                            };
                            export const getCompletionRules = async () => ({ rule_set: null, starter: { version: 1, operator: 'all', rules: [{ type: 'overall_points', minimum_percent: 50 }] }, validation: [] });
                            export const saveCompletionRules = async () => ({ id: 1, revision_number: 1, state: 'draft', rules: { version: 1, operator: 'all', rules: [] }, content_revision: 92 });
                            export const previewCompletionRules = async (courseId, payload) => {
                                window.calls.push(['preview', payload.user_id]);
                                return { valid: true };
                            };
                            export const renderCertificate = async () => ({ html: '<!doctype html><html><body><h1>Certificate of completion</h1><p>Alex Morgan</p></body></html>', filename: 'certificate-alex-morgan.html' });
                            export const revokeCertificate = async () => ({});
                            export const uploadMedia = async () => ({});
                        `,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    // The layout needs the app's own utilities, so the stylesheet is compiled from the words of the
    // source files in the bundle, as Tailwind scans its sources.
    const words = new Set();
    for (const file of Object.keys(bundle.metafile.inputs)) {
        const relative = path.relative(root, path.resolve(file));
        if (!relative.startsWith(`src${path.sep}`)) continue;
        for (const word of (await readFile(path.resolve(file), 'utf8')).split(/[\s"'`{}<>;,=]+/)) {
            words.add(word);
        }
    }
    const compiler = await compile(await readFile(path.join(root, 'src/index.css'), 'utf8'), {
        base: path.join(root, 'src'),
        onDependency() {},
    });
    stylesheet = compiler.build([...words]);
    server = createServer(async (request, response) => {
        const { pathname } = new URL(request.url, 'http://localhost');
        if (pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html><head><style>${stylesheet}</style></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function open(route, inputValue) {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(origin + route);
    await page.waitForFunction(
        (expected) =>
            [...document.querySelectorAll('input')].some((node) => node.value === expected),
        inputValue,
    );
    const question = page.getByRole('alertdialog');
    const keep = () => question.getByRole('button', { name: 'Keep editing', exact: true }).click();
    const discard = () =>
        question.getByRole('button', { name: 'Discard unsaved changes', exact: true }).click();
    const reports = () => page.evaluate(() => window.dirtyReports);
    const calls = () => page.evaluate(() => window.calls);
    return { page, errors, question, keep, discard, reports, calls };
}

// Typed by the keyboard, as a member types, so the edit is the member's own action.
async function typeAtEnd(page, input, text) {
    await input.click();
    await page.keyboard.press('End');
    await page.keyboard.type(text);
}

test('a list of file types keeps its commas while it is typed and is split when it is left', async () => {
    const { page, errors } = await open('/network/assessments?items', 'Quiz one');
    try {
        const extensions = page.getByLabel('Extensions', { exact: true });
        await extensions.click();
        await page.keyboard.press('End');
        await page.keyboard.type(', jpg, png');
        assert.equal(await extensions.inputValue(), 'pdf, jpg, png');
        await page.getByLabel('Title', { exact: true }).click();
        assert.equal(await extensions.inputValue(), 'pdf, jpg, png');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an emptied points field stays empty while it is edited and takes its default when it is left', async () => {
    const { page, errors } = await open('/network/assessments?items', 'Quiz one');
    try {
        const points = page.getByLabel('Points', { exact: true }).first();
        await points.fill('');
        assert.equal(await points.inputValue(), '');
        await page.getByLabel('Title', { exact: true }).click();
        assert.equal(await points.inputValue(), '1');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('changing a rubric maximum moves only the level that held the maximum', async () => {
    const { page, errors } = await open('/network/assessments?items', 'Quiz one');
    try {
        await page.getByLabel('Maximum', { exact: true }).fill('20');
        await page.getByLabel('Title', { exact: true }).click();
        const levels = await page
            .getByLabel('Level points')
            .evaluateAll((nodes) => nodes.map((node) => node.value));
        assert.deepEqual(levels, ['0', '50', '20']);
        assert.equal(await page.getByText('worth more than the maximum').count(), 1);
        const saveButton = page.getByRole('button', { name: 'Save assessment', exact: true });
        assert.equal(await saveButton.isDisabled(), true);
        await page.getByLabel('Level points').nth(1).fill('10');
        assert.equal(await page.getByText('worth more than the maximum').count(), 0);
        assert.equal(await saveButton.isDisabled(), false);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the chosen option of the settings selects is shown in full', async () => {
    const { page, errors } = await open('/network/assessments', 'Quiz one');
    try {
        // In the workspace the editor sits in a middle column beside the course navigation, which is
        // about 680px wide here.
        await page.evaluate(() => {
            document.getElementById('root').style.width = '680px';
        });
        await page.evaluate(
            () =>
                new Promise((resolve) =>
                    requestAnimationFrame(() => requestAnimationFrame(resolve)),
                ),
        );
        for (const label of [/^Evaluation/, /^Feedback/]) {
            const select = page.getByLabel(label).first();
            const fit = await select.evaluate((element) => {
                const style = getComputedStyle(element);
                const context = document.createElement('canvas').getContext('2d');
                context.font = style.font;
                const chosen = element.options[element.selectedIndex].text;
                const room =
                    element.clientWidth -
                    parseFloat(style.paddingLeft) -
                    parseFloat(style.paddingRight) -
                    28;
                return {
                    chosen,
                    needed: Math.ceil(context.measureText(chosen).width),
                    room: Math.floor(room),
                };
            });
            assert.ok(
                fit.needed <= fit.room,
                `${fit.chosen} needs ${fit.needed}px and has ${fit.room}px`,
            );
        }
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an assessment list that failed says so and offers Try again, never Create an assessment to begin', async () => {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(`${origin}/network/assessments?listfail`);
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(
            await page.getByText('Create an assessment to begin.', { exact: true }).count(),
            0,
        );
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page
            .getByRole('button', { name: /Quiz one/ })
            .first()
            .waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('certificate templates and awards that failed to load say so and offer Try again, never looking empty', async () => {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(`${origin}/network/certificates?templatesfail&awardsfail`);
        await page.getByRole('button', { name: 'Try again', exact: true }).first().waitFor();
        assert.equal(await page.getByRole('button', { name: 'Try again', exact: true }).count(), 2);
        assert.equal(await page.getByText('No certificates issued', { exact: true }).count(), 0);
        await page.getByRole('button', { name: 'Try again', exact: true }).first().click();
        await page
            .getByRole('button', { name: /Certificate A/ })
            .first()
            .waitFor();
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.getByText('No certificates issued', { exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a quiz with unsaved edits reports them, and choosing another quiz asks first', async () => {
    const { page, errors, question, keep, discard, reports } = await open(
        '/network/assessments',
        'Quiz one',
    );
    try {
        const title = page.getByLabel('Title', { exact: true });
        await typeAtEnd(page, title, ', edited');
        await page.waitForFunction(() => window.dirtyReports.at(-1) === true);

        await page.getByRole('button', { name: /Quiz two/ }).click();
        await question.waitFor();
        assert.match(await question.textContent(), /Discard unsaved assessment changes\?/);
        await keep();
        await question.waitFor({ state: 'hidden' });
        assert.equal(await title.inputValue(), 'Quiz one, edited');

        await page.getByRole('button', { name: /Quiz two/ }).click();
        await discard();
        await page.waitForFunction(() =>
            [...document.querySelectorAll('input')].some((node) => node.value === 'Quiz two'),
        );
        await page.waitForFunction(() => window.dirtyReports.at(-1) === false);
        assert.deepEqual(errors, []);
        assert.equal((await reports()).at(-1), false);
    } finally {
        await page.close();
    }
});

test('the preview opens the quiz as it is saved, and saves unsaved edits first', async () => {
    const { page, errors, calls } = await open('/network/assessments', 'Quiz one');
    try {
        await page.getByRole('button', { name: 'Preview as a learner', exact: true }).waitFor();
        await typeAtEnd(page, page.getByLabel('Title', { exact: true }), ', edited');
        await page.getByRole('button', { name: 'Save and preview', exact: true }).click();
        await page.waitForFunction(() => location.pathname.endsWith('/preview'));
        assert.match(page.url(), /\/courses\/101\/manage\/assessments\/1\/preview$/);
        assert.deepEqual(await calls(), [['update', 1]]);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the address can name the quiz to open', async () => {
    const { page, errors } = await open('/network/assessments?assessment=2', 'Quiz two');
    try {
        assert.equal(await page.getByLabel('Title', { exact: true }).inputValue(), 'Quiz two');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a file question says that the site cannot take files where it has no scanner', async () => {
    const notice = 'This site cannot take files yet';
    const without = await open('/network/assessments?items=1&noscanner=1', 'Quiz one');
    const withScanner = await open('/network/assessments?items=1', 'Quiz one');
    try {
        await without.page.getByText(notice).waitFor();
        assert.equal(await withScanner.page.getByText(notice).count(), 0);
    } finally {
        await without.page.close();
        await withScanner.page.close();
    }
});

test('creating a quiz asks before it replaces an unsaved draft', async () => {
    const { page, errors, question, keep, discard, calls } = await open(
        '/network/assessments',
        'Quiz one',
    );
    try {
        await typeAtEnd(page, page.getByLabel('Title', { exact: true }), ', edited');
        await page.getByRole('button', { name: 'Quiz', exact: true }).click();
        await question.waitFor();
        await keep();
        await question.waitFor({ state: 'hidden' });
        assert.deepEqual(await calls(), []);

        await page.getByRole('button', { name: 'Quiz', exact: true }).click();
        await discard();
        await page.waitForFunction(() => window.calls.some(([name]) => name === 'create'));
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a saved quiz is no longer unsaved, so choosing another one asks nothing', async () => {
    const { page, errors, question, calls, reports } = await open(
        '/network/assessments',
        'Quiz one',
    );
    try {
        await typeAtEnd(page, page.getByLabel('Title', { exact: true }), ', edited');
        await page.getByRole('button', { name: 'Save assessment' }).click();
        await page.waitForFunction(() => window.calls.some(([name]) => name === 'update'));
        await page.waitForFunction(() => window.dirtyReports.at(-1) === false);

        await page.getByRole('button', { name: /Quiz two/ }).click();
        await page.waitForFunction(() =>
            [...document.querySelectorAll('input')].some((node) => node.value === 'Quiz two'),
        );
        assert.equal(await question.count(), 0);
        assert.equal((await reports()).at(-1), false);
        assert.deepEqual(errors, []);
        assert.equal((await calls()).length, 1);
    } finally {
        await page.close();
    }
});

test('the certificate preview names the course and its credential, not sample values', async () => {
    const { page, errors } = await open('/network/certificates', 'Certificate A');
    try {
        const preview = page.frameLocator('iframe[title="Certificate template preview"]');
        await preview.getByText('First course', { exact: true }).waitFor();
        const text = await preview.locator('body').innerText();
        assert.doesNotMatch(text, /Interfaith Leadership|Completion/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a participant search waits for a pause in typing, so one name makes one request', async () => {
    const { page, errors } = await open('/network/certificates?issue', 'Certificate A');
    try {
        await page
            .getByLabel('Recipient', { exact: true })
            .pressSequentially('Sam Lee', { delay: 40 });
        await page.getByRole('button', { name: /Sam Lee/ }).waitFor();
        assert.deepEqual(await page.evaluate(() => window.searchTerms), ['Sam Lee']);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a participant search keeps its last matches on screen while the next ones load', async () => {
    const { page, errors } = await open('/network/certificates?issue', 'Certificate A');
    try {
        const recipient = page.getByLabel('Recipient', { exact: true });
        await recipient.pressSequentially('Sam');
        await page.getByRole('button', { name: /Sam Ames/ }).waitFor();
        await page.evaluate(() => {
            window.holdSearches = true;
        });
        await recipient.press('End');
        await recipient.pressSequentially(' L');
        await page.waitForFunction(() => window.searchTerms.length === 2);
        assert.equal(await page.getByRole('button', { name: /Sam Ames/ }).count(), 1);
        assert.equal(await page.getByRole('button', { name: /Sam Lee/ }).count(), 1);
        await page.evaluate(() => {
            window.holdSearches = false;
            window.releaseSearches();
        });
        await page.getByRole('button', { name: /Sam Ames/ }).waitFor({ state: 'detached' });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a participant search with no matches yet says that it is searching', async () => {
    const { page, errors } = await open('/network/certificates?issue', 'Certificate A');
    try {
        await page.evaluate(() => {
            window.holdSearches = true;
        });
        await page.getByLabel('Recipient', { exact: true }).pressSequentially('Sam');
        await page.getByText('Searching…', { exact: true }).waitFor();
        await page.waitForFunction(() => typeof window.releaseSearches === 'function');
        await page.evaluate(() => {
            window.holdSearches = false;
            window.releaseSearches();
        });
        await page.getByRole('button', { name: /Sam Lee/ }).waitFor();
        assert.equal(await page.getByText('Searching…', { exact: true }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('participants whose names are hidden from the viewer are said to be hidden, not unmatched', async () => {
    const { page, errors } = await open('/network/certificates?issue&hidden', 'Certificate A');
    try {
        await page.getByLabel('Recipient', { exact: true }).pressSequentially('Sam');
        await page
            .getByText(
                'Names are hidden from you for these participants, so none can be chosen here.',
                { exact: true },
            )
            .waitFor();
        assert.equal(await page.getByText('No participant matches.', { exact: true }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a course without learning profiles says so in plain words, with no developer jargon', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(`${origin}/network/learning-design?noprofile`);
        await page
            .getByText('Learning profiles are not available for this course yet.', { exact: true })
            .waitFor();
        assert.doesNotMatch(await page.locator('body').innerText(), /migration|canary|backfill/i);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a learning profile that failed to load offers Try again instead of saying it is not set up', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(`${origin}/network/learning-design?profilefail`);
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(
            await page
                .getByText('Learning profiles are not available for this course yet.', {
                    exact: true,
                })
                .count(),
            0,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an expired certificate shows its expiry, and a replacement says that it replaces another', async () => {
    const { page, errors } = await open('/network/certificates?issue&awards', 'Certificate A');
    try {
        await page.getByText('Replaces an earlier certificate.', { exact: true }).waitFor();
        assert.equal(await page.getByText('expired', { exact: true }).count(), 1);
        assert.equal(await page.getByText(/^Expires on /).count(), 2);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a learning design reload that fails keeps the editor and the choice made in it', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(`${origin}/network/learning-design`);
        await page.locator('input[type="radio"]').first().waitFor();
        const index = await page.evaluate(() =>
            [...document.querySelectorAll('input[type="radio"]')].findIndex(
                (input) => !input.checked,
            ),
        );
        const choice = page.locator('input[type="radio"]').nth(index);
        await choice.check();
        await page.evaluate(() => {
            window.profileFailNow = true;
            return window.queryClient.invalidateQueries({
                queryKey: ['lms-learning-profile', 101],
            });
        });
        await page.waitForFunction(() =>
            window.queryClient
                .getQueryCache()
                .findAll({ queryKey: ['lms-learning-profile', 101] })
                .some((query) => query.state.status === 'error'),
        );
        assert.equal(await choice.isChecked(), true);
        assert.equal(await page.getByText('could not be loaded', { exact: false }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an assessment that fails to reload keeps the editor and the title typed into it', async () => {
    const { page, errors } = await open('/network/assessments', 'Quiz one');
    try {
        const title = page.getByLabel('Title', { exact: true }).first();
        await title.fill('Quiz one, revised');
        await page.evaluate(() => {
            window.detailFailNow = true;
            return window.queryClient.invalidateQueries({ queryKey: ['lms-assessment', 101] });
        });
        await page.waitForFunction(() =>
            window.queryClient
                .getQueryCache()
                .findAll({ queryKey: ['lms-assessment', 101] })
                .some((query) => query.state.status === 'error'),
        );
        assert.equal(await title.inputValue(), 'Quiz one, revised');
        assert.equal(
            await page.getByText('The assessment could not be loaded', { exact: false }).count(),
            0,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a participant search that fails to reload keeps the names already found', async () => {
    const { page, errors } = await open('/network/certificates?issue', 'Certificate A');
    try {
        await page
            .getByLabel('Recipient', { exact: true })
            .pressSequentially('Sam Lee', { delay: 40 });
        await page.getByRole('button', { name: /Sam Lee/ }).waitFor();
        await page.evaluate(() => {
            window.pickerFailNow = true;
            return window.queryClient.invalidateQueries({ queryKey: ['lms-participant-picker'] });
        });
        await page.waitForFunction(() =>
            window.queryClient
                .getQueryCache()
                .findAll({ queryKey: ['lms-participant-picker'] })
                .some((query) => query.state.status === 'error'),
        );
        assert.equal(await page.getByRole('button', { name: /Sam Lee/ }).count(), 1);
        assert.equal(await page.getByText('could not be searched', { exact: false }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an issued certificate and the full-size preview open in the page, never in a new window', async () => {
    const { page, errors } = await open('/network/certificates?awards', 'Certificate A');
    try {
        await page.evaluate(() => {
            window.openedWindows = [];
            window.open = (url) => {
                window.openedWindows.push(String(url));
                return null;
            };
        });
        await page.getByRole('button', { name: 'Open certificate' }).first().click();
        const viewer = page.getByRole('dialog');
        const award = page.frameLocator('iframe[title="Certificate for Alex Morgan"]');
        await award.getByText('Certificate of completion', { exact: true }).waitFor();
        await viewer.getByRole('button', { name: 'Close', exact: true }).click();
        await viewer.waitFor({ state: 'detached' });

        await page.getByRole('button', { name: 'Open full size', exact: true }).click();
        const preview = page.frameLocator('iframe[title="Certificate preview"]');
        await preview.getByText('First course', { exact: true }).waitFor();
        assert.deepEqual(await page.evaluate(() => window.openedWindows), []);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the expiry and replacement notes are as dark as the issue dates beside them', async () => {
    const { page, errors } = await open('/network/certificates?awards', 'Certificate A');
    try {
        const colours = await page.evaluate(() => {
            const dateCell = document.querySelector('td.text-gray-500');
            const grey = getComputedStyle(dateCell).color;
            const notes = [...document.querySelectorAll('span')]
                .filter((node) =>
                    /^Expires|^Replaces an earlier certificate/.test(node.textContent || ''),
                )
                .map((node) => getComputedStyle(node).color);
            return { grey, notes };
        });
        assert.equal(colours.notes.length, 3);
        assert.deepEqual(colours.notes, Array(3).fill(colours.grey));
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a certificate is issued to a participant chosen by name, not by a typed number', async () => {
    const { page, errors } = await open('/network/certificates?issue', 'Certificate A');
    try {
        await page.getByLabel('Recipient', { exact: true }).fill('Alex');
        await page.getByRole('button', { name: /Alex Morgan/ }).click();
        const issue = page.getByRole('button', { name: 'Issue', exact: true });
        assert.equal(await issue.isDisabled(), false);
        await issue.click();
        await page.waitForFunction(() => window.calls.some((call) => call[0] === 'issue'));
        assert.deepEqual(
            await page.evaluate(() => window.calls.filter((call) => call[0] === 'issue')),
            [['issue', 42]],
        );
        assert.equal(await page.getByPlaceholder('Participant user ID').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the completion preview checks a participant chosen by name, not by a typed number', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(`${origin}/network/completion`);
        await page.getByLabel('Participant to check', { exact: true }).fill('Sam');
        await page.getByRole('button', { name: /Sam Lee/ }).click();
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        await page.waitForFunction(() => window.calls.some((call) => call[0] === 'preview'));
        assert.deepEqual(
            await page.evaluate(() => window.calls.filter((call) => call[0] === 'preview')),
            [['preview', 43]],
        );
        assert.equal(await page.getByPlaceholder('Participant user ID').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Publish template waits until the changes to a template are saved', async () => {
    const { page, errors } = await open('/network/certificates', 'Certificate A');
    try {
        const publish = page.getByRole('button', { name: 'Publish template', exact: true });
        assert.equal(await publish.isDisabled(), false);
        await typeAtEnd(page, page.getByLabel('Template title', { exact: true }), ' edited');
        await page.waitForFunction(() => window.dirtyReports.at(-1) === true);
        assert.equal(await publish.isDisabled(), true);
        await page.getByRole('button', { name: 'Save as new revision', exact: true }).click();
        await page.waitForFunction(() => window.dirtyReports.at(-1) === false);
        assert.equal(await publish.isDisabled(), false);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a certificate template with unsaved edits asks before another is chosen', async () => {
    const { page, errors, question, keep, discard, reports } = await open(
        '/network/certificates',
        'Certificate A',
    );
    try {
        const title = page.getByLabel('Template title', { exact: true });
        await typeAtEnd(page, title, ' edited');
        await page.waitForFunction(() => window.dirtyReports.at(-1) === true);

        await page.getByRole('button', { name: /Certificate B/ }).click();
        await question.waitFor();
        assert.match(await question.textContent(), /Discard unsaved template changes\?/);
        await keep();
        await question.waitFor({ state: 'hidden' });
        assert.equal(await title.inputValue(), 'Certificate A edited');

        await page.getByRole('button', { name: /Certificate B/ }).click();
        await discard();
        await page.waitForFunction(() =>
            [...document.querySelectorAll('input')].some((node) => node.value === 'Certificate B'),
        );
        assert.equal((await reports()).at(-1), false);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a new certificate template asks before it replaces an unsaved draft', async () => {
    const { page, errors, question, keep, discard } = await open(
        '/network/certificates',
        'Certificate A',
    );
    try {
        await typeAtEnd(page, page.getByLabel('Template title', { exact: true }), ' edited');
        await page.getByRole('button', { name: 'New template', exact: true }).click();
        await question.waitFor();
        await keep();
        await question.waitFor({ state: 'hidden' });

        await page.getByRole('button', { name: 'New template', exact: true }).click();
        await discard();
        await page.waitForFunction(() =>
            [...document.querySelectorAll('input')].some(
                (node) => node.value === 'New certificate',
            ),
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('text typed while a quiz save is being answered stays unsaved', async () => {
    const { page, errors, reports } = await open('/network/assessments', 'Quiz one');
    try {
        await page.evaluate(() => {
            window.holdUpdates = true;
        });
        const title = page.getByLabel('Title', { exact: true });
        await typeAtEnd(page, title, ', edited');
        await page.getByRole('button', { name: 'Save assessment' }).click();
        await page.waitForFunction(() => window.calls.some(([name]) => name === 'update'));
        await typeAtEnd(page, title, ' again');
        await page.evaluate(() => window.releaseUpdate());
        await page.waitForFunction(() => window.calls.length > 0);
        await new Promise((resolve) => setTimeout(resolve, 300));

        assert.equal(await title.inputValue(), 'Quiz one, edited again');
        assert.equal(
            (await reports()).at(-1),
            true,
            'the text typed during the save is still unsaved',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('text typed while a certificate template save is being answered stays unsaved', async () => {
    const { page, errors, reports, calls } = await open('/network/certificates', 'Certificate A');
    try {
        await page.evaluate(() => {
            window.holdUpdates = true;
        });
        const title = page.getByLabel('Template title', { exact: true });
        await typeAtEnd(page, title, ' edited');
        await page.getByRole('button', { name: 'Save as new revision' }).click();
        await page.waitForFunction(() => window.calls.some(([name]) => name === 'revise'));
        await typeAtEnd(page, title, ' again');
        await page.evaluate(() => window.releaseUpdate());
        await new Promise((resolve) => setTimeout(resolve, 300));

        assert.equal(await title.inputValue(), 'Certificate A edited again');
        assert.equal(
            (await reports()).at(-1),
            true,
            'the text typed during the save is still unsaved',
        );
        assert.deepEqual(errors, []);
        assert.equal((await calls()).length, 1);
    } finally {
        await page.close();
    }
});
