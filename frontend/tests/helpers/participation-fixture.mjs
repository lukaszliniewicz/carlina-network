import { course, startCourseFixture } from './course-timezone-fixture.mjs';

export async function startParticipationFixture(dist) {
    const state = { leaves: 0, joined: true, failLeave: false };
    const item = structuredClone(course);
    Object.assign(item, {
        title: 'Shared conversation series',
        type: 'series',
        access_mode: 'enrollment',
        is_enrolled: true,
        capabilities: {
            ...item.capabilities,
            can_enroll: false,
            can_leave: true,
            can_manage_notifications: true,
        },
        syllabus: [
            {
                ...item.syllabus[0],
                id: 100,
                slug: 'main-session',
                title: 'Main session',
                occurrences: [
                    {
                        ...item.syllabus[0],
                        id: 101,
                        slug: 'first-slot',
                        title: 'First time slot',
                        start_date: '2035-01-15T12:00:00Z',
                    },
                    {
                        ...item.syllabus[0],
                        id: 102,
                        slug: 'second-slot',
                        title: 'Second time slot',
                        start_date: '2035-01-16T18:00:00Z',
                    },
                ],
            },
            {
                ...item.syllabus[0],
                id: 200,
                slug: 'recorded-session',
                title: 'Recorded session',
                start_date: '2020-01-15T12:00:00Z',
                recording_url: 'https://example.org/recording',
                occurrences: [],
            },
        ],
    });
    const recipients = [
        { user_id: 7, name: 'Fixture member' },
        { user_id: 8, name: 'Other member' },
    ];
    const content =
        '<p>A message with <strong>emphasis</strong> and a <a href="https://example.org/a-long-link-that-must-wrap-without-breaking-the-message-layout">readable link</a>.</p><ul><li>Bulleted message</li><li>Another point</li></ul><ol><li>Numbered message</li><li>Second step</li></ol>';
    const thread = {
        id: 101,
        subject: 'Appearance conversation',
        recipients,
        messages: [7, 8].map((sender_id, index) => ({
            id: index + 1,
            thread_id: 101,
            sender_id,
            type: 'text',
            message: { rendered: content },
            date: '2026-10-05T10:00:00Z',
            iarf_likes: [],
        })),
    };
    const fixture = await startCourseFixture(dist, item, {
        hideSidebar: true,
        async handleRequest(request, response, url) {
            let data;
            if (
                request.method === 'POST' &&
                url.pathname === '/wp-json/iarf-lms/v1/courses/1/leave'
            ) {
                state.leaves++;
                if (state.failLeave) {
                    response
                        .writeHead(500, { 'Content-Type': 'application/json' })
                        .end(JSON.stringify({ message: 'Fixture leave failed.' }));
                    return true;
                }
                state.joined = item.is_enrolled = false;
                Object.assign(item.capabilities, {
                    can_enroll: true,
                    can_leave: false,
                    can_view_content: false,
                    can_manage_notifications: false,
                });
                data = { success: true, status: 'withdrawn' };
            } else if (
                request.method === 'POST' &&
                url.pathname === '/wp-json/iarf-lms/v1/courses/1/enroll'
            ) {
                state.joined = item.is_enrolled = true;
                Object.assign(item.capabilities, {
                    can_enroll: false,
                    can_leave: true,
                    can_view_content: true,
                    can_manage_notifications: true,
                });
                data = { success: true, status: 'active' };
            } else if (
                request.method === 'GET' &&
                url.pathname === '/wp-json/iarf-lms/v1/courses'
            ) {
                data = url.searchParams.get('scope') === 'mine' && !state.joined ? [] : [item];
            } else if (
                request.method === 'GET' &&
                url.pathname === '/wp-json/iarf-lms/v1/me/course-work'
            ) {
                data = {
                    items: [],
                    grading: [],
                    incomplete: false,
                    server_now: '2026-10-05T10:00:00+00:00',
                };
            } else if (
                request.method === 'GET' &&
                url.pathname === '/wp-json/iarf/v1/messages/all'
            ) {
                data = [
                    {
                        ...thread,
                        messages: undefined,
                        last_message_preview: 'Appearance conversation',
                        unread_count: 0,
                    },
                ];
            } else if (
                request.method === 'GET' &&
                url.pathname === '/wp-json/iarf/v1/messages/thread/101'
            ) {
                data = thread;
            } else if (
                request.method === 'POST' &&
                /\/messages\/thread\/101\/(read|mark-read)$/.test(url.pathname)
            ) {
                data = { success: true };
            } else return false;
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify(data));
            return true;
        },
    });
    return { ...fixture, state, item };
}
