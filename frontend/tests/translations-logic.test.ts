import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    acceptBody,
    addCounts,
    appliedAfterPublish,
    confirmable,
    decisionBody,
    decisionSettled,
    discardBody,
    intentBase,
    isEditable,
    itemActions,
    markReviewedBody,
    pageToGoTo,
    publishBody,
    returnBody,
    saveBody,
    startLanguage,
    submitBody,
    suggestionBody,
    waitingBeyond,
    withdrawBody,
} from '../src/features/translations/logic.ts';
import { fromQueue, placeOf, readView, viewSearch } from '../src/features/translations/route.ts';
import { findWords, fold, selectedWords } from '../src/features/translations/suggestFind.ts';
import type {
    CanMatrix,
    ReviewPassage,
    Suggestion,
    SummaryKind,
    TranslationSummary,
} from '../src/features/translations/types.ts';

// TR-32b: the screens' pure decisions. Each `can` below is one the provider's can_matrix()
// produces (inc/localization/class-translation-review-provider.php), never a guess.

const view = (search: string) => readView(new URLSearchParams(search));

test('every view has its own address and reads back the same', () => {
    const cases = [
        '?language=pl',
        '?language=pl&filter=all',
        '?language=pl&kind=activity&filter=to_review&q=peace&page=3',
        '?language=pl&filter=submitted&ref=activity.12',
        '?language=pl&ref=event.series-4&view=versions',
        '?language=pl&kind=event&ref=event.9&view=versions&version=31',
    ];
    for (const search of cases) assert.equal(viewSearch(view(search)), search, search);
});

test('every kind the server lists reads back from its queue address', () => {
    // The kinds the Network's provider offers, read from its source, so a new kind cannot be left out here.
    const php = readFileSync(
        new URL(
            '../../wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php',
            import.meta.url,
        ),
        'utf8',
    );
    const declared = /public const KINDS = \[([^\]]*)\];/.exec(php);
    assert.ok(declared, 'the provider declares its kinds');
    const kinds = [...declared[1].matchAll(/'([a-z]+)' =>/g)].map((match) => match[1]);
    assert.ok(kinds.includes('subtitle'), 'subtitles are among the provider kinds');
    for (const kind of kinds) {
        const search = viewSearch(view(`?language=pl&kind=${kind}`));
        assert.equal(search, `?language=pl&kind=${kind}`, kind);
        const place = placeOf(view(search));
        assert.equal(place.kind, kind, kind);
    }
});

test('a page emptied by confirming its last rows moves to the last page', () => {
    // 26 rows at 25 a page: the second page is empty once its one row is confirmed.
    assert.equal(pageToGoTo(25, 0, 2, 25), 1);
    assert.equal(pageToGoTo(76, 0, 5, 25), 4, 'a page past the new last page moves to it');
    assert.equal(pageToGoTo(25, 1, 2, 25), null, 'a page with rows stays');
    assert.equal(pageToGoTo(0, 0, 1, 25), null, 'an empty queue stays on its page');
    assert.equal(
        pageToGoTo(25, 0, 1, 25),
        null,
        'a page that is not past the last one does not move',
    );
});

test('malformed parameters are left out, never guessed', () => {
    assert.deepEqual(view('?language=<x>&kind=poll&filter=nope&page=0&ref=bad ref'), {
        name: 'start',
        language: null,
    });
    const long = view(`?language=pl&q=${'a'.repeat(140)}`);
    assert.equal(long.name, 'queue');
    assert.equal(long.name === 'queue' && long.q.length, 100);
    assert.equal(view('?language=pl&ref=activity.4&view=other').name, 'item');
    const versions = view('?language=pl&ref=activity.4&view=versions&version=x');
    assert.equal(versions.name === 'versions' && versions.version, null);
});

test('a bare queue says so with its filter, page 1 is left out', () => {
    assert.equal(
        viewSearch({ name: 'queue', language: 'de', kind: null, filter: null, q: '', page: 1 }),
        '?language=de&filter=all',
    );
    assert.equal(
        viewSearch({
            name: 'queue',
            language: 'de',
            kind: 'activity',
            filter: null,
            q: '',
            page: 1,
        }),
        '?language=de&kind=activity',
    );
});

test('an item keeps the queue it was opened from', () => {
    const item = view('?language=pl&kind=activity&filter=to_review&page=2&ref=activity.7');
    assert.deepEqual(placeOf(item), { kind: 'activity', filter: 'to_review', q: '', page: 2 });
    assert.equal(fromQueue(placeOf(item)), true);
    assert.equal(fromQueue(placeOf(view('?language=pl&ref=activity.7'))), false);
});

const kind = (name: SummaryKind['kind'], counts: Partial<SummaryKind['counts']>): SummaryKind => ({
    kind: name,
    label: name,
    opens: name === 'course' || name === 'session' ? 'link' : 'editor',
    total: Object.values(counts).reduce((sum, value) => sum + (value ?? 0), 0),
    counts: {
        missing: 0,
        to_review: 0,
        reviewed: 0,
        source_changed: 0,
        has_draft: 0,
        submitted: 0,
        suggestions: 0,
        ...counts,
    },
});

test('counts add over kinds', () => {
    const total = addCounts([
        kind('activity', { to_review: 3, reviewed: 2 }),
        kind('event', { to_review: 1, suggestions: 4 }),
    ]);
    assert.equal(total.to_review, 4);
    assert.equal(total.reviewed, 2);
    assert.equal(total.suggestions, 4);
    assert.equal(total.all, 10);
});

test('the start opens in the interface language when it holds work, else the first that does', () => {
    const summary = (languages: [string, number][]): TranslationSummary => ({
        contract: 1,
        owner: 'network',
        label: 'Network',
        features: ['history', 'suggestions'],
        languages: languages.map(([language, work]) => ({
            language,
            role: 'reviewer',
            kinds: [kind('activity', { to_review: work, reviewed: 1 })],
        })),
    });
    assert.equal(
        startLanguage(
            summary([
                ['de', 2],
                ['pl', 1],
            ]),
            'pl-PL',
        ),
        'pl',
    );
    assert.equal(
        startLanguage(
            summary([
                ['de', 2],
                ['pl', 0],
            ]),
            'pl',
        ),
        'de',
    );
    assert.equal(
        startLanguage(
            summary([
                ['de', 0],
                ['pl', 0],
            ]),
            'pl',
        ),
        'pl',
    );
    assert.equal(
        startLanguage(
            summary([
                ['de', 0],
                ['ja', 0],
            ]),
            'en-GB',
        ),
        'de',
    );
    assert.equal(startLanguage(summary([]), 'en'), null);
});

const none: CanMatrix = {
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
};

type Facts = Parameters<typeof itemActions>[0];
const facts = (can: Partial<CanMatrix>, more: Partial<Facts> = {}): Facts => ({
    can: { ...none, ...can },
    flags: { source_changed: false, has_draft: false, submitted: false },
    handed_in: null,
    opens: 'editor',
    open_url: null,
    state: 'to_review',
    next: null,
    ...more,
});
const handedIn = {
    by: { id: 5, name: 'Ana' },
    via: 'person' as const,
    worker: null,
    at: '2026-12-01T10:00:00Z',
    note: '',
};
const offered = (item: Facts, changed: boolean) =>
    itemActions(item, changed).map(({ action, kind: look }) => `${action}:${look}`);

test('staff on live model text: Looks right, then Publish corrections once changed', () => {
    const staff = facts({
        save: true,
        confirm: true,
        submit: true,
        publish: true,
        restore: true,
        withdraw: true,
        discard: true,
        suggest: true,
    });
    assert.deepEqual(offered(staff, false), ['confirm:primary']);
    assert.deepEqual(offered(staff, true), ['publish:primary', 'save:default']);
    assert.equal(isEditable(staff), true);
});

test('a reviewer hands in what an editor publishes; nothing to hand in while unchanged', () => {
    const reviewer = facts({ save: true, submit: true, suggest: true });
    assert.deepEqual(offered(reviewer, false), []);
    assert.deepEqual(offered(reviewer, true), ['submit:primary', 'save:default']);
    const withDraft = facts(
        { save: true, submit: true },
        { flags: { source_changed: false, has_draft: true, submitted: false } },
    );
    assert.deepEqual(offered(withDraft, false), ['submit:primary']);
});

test('an editor reading what someone handed in accepts it or sends it back', () => {
    const editor = facts(
        { save: true, submit: false, publish: false, accept: true, return: true, discard: true },
        {
            flags: { source_changed: false, has_draft: true, submitted: true },
            handed_in: handedIn,
            next: { ref: 'activity.9', title: null },
        },
    );
    assert.deepEqual(offered(editor, false), ['accept:primary', 'return:default', 'skip:quiet']);
    assert.equal(isEditable(editor), true);
});

test('handed in by someone else and not theirs to accept: read only, with the reader form', () => {
    const reviewer = facts(
        { save: false, submit: false, suggest: true },
        { flags: { source_changed: false, has_draft: true, submitted: true }, handed_in: handedIn },
    );
    assert.deepEqual(offered(reviewer, false), ['suggest:default']);
    assert.equal(isEditable(reviewer), false);
});

test('Looks right is not offered when the English changed or the text is reviewed', () => {
    const can = { save: true, confirm: true, publish: true };
    assert.deepEqual(
        offered(
            facts(can, { flags: { source_changed: true, has_draft: false, submitted: false } }),
            false,
        ),
        [],
    );
    assert.deepEqual(offered(facts(can, { state: 'reviewed' }), false), []);
});

test('courses and sessions open their own screen, and nothing else', () => {
    const link = facts(
        { save: true, publish: true },
        {
            opens: 'link',
            open_url: 'https://example.test/network/courses/x/manage/translations?language=pl',
        },
    );
    assert.deepEqual(offered(link, true), ['open:primary']);
    assert.equal(isEditable(link), false);
    assert.deepEqual(offered(facts({}, { opens: 'link' }), false), []);
});

test('rows that may be ticked for Looks right', () => {
    const row = {
        state: 'to_review' as const,
        opens: 'editor' as const,
        flags: { source_changed: false, has_draft: false, submitted: false },
    };
    assert.equal(confirmable(row), true);
    assert.equal(confirmable({ ...row, state: 'reviewed' }), false);
    assert.equal(confirmable({ ...row, opens: 'link' }), false);
    assert.equal(confirmable({ ...row, flags: { ...row.flags, has_draft: true } }), false);
    assert.equal(confirmable({ ...row, flags: { ...row.flags, waiting: true } }), false);
});

test('intent bodies are a person’s, with exactly the keys the provider allows', () => {
    const base = intentBase({ language: 'pl', source_hash: 'a'.repeat(64), revision: 4 });
    const passages = [{ key: 'body', fingerprint: 'f'.repeat(16), text: '<p>Tak</p>' }];
    assert.deepEqual(saveBody(base, passages), { ...base, intent: 'save', passages });
    assert.deepEqual(markReviewedBody(base), { ...base, intent: 'mark_reviewed' });
    assert.deepEqual(submitBody(base, passages), { ...base, intent: 'submit', passages, note: '' });
    assert.deepEqual(publishBody(base, passages), {
        ...base,
        intent: 'publish',
        as: 'person',
        passages,
    });
    assert.deepEqual(acceptBody(base, []), { ...base, intent: 'accept', passages: [] });
    assert.deepEqual(returnBody(base, '  Check the title.  '), {
        ...base,
        intent: 'return',
        note: 'Check the title.',
    });
    assert.deepEqual(withdrawBody(base), { ...base, intent: 'withdraw' });
    assert.deepEqual(discardBody(base), { ...base, intent: 'discard' });
});

test('decisions and suggestions carry a note only when one was written', () => {
    assert.deepEqual(decisionBody('declined', '   '), { state: 'declined' });
    assert.deepEqual(decisionBody('declined', ' Kept as is. '), {
        state: 'declined',
        note: 'Kept as is.',
    });
    const passage = { key: 'title', fingerprint: 'e'.repeat(16), live_fingerprint: null };
    assert.deepEqual(suggestionBody({ language: 'pl', ref: 'activity.3' }, passage, 'Tytuł', ''), {
        language: 'pl',
        ref: 'activity.3',
        key: 'title',
        fingerprint: 'e'.repeat(16),
        live_fingerprint: null,
        text: 'Tytuł',
    });
    assert.equal(
        suggestionBody({ language: 'pl', ref: 'activity.3' }, passage, 'x', ' why ').note,
        'why',
    );
});

test('a refused decision already in the state sent counts as done', () => {
    assert.equal(
        decisionSettled(
            'review_suggestion_decided',
            { suggestion: { state: 'declined' } },
            'declined',
        ),
        true,
    );
    assert.equal(
        decisionSettled(
            'review_suggestion_decided',
            { suggestion: { state: 'applied' } },
            'declined',
        ),
        false,
    );
    assert.equal(
        decisionSettled('review_conflict', { suggestion: { state: 'declined' } }, 'declined'),
        false,
    );
});

const passage = (
    key: string,
    format: ReviewPassage['format'],
    source: string,
    live: string | null,
): ReviewPassage => ({
    key,
    label: key,
    context: null,
    format,
    line_breaks: null,
    source,
    working: null,
    live,
    fingerprint: 'f'.repeat(16),
    source_changed: false,
});
const suggestion = (id: number, key: string, text: string): Suggestion => ({
    id,
    language: 'pl',
    ref: 'activity.3',
    kind: 'activity',
    key,
    fingerprint: 'f'.repeat(16),
    text,
    note: '',
    state: 'open',
    by: { id: 9, name: 'Reader' },
    by_via: 'person',
    at: '2026-12-01T10:00:00Z',
    decided_by: null,
    decided_via: null,
    decided_at: null,
    decided_note: null,
    base_text: null,
});

test('a publication settles the suggestions it used or matched, and no others', () => {
    const item = {
        passages: [
            passage('title', 'plain', 'Peace', 'Pokój'),
            passage(
                'body',
                'html',
                '<p>Hello <strong>friends</strong></p>',
                '<p>Cześć <strong>przyjaciele</strong></p>',
            ),
        ],
        suggestions: [
            suggestion(1, 'title', 'Pokój wszystkim'),
            suggestion(2, 'title', 'Spokój'),
            suggestion(3, 'body', '<p>Witajcie <strong>przyjaciele</strong></p>'),
            suggestion(4, 'body', '<p>Inaczej <strong>zupełnie</strong></p>'),
        ],
    };
    // Suggestion 2 was loaded with "Use this" and then edited; 3 went live word for word.
    const sent = [
        { key: 'title', text: 'Spokój, wszyscy' },
        { key: 'body', text: '<p>Witajcie <strong>przyjaciele</strong></p>' },
    ];
    assert.deepEqual(appliedAfterPublish(item, sent, new Map([['title', 2]])), [2, 3]);
    assert.deepEqual(appliedAfterPublish(item, [], new Map()), []);
    // Suggestion 2 was used on the title, but the title was left out of this publication: it did not go live.
    assert.deepEqual(
        appliedAfterPublish(
            item,
            [{ key: 'body', text: '<p>Witajcie <strong>przyjaciele</strong></p>' }],
            new Map([['title', 2]]),
        ),
        [3],
    );
});

test('suggestions waiting beyond those shown are counted', () => {
    assert.equal(
        waitingBeyond({ suggestions: [suggestion(1, 'title', 'x')], suggestion_count: 4 }),
        3,
    );
    assert.equal(waitingBeyond({ suggestions: [], suggestion_count: 0 }), 0);
});

test('the reader’s search folds case and accents, Polish ł included', () => {
    assert.equal(fold('ŁÓDŹ Straße'), 'lodz strasse');
    assert.deepEqual(findWords('Pokój na świecie', 'swiecie'), [[9, 16]]);
    assert.deepEqual(findWords('Pokój na świecie', 'POKOJ swiat'), null);
    assert.deepEqual(findWords('Pokój na świecie', 'na pok'), [
        [0, 3],
        [6, 8],
    ]);
    assert.deepEqual(findWords('Pokój', '   '), []);
});

test('text written without spaces matches as one string', () => {
    assert.deepEqual(findWords('世界の平和のために', '平和'), [[3, 5]]);
});

test('selected words start the field, white space collapsed and at most 200 characters', () => {
    assert.equal(selectedWords('  Pokój \n\n na  świecie '), 'Pokój na świecie');
    assert.equal(selectedWords('x'.repeat(300)).length, 200);
    assert.equal(selectedWords(null), '');
});
