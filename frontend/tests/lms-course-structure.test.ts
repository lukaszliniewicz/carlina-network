/**
 * The course-structure client in `src/api/lms/structure.ts`, against a stub that
 * checks the exact paths, methods and JSON keys the structure routes accept
 * (`IARF_LMS_Structure_Controller`). Invented data; no browser.
 */
import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';

type SentRequest = {
    url?: string;
    method?: string;
    data?: unknown;
    params?: unknown;
    headers?: { get(name: string): unknown };
};

const sent: SentRequest[] = [];
let respond: () => unknown = () => ({});

before(async () => {
    (globalThis as { window?: unknown }).window = {
        IARF_Settings: { root: 'https://network.test/wp-json/', nonce: 'nonce', user_id: 8 },
    };
    const { default: client } = await import('../src/api/client.ts');
    client.defaults.adapter = ((config: SentRequest) => {
        sent.push(config);
        const data = respond();
        return Promise.resolve({
            data,
            status: 200,
            statusText: 'OK',
            headers: {},
            config,
        });
    }) as never;
});

after(() => {
    delete (globalThis as { window?: unknown }).window;
});

beforeEach(() => {
    sent.length = 0;
    respond = () => ({});
});

const body = (request: SentRequest): Record<string, unknown> =>
    typeof request.data === 'string'
        ? JSON.parse(request.data)
        : ((request.data ?? {}) as Record<string, unknown>);

test('getCourseStructure reads the working structure of one course', async () => {
    const { getCourseStructure } = await import('../src/api/lms/structure.ts');
    respond = () => ({
        course_id: 42,
        content_revision: 5,
        structure: {
            sections: [
                {
                    id: 7,
                    title: 'Module 1',
                    description: 'Foundations',
                    unit_ids: [11, 12],
                    split: false,
                },
            ],
            no_meeting: [12],
            empty_sections: [{ id: 8, title: 'Module 2', description: 'Going deeper' }],
        },
    });
    const read = await getCourseStructure(42);
    assert.equal(sent.length, 1);
    assert.equal(sent[0].method, 'get');
    assert.equal(sent[0].url, 'iarf-lms/v1/courses/42/structure');
    assert.deepEqual(read, {
        course_id: 42,
        content_revision: 5,
        structure: {
            sections: [
                {
                    id: 7,
                    title: 'Module 1',
                    description: 'Foundations',
                    unit_ids: [11, 12],
                    split: false,
                },
            ],
            no_meeting: [12],
            empty_sections: [{ id: 8, title: 'Module 2', description: 'Going deeper' }],
        },
    });
});

test('saveCourseStructure sends the complete section list to the structure route, exactly as given', async () => {
    const { saveCourseStructure } = await import('../src/api/lms/structure.ts');
    respond = () => ({
        structure: { sections: [], no_meeting: [], empty_sections: [] },
        content_revision: 6,
        checks: [{ code: 'section_split', section_id: 7 }],
        dry_run: false,
    });
    const saved = await saveCourseStructure(42, {
        sections: [
            { id: 7, title: 'Module 1', description: 'Foundations', unit_ids: [11, 12] },
            { title: 'Module 2', description: '', unit_ids: [13] },
        ],
        no_meeting: [13],
        expected_revision: 5,
    });
    assert.equal(sent.length, 1);
    assert.equal(sent[0].method, 'put');
    assert.equal(sent[0].url, 'iarf-lms/v1/courses/42/structure');
    const payload = body(sent[0]);
    assert.deepEqual(Object.keys(payload).sort(), ['expected_revision', 'no_meeting', 'sections']);
    assert.deepEqual(payload, {
        sections: [
            { id: 7, title: 'Module 1', description: 'Foundations', unit_ids: [11, 12] },
            { title: 'Module 2', description: '', unit_ids: [13] },
        ],
        no_meeting: [13],
        expected_revision: 5,
    });
    assert.deepEqual(saved.checks, [{ code: 'section_split', section_id: 7 }]);
    assert.equal(saved.content_revision, 6);
    assert.equal(saved.dry_run, false);
});

test('a dry run of the structure save carries its guards in the body, not the query string', async () => {
    const { saveCourseStructure } = await import('../src/api/lms/structure.ts');
    await saveCourseStructure('42', {
        sections: [],
        expected_revision: 5,
        dry_run: true,
        supersede_candidate: true,
    });
    assert.equal(sent[0].method, 'put');
    assert.equal(sent[0].url, 'iarf-lms/v1/courses/42/structure');
    // The client adds only its REST locale flag; the guards belong to the body.
    assert.deepEqual(sent[0].params, { _locale: 'user' });
    assert.deepEqual(body(sent[0]), {
        sections: [],
        expected_revision: 5,
        dry_run: true,
        supersede_candidate: true,
    });
});

test('a course id is encoded for the path', async () => {
    const { getCourseStructure } = await import('../src/api/lms/structure.ts');
    await getCourseStructure('a/b');
    assert.equal(sent[0].url, 'iarf-lms/v1/courses/a%2Fb/structure');
});
