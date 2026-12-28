import type { Page, Route } from '@playwright/test';

/**
 * A stand-in for the Network's review provider (iarf/v1/translation-review), in the shapes
 * its routes answer (contract v1; inc/localization/class-translation-review-provider.php).
 * Each spec starts from these items and may replace any answer. Every request is recorded,
 * bodies included, so a spec can check exactly what the screens sent.
 */

const BASE = '/wp-json/iarf/v1/translation-review';
const HASH = 'a'.repeat(64);
const FP = (n: number) => String(n).repeat(16).slice(0, 16);

const ana = { id: 5, name: 'Ana Kowalska' };
const me = { id: 7, name: 'Ana Example' };
const reader = { id: 9, name: 'Piotr Nowak' };

const can = (allowed: Partial<Record<string, boolean>>) => ({
    view: true,
    take: false,
    save: false,
    confirm: false,
    submit: false,
    publish: false,
    publish_model: false,
    check: false,
    accept: false,
    return: false,
    restore: false,
    withdraw: false,
    discard: false,
    suggest: false,
    ...allowed,
});

const live = {
    mode: 'model',
    version: 31,
    published_at: '2026-12-02T09:00:00Z',
    published_by: null,
    worker: 'translator',
    reviewed_by: null,
    reviewed_at: null,
    reviewed_via: null,
};

const flags = (more: Record<string, boolean> = {}) => ({
    source_changed: false,
    has_draft: false,
    submitted: false,
    ...more,
});

const row = (ref: string, more: Record<string, unknown>) => ({
    ref,
    kind: ref.split('.')[0],
    title: null,
    source_title: '',
    state: 'to_review',
    flags: flags(),
    suggestion_count: 0,
    revision: 3,
    live,
    machine_checked: null,
    urls: { source: null, translation: null },
    within: [],
    opens: 'editor',
    open_url: null,
    updated_at: '2026-12-02T09:00:00Z',
    ...more,
});

const titlePassage = (
    liveText: string,
    working: string | null = null,
    source = 'A meeting in Warsaw',
) => ({
    key: 'title',
    label: 'Title',
    context: null,
    format: 'plain',
    line_breaks: 0,
    source,
    working,
    live: liveText,
    fingerprint: FP(1),
    source_changed: false,
});

const bodyPassage = (liveText: string, working: string | null = null) => ({
    key: 'body',
    label: 'Text',
    context: null,
    format: 'html',
    line_breaks: null,
    source: '<p>We met in <strong>Warsaw</strong> to talk about freedom of belief.</p>',
    working,
    live: liveText,
    fingerprint: FP(2),
    source_changed: false,
});

const suggestion = (id: number, key: string, text: string, more: Record<string, unknown> = {}) => ({
    id,
    language: 'pl',
    ref: 'activity.12',
    kind: 'activity',
    key,
    fingerprint: key === 'title' ? FP(1) : FP(2),
    text,
    note: 'The usual word is spotkanie.',
    state: 'open',
    by: reader,
    by_via: 'person',
    at: '2026-12-03T12:00:00Z',
    decided_by: null,
    decided_via: null,
    decided_at: null,
    decided_note: null,
    base_text: 'Zebranie w Warszawie',
    ...more,
});

const item = (base: Record<string, unknown>, more: Record<string, unknown>) => ({
    ...base,
    language: 'pl',
    dir: 'ltr',
    source_language: 'en',
    source_hash: HASH,
    passages_total: 2,
    written_by: null,
    written_as: 'model',
    handed_in: null,
    returned: null,
    suggestions: [],
    next: null,
    ...more,
});

const ROWS = {
    meeting: row('activity.12', {
        title: 'Zebranie w Warszawie',
        source_title: 'A meeting in Warsaw',
        suggestion_count: 1,
        urls: {
            source: 'https://example.test/network/activity/12',
            translation: 'https://example.test/pl/network/activity/12',
        },
    }),
    handed: row('activity.15', {
        title: 'Dzień otwarty',
        source_title: 'Open day',
        flags: flags({ has_draft: true, submitted: true }),
        live: {
            ...live,
            mode: 'review',
            reviewed_by: ana,
            reviewed_at: '2026-11-20T10:00:00Z',
            reviewed_via: 'person',
        },
        state: 'reviewed',
    }),
    event: row('event.9', { title: 'Modlitwa za pokój', source_title: 'A prayer for peace' }),
    course: row('course.4', {
        title: 'Wolność religijna',
        source_title: 'Religious freedom',
        opens: 'link',
        open_url:
            'https://example.test/network/courses/religious-freedom/manage/translations?language=pl',
    }),
};

export const ITEMS: Record<string, Record<string, unknown>> = {
    // An editor on live model text, with a reader's suggestion on the title.
    'activity.12': item(ROWS.meeting, {
        passages: [
            titlePassage('Zebranie w Warszawie'),
            bodyPassage(
                '<p>Spotkaliśmy się w <strong>Warszawie</strong>, aby rozmawiać o wolności przekonań.</p>',
            ),
        ],
        suggestions: [suggestion(41, 'title', 'Spotkanie w Warszawie')],
        can: can({
            take: true,
            save: true,
            confirm: true,
            submit: true,
            publish: true,
            restore: true,
            suggest: true,
        }),
        next: { ref: 'activity.15', title: 'Dzień otwarty' },
    }),
    // Handed in by someone else: the editor accepts it or sends it back.
    'activity.15': item(ROWS.handed, {
        passages: [
            titlePassage('Dzień otwarty', 'Dzień drzwi otwartych', 'Open day'),
            bodyPassage(
                '<p>Spotkaliśmy się w <strong>Warszawie</strong>, aby rozmawiać o wolności.</p>',
            ),
        ],
        written_by: ana,
        written_as: 'person',
        handed_in: {
            by: ana,
            via: 'person',
            worker: null,
            at: '2026-12-04T08:00:00Z',
            note: 'Please check the title.',
        },
        can: can({
            take: true,
            save: true,
            accept: true,
            return: true,
            restore: true,
            discard: true,
            suggest: true,
        }),
    }),
    'event.9': item(ROWS.event, {
        passages: [titlePassage('Modlitwa za pokój', null, 'A prayer for peace')],
        can: can({ save: true, confirm: true, submit: true, publish: true, suggest: true }),
    }),
    'course.4': item(ROWS.course, {
        passages: [],
        can: can({ save: true, publish: true }),
    }),
};

/** The same items, seen by someone the provider gives other rights. */
export const AS = {
    /** A reviewer: corrections are handed in, not published. */
    reviewer: { can: can({ take: true, save: true, submit: true, suggest: true }) },
    /** Someone else handed it in and this person may not accept it: read only. */
    readOnly: { can: can({ suggest: true }) },
    /** Staff: may withdraw live text and delete a draft. */
    staff: {
        can: can({
            take: true,
            save: true,
            confirm: true,
            submit: true,
            publish: true,
            publish_model: true,
            check: true,
            restore: true,
            withdraw: true,
            discard: true,
            suggest: true,
        }),
    },
};

export const SUMMARY = {
    contract: 1,
    owner: 'network',
    label: 'IARF Network',
    features: ['history', 'suggestions'],
    languages: [
        {
            language: 'pl',
            role: 'editor',
            kinds: [
                {
                    kind: 'activity',
                    label: 'Feed posts',
                    opens: 'editor',
                    total: 9,
                    counts: {
                        missing: 0,
                        to_review: 2,
                        reviewed: 6,
                        source_changed: 0,
                        has_draft: 1,
                        submitted: 1,
                        suggestions: 1,
                    },
                },
                {
                    kind: 'event',
                    label: 'Events',
                    opens: 'editor',
                    total: 3,
                    counts: {
                        missing: 1,
                        to_review: 1,
                        reviewed: 1,
                        source_changed: 0,
                        has_draft: 0,
                        submitted: 0,
                        suggestions: 0,
                    },
                },
                {
                    kind: 'course',
                    label: 'Courses',
                    opens: 'link',
                    total: 1,
                    counts: {
                        missing: 0,
                        to_review: 1,
                        reviewed: 0,
                        source_changed: 0,
                        has_draft: 0,
                        submitted: 0,
                        suggestions: 0,
                    },
                },
            ],
        },
        {
            language: 'de',
            role: 'reviewer',
            kinds: [
                {
                    kind: 'activity',
                    label: 'Feed posts',
                    opens: 'editor',
                    total: 4,
                    counts: {
                        missing: 0,
                        to_review: 0,
                        reviewed: 4,
                        source_changed: 0,
                        has_draft: 0,
                        submitted: 0,
                        suggestions: 0,
                    },
                },
            ],
        },
    ],
};

export const HISTORY = {
    contract: 1,
    versions: [
        {
            id: 31,
            published_at: '2026-12-02T09:00:00Z',
            mode: 'model',
            written_by: null,
            accepted_by: null,
            accepted_via: null,
            published_by: null,
            machine_checked: null,
            source_hash: HASH,
            current: true,
        },
        {
            id: 22,
            published_at: '2026-10-14T09:00:00Z',
            mode: 'review',
            written_by: ana,
            accepted_by: me,
            accepted_via: 'person',
            published_by: me,
            machine_checked: null,
            source_hash: HASH,
            current: false,
        },
    ],
};

export const SUGGESTION_PASSAGES = {
    contract: 1,
    ref: 'activity.12',
    kind: 'activity',
    title: 'Zebranie w Warszawie',
    language: 'pl',
    dir: 'ltr',
    passages: [
        {
            key: 'title',
            label: 'Title',
            context: null,
            format: 'plain',
            line_breaks: null,
            english: 'A meeting in Warsaw',
            text: 'Zebranie w Warszawie',
            fingerprint: FP(1),
            live_fingerprint: FP(3),
        },
        {
            key: 'body',
            label: 'Text',
            context: null,
            format: 'html',
            line_breaks: null,
            english: '<p>We met in <strong>Warsaw</strong> to talk about freedom of belief.</p>',
            text: '<p>Spotkaliśmy się w <strong>Warszawie</strong>, aby rozmawiać o wolności przekonań.</p>',
            fingerprint: FP(2),
            live_fingerprint: FP(4),
        },
    ],
};

export interface Sent {
    method: string;
    path: string;
    search: URLSearchParams;
    body: unknown;
}

type Answer = { status?: number; json: unknown };
type Handler = (sent: Sent) => Answer | undefined;

/**
 * Serves the provider's routes. `override` answers first; anything it leaves (undefined)
 * gets the default. Other REST calls (the sidebar's) get an empty answer.
 */
export async function serveProvider(page: Page, override: Handler = () => undefined) {
    const sent: Sent[] = [];
    const items: Record<string, Record<string, unknown>> = structuredClone(ITEMS);
    await page.route('**/wp-json/**', async (route: Route) => {
        const request = route.request();
        const url = new URL(request.url());
        const path = decodeURIComponent(url.pathname);
        let body: unknown = null;
        try {
            body = request.postDataJSON();
        } catch {
            body = request.postData();
        }
        if (!path.startsWith(BASE)) {
            await route.fulfill({ json: path.includes('/sidebar/') ? [] : { count: 0 } });
            return;
        }
        const one: Sent = {
            method: request.method(),
            path: path.slice(BASE.length),
            search: url.searchParams,
            body,
        };
        sent.push(one);
        const answer = override(one) ?? defaults(one, items);
        await route.fulfill({ status: answer.status ?? 200, json: answer.json });
    });
    return { sent, items, posts: () => sent.filter((each) => each.method === 'POST') };
}

const refusal = (status: number, code: string, data: Record<string, unknown> = {}) => ({
    status,
    json: { code, message: code, data: { status, ...data } },
});

function defaults(sent: Sent, items: Record<string, Record<string, unknown>>): Answer {
    const { method, path, search, body } = sent;
    if (method === 'GET' && path === '/summary') return { json: SUMMARY };
    if (method === 'GET' && path === '/items') {
        const language = search.get('language');
        const filter = search.get('filter');
        const kind = search.get('kind');
        const q = (search.get('search') || '').toLowerCase();
        let rows = Object.values(items)
            .filter(() => language === 'pl')
            .map((each) => row(String(each.ref), each))
            .filter((each) => !kind || each.kind === kind)
            .filter((each) => !q || `${each.title} ${each.source_title}`.toLowerCase().includes(q));
        if (filter === 'to_review') rows = rows.filter((each) => each.state === 'to_review');
        if (filter === 'submitted')
            rows = rows.filter((each) => (each.flags as { submitted: boolean }).submitted);
        // A long list without a filter: 30 rows over two pages.
        const many = !filter && !kind && !q;
        const total = many ? 30 : rows.length;
        const page = Number(search.get('page') || 1);
        if (many && page === 2)
            rows = [row('activity.99', { title: 'Ostatni wpis', source_title: 'The last post' })];
        return {
            json: {
                contract: 1,
                owner: 'network',
                language,
                page,
                per_page: 25,
                total,
                items: rows,
            },
        };
    }
    const itemMatch = /^\/items\/([^/]+)$/.exec(path);
    if (itemMatch) {
        const found = items[itemMatch[1]!];
        if (!found) return refusal(404, 'review_not_found');
        if (method === 'GET') return { json: found };
        const intent = (body as { intent: string }).intent;
        const result = {
            save: 'saved',
            mark_reviewed: 'confirmed',
            submit: 'submitted',
            publish: 'published',
            accept: 'accepted',
            return: 'returned',
            withdraw: 'withdrawn',
            discard: 'discarded',
        }[intent];
        return {
            json: { contract: 1, result, item: { ...found, revision: Number(found.revision) + 1 } },
        };
    }
    if (method === 'POST' && path === '/confirm') {
        const asked = (body as { items: { ref: string; revision: number }[] }).items;
        return {
            json: {
                contract: 1,
                language: 'pl',
                results: asked.map((each, index) =>
                    index === 0
                        ? { ref: each.ref, result: 'confirmed', revision: each.revision + 1 }
                        : { ref: each.ref, error: { code: 'review_conflict', message: 'changed' } },
                ),
            },
        };
    }
    const history = /^\/items\/([^/]+)\/history(?:\/(\d+))?(\/restore)?$/.exec(path);
    if (history) {
        if (method === 'GET' && !history[2]) return { json: HISTORY };
        const version = HISTORY.versions.find((each) => each.id === Number(history[2]));
        if (!version) return refusal(404, 'review_not_found');
        if (method === 'GET')
            return {
                json: {
                    contract: 1,
                    version: {
                        ...version,
                        passages: [
                            {
                                key: 'title',
                                label: 'Title',
                                format: 'plain',
                                text: 'Spotkanie w Warszawie',
                            },
                            {
                                key: 'body',
                                label: 'Text',
                                format: 'html',
                                text: '<p>Spotkaliśmy się w <strong>Warszawie</strong>.</p>',
                            },
                        ],
                    },
                },
            };
        return { json: { contract: 1, result: 'restored', item: items[history[1]!] } };
    }
    if (method === 'GET' && path === '/suggestions/passages') return { json: SUGGESTION_PASSAGES };
    if (method === 'POST' && path === '/suggestions')
        return {
            status: 201,
            json: {
                contract: 1,
                suggestion: suggestion(
                    77,
                    String((body as { key: string }).key),
                    String((body as { text: string }).text),
                ),
            },
        };
    const decide = /^\/suggestions\/(\d+)$/.exec(path);
    if (decide && method === 'POST')
        return {
            json: {
                contract: 1,
                suggestion: suggestion(Number(decide[1]), 'title', 'x', {
                    state: (body as { state: string }).state,
                }),
            },
        };
    return refusal(404, 'review_not_found');
}

export { refusal };
