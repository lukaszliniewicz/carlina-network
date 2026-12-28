import assert from 'node:assert/strict';
import test from 'node:test';
import type {
    Course,
    CourseMediaTrack,
    CourseSyllabusItem,
    RecordingPlan,
} from '../src/types/index.ts';
import {
    recordingSummary,
    releasedRecordings,
    sessionRecordingPlan,
    sessionRecordingTracks,
} from '../src/features/lms/utils/recordingPlan.ts';
import { defaultSpokenTrackIndex } from '../src/features/lms/utils/mediaSelection.ts';

const session = (id: number, extra: Partial<CourseSyllabusItem> = {}): CourseSyllabusItem => ({
    id,
    title: `Session ${id}`,
    ...extra,
});
const course = (
    recording_plan: RecordingPlan | undefined,
    syllabus: CourseSyllabusItem[],
): Course => ({
    id: 1,
    slug: 'fixture',
    title: 'Fixture',
    description: '',
    type: 'live',
    status: 'published',
    instructor_id: 0,
    recording_plan,
    syllabus,
});

test('learner tracks without internal IDs retain every language and select English', () => {
    const tracks: CourseMediaTrack[] = [
        {
            entity_type: 'syllabus',
            entity_id: 151,
            role: 'main',
            language_code: 'en',
            is_default: true,
        },
        { entity_type: 'syllabus', entity_id: 151, role: 'subtitle', language_code: 'en' },
        {
            entity_type: 'syllabus',
            entity_id: 151,
            role: 'dub',
            language_code: 'de',
            is_default: true,
        },
        {
            entity_type: 'syllabus',
            entity_id: 151,
            role: 'dub',
            language_code: 'hu',
            is_default: true,
        },
    ];
    const item = course('planned', []);
    item.media_tracks = tracks;
    const selected = sessionRecordingTracks(item, session(151, { media_tracks: [tracks[0]] }));
    assert.deepEqual(
        selected.map((track) => [track.role, track.language_code]),
        [
            ['main', 'en'],
            ['subtitle', 'en'],
            ['dub', 'de'],
            ['dub', 'hu'],
        ],
    );
    assert.equal(
        defaultSpokenTrackIndex(
            selected.filter((track) => track.role !== 'subtitle'),
            'en',
            'en',
        ),
        0,
    );
});

test('recording plans inherit through sessions and slots while explicit exceptions remain', () => {
    const inherited = session(2),
        exception = session(3, { recording_plan: 'planned' });
    const parent = session(1, {
        recording_plan: 'not_planned',
        occurrences: [inherited, exception],
    });
    const item = course('planned', [parent]);
    assert.equal(sessionRecordingPlan(item, parent), 'not_planned');
    assert.equal(sessionRecordingPlan(item, inherited), 'not_planned');
    assert.equal(sessionRecordingPlan(item, exception), 'planned');
    item.recording_plan = 'not_planned';
    assert.equal(sessionRecordingPlan(item, exception), 'planned');
    parent.recording_plan = 'inherit';
    item.recording_plan = 'planned';
    assert.equal(sessionRecordingPlan(item, inherited), 'planned');
    assert.equal(sessionRecordingPlan(course(undefined, [session(4)]), session(4)), 'unspecified');
});

test('course summaries count actual time slots and report mixed plans accurately', () => {
    const item = course('planned', [
        session(1, { occurrences: [session(2), session(3, { recording_plan: 'not_planned' })] }),
        session(4),
    ]);
    assert.deepEqual(recordingSummary(item), {
        planned: 2,
        notPlanned: 1,
        unspecified: 0,
        total: 3,
    });
    assert.deepEqual(recordingSummary(course(undefined, [])), {
        planned: 0,
        notPlanned: 0,
        unspecified: 1,
        total: 1,
    });
});

test('ready recordings are discoverable independently of plans; pending media and future slots are excluded', () => {
    const past = session(1, { start_date: '2020-01-01 12:00:00', recording_plan: 'not_planned' });
    const future = session(2, {
        start_date: '2035-01-01T12:00:00Z',
        recording_url: 'https://example.org/future',
    });
    const item = course('not_planned', [session(3, { occurrences: [past, future] })]);
    item.media_tracks = [
        {
            id: 11,
            entity_type: 'syllabus',
            entity_id: 1,
            role: 'main',
            language_code: 'en',
            readiness_status: 'ready',
            sources: [
                {
                    id: 12,
                    provider: 'library',
                    readiness_status: 'ready',
                    source_url: '/recording.mp4',
                },
            ],
        },
    ];
    assert.deepEqual(
        releasedRecordings(item).map((row) => row.id),
        [1],
    );
    item.media_tracks[0].readiness_status = 'processing';
    assert.deepEqual(releasedRecordings(item), []);
});
