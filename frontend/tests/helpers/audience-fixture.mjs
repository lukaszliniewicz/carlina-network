/** A month of a small course: four sessions, a text, a file, and one session since removed. */
const split = (member, visitor = 0) => ({ member, visitor });
const video = (plays, quarter, half, threeQuarters, finished, people) => ({
    plays: split(plays),
    reached: { 25: quarter, 50: half, 75: threeQuarters, finished },
    people: people && { started: people[0], finished: people[1] },
});
const item = (object, id, title, values = {}) => ({
    object,
    id,
    title,
    position: id,
    parent_id: null,
    removed: false,
    opens: split(0),
    people: 0,
    video: null,
    ...values,
});

export const courseAudience = {
    period: '2026-12',
    periods: ['2026-12', '2026-11'],
    measured_since: '2026-11-18',
    course: {
        opens: split(214, 37),
        people: 63,
        people_watched: 41,
        video: video(96, 71, 58, 49, 44, [41, 30]),
    },
    trend: Array.from({ length: 23 }, (_, index) => ({
        date: `2026-12-${String(index + 1).padStart(2, '0')}`,
        member: [4, 9, 12, 7, 3, 2, 14, 18, 11, 9, 6, 2, 3, 16, 21, 13, 10, 8, 4, 5, 15, 13, 9][
            index
        ],
        visitor: [0, 1, 3, 2, 0, 0, 4, 5, 2, 1, 1, 0, 0, 3, 6, 2, 2, 1, 0, 0, 2, 1, 1][index],
    })),
    items: [
        item('session', 11, 'Freedom of conscience: an introduction', {
            opens: split(88, 9),
            people: 49,
            video: video(52, 43, 36, 31, 28, [33, 24]),
        }),
        item('session', 12, 'What the declarations say, and what they leave out', {
            opens: split(51, 2),
            people: 34,
            video: video(30, 20, 16, 13, 12, [19, 11]),
        }),
        item('session', 13, 'Morning part', {
            parent_id: 12,
            opens: split(17),
            people: 12,
            video: video(14, 8, 6, 5, 4, [9, 4]),
        }),
        item('session', 14, 'Reading week', { opens: split(19), people: 15 }),
        item('session', 9, null, { opens: split(3), people: 3, removed: true, position: null }),
        item('text', 31, 'Reader for the first session', { opens: split(40), people: 27 }),
        item('resource', 57, 'Slides (PDF)', { opens: split(22, 1), people: 18 }),
    ],
};

export const wholeTime = {
    ...courseAudience,
    period: 'all',
    course: {
        ...courseAudience.course,
        people: null,
        people_watched: null,
        video: { ...courseAudience.course.video, people: null },
    },
    trend: [
        { date: '2026-11', member: 90, visitor: 12 },
        { date: '2026-12', member: 214, visitor: 37 },
    ],
    items: courseAudience.items.map((entry) => ({
        ...entry,
        people: null,
        video: entry.video && { ...entry.video, people: null },
    })),
};

export const coursesAudience = {
    period: '2026-12',
    periods: ['2026-12', '2026-11'],
    measured_since: '2026-11-18',
    courses: [
        {
            id: 7,
            slug: 'quiet-course',
            title: 'A quiet course',
            status: 'draft',
            opens: split(0),
            people: 0,
            people_watched: 0,
            plays: split(0),
            finished: 0,
        },
        {
            id: 8,
            slug: 'freedom',
            title: 'Freedom of conscience',
            status: 'published',
            opens: split(214, 37),
            people: 63,
            people_watched: 41,
            plays: split(96),
            finished: 44,
        },
    ],
};
