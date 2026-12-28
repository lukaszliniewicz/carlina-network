import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { defineConfig, type Plugin, type PreviewServer, type ViteDevServer } from 'vite';
import { notificationFixtures } from './harness/notification-fixtures.ts';

const notificationApiFixture = () => {
    const install = (server: ViteDevServer) => {
        server.middlewares.use((request, response, next) => {
            const url = new URL(request.url || '/', 'http://127.0.0.1');
            if (
                request.method === 'GET' &&
                url.pathname === '/wp-json/buddypress/v1/notifications'
            ) {
                response.setHeader('Content-Type', 'application/json');
                response.end(JSON.stringify(notificationFixtures));
                return;
            }
            next();
        });
    };
    return {
        name: 'notification-api-fixture',
        configureServer: install,
        configurePreviewServer: install,
    };
};

const personalCalendarFixture = {
    items: [
        {
            id: 'personal:41',
            event_id: 0,
            group_id: 0,
            course_id: 0,
            title: 'Quiet planning time for the autumn programme',
            description: 'Private notes stay visible only in your calendar.',
            start: '2026-08-27T08:30:00Z',
            end: '2026-08-27T10:00:00Z',
            allDay: false,
            timezone: 'Europe/Warsaw',
            url: '',
            action_url: '',
            location: 'Home office',
            category: 'Personal',
            saved: false,
            ics_uid: 'personal-41@example.test',
            google_calendar_url: '',
            sources: ['personal'],
            source_refs: [{ type: 'personal', id: 41, label: 'Private event', url: '' }],
            personal_event_id: 41,
            owner_actions: { can_edit: true, can_delete: true, revision: 3 },
            reminder_supported: true,
            conflict_ids: [],
            conflict_count: 0,
            notification_coverage: {
                timed: [],
                effective: [],
                announcement: null,
                deduplication: 'canonical_source_start_lead_channel',
            },
        },
        {
            id: 'meeting:72',
            event_id: 0,
            meeting_id: 72,
            group_id: 9,
            course_id: 0,
            title: 'Regional coordinators working meeting',
            description: 'Invited participant meeting.',
            start: '2026-08-28T13:00:00Z',
            end: '2026-08-28T14:15:00Z',
            allDay: false,
            timezone: 'Europe/Warsaw',
            url: '#',
            action_url: '#',
            location: 'Online',
            category: 'Meeting',
            saved: false,
            ics_uid: 'meeting-72@example.test',
            google_calendar_url: '',
            sources: ['meeting'],
            source_refs: [{ type: 'meeting', id: 72, label: 'Meeting', url: '#' }],
            reminder_supported: true,
            conflict_ids: [],
            conflict_count: 0,
            notification_coverage: {
                timed: [],
                effective: [],
                announcement: null,
                deduplication: 'canonical_source_start_lead_channel',
            },
        },
        {
            id: 'course:11:occurrence:4',
            event_id: 0,
            group_id: 0,
            course_id: 11,
            syllabus_id: 4,
            title: 'LMS seminar occurrence: freedom of conscience',
            description: 'A projected course occurrence.',
            start: '2026-08-29T09:00:00Z',
            end: '2026-08-29T10:30:00Z',
            allDay: false,
            timezone: 'Europe/Warsaw',
            url: '#',
            action_url: '#',
            location: 'Online',
            category: 'Course',
            saved: false,
            ics_uid: 'course-11-4@example.test',
            google_calendar_url: '',
            sources: ['course'],
            source_refs: [{ type: 'course', id: 11, label: 'Course', url: '#' }],
            reminder_supported: true,
            conflict_ids: [],
            conflict_count: 0,
            notification_coverage: {
                timed: [],
                effective: [],
                announcement: null,
                deduplication: 'canonical_source_start_lead_channel',
            },
        },
        {
            id: 'task:pandatask:deadline-18',
            event_id: 0,
            group_id: 0,
            course_id: 0,
            title: 'Submit the interfaith workshop facilitation outline',
            description: 'Open task deadline.',
            start: '2026-08-31',
            end: '2026-09-01',
            allDay: true,
            timezone: 'UTC',
            url: '#',
            action_url: '#',
            location: '',
            category: 'Task deadline',
            saved: false,
            ics_uid: 'task-18@example.test',
            google_calendar_url: '',
            sources: ['task'],
            source_refs: [{ type: 'task', id: 'deadline-18', label: 'PandaTask', url: '#' }],
            reminder_supported: false,
            conflict_ids: [],
            conflict_count: 0,
            notification_coverage: {
                timed: [],
                effective: [],
                announcement: null,
                deduplication: 'canonical_source_start_lead_channel',
            },
        },
    ],
    meta: {
        from: '2026-08-01T00:00:00Z',
        to: '2026-09-07T00:00:00Z',
        timezone: 'Europe/Warsaw',
        preferences: {
            schema_version: 1,
            revision: 2,
            timezone: 'Europe/Warsaw',
            conflict_warnings: true,
            reminder_defaults: { lead_minutes: 30, channels: ['in_app'] },
            default_view_id: 'default',
            views: [
                {
                    id: 'default',
                    name: 'Everything',
                    mode: 'calendar',
                    calendar_view: 'dayGridMonth',
                    sources: ['group_event', 'meeting', 'course', 'personal', 'task', 'saved'],
                    conflicts_only: false,
                },
            ],
            updated_at: '2026-08-26T12:00:00Z',
        },
        counts: { total: 4, group_event: 0, meeting: 1, course: 1, personal: 1, task: 1, saved: 0 },
        task_deadlines: {
            available: true,
            providers: ['pandatask'],
            labels: { pandatask: 'PandaTask' },
            source: 'registered_provider',
            reason: '',
        },
        capabilities: {
            task_deadlines: {
                available: true,
                providers: ['pandatask'],
                labels: { pandatask: 'PandaTask' },
                source: 'registered_provider',
                reason: '',
            },
        },
        saved_event_ids: [],
        deduplication: 'calendar_event_id_or_source_reference',
        conflicts: { items: 0, pairs: 0, all_day_excluded: true },
        notification_deduplication: 'canonical_source_start_lead_channel',
    },
};

const installPersonalCalendarApiFixture = (middlewares: ViteDevServer['middlewares']) => {
    middlewares.use((request, response, next) => {
        const url = new URL(request.url || '/', 'http://127.0.0.1');
        if (url.pathname === '/wp-json/iarf/v1/members/me/calendar') {
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify(personalCalendarFixture));
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/members/me/calendar/personal-events/41') {
            response.setHeader('Content-Type', 'application/json');
            response.end(
                JSON.stringify({
                    id: 41,
                    title: personalCalendarFixture.items[0].title,
                    description: personalCalendarFixture.items[0].description,
                    location: 'Home office',
                    timezone: 'Europe/Warsaw',
                    all_day: false,
                    start: '2026-08-27T08:30:00Z',
                    end: '2026-08-27T10:00:00Z',
                    revision: 3,
                }),
            );
            return;
        }
        next();
    });
};

const personalCalendarApiFixture = () => ({
    name: 'personal-calendar-api-fixture',
    configureServer(server: ViteDevServer) {
        installPersonalCalendarApiFixture(server.middlewares);
    },
    configurePreviewServer(server: PreviewServer) {
        installPersonalCalendarApiFixture(server.middlewares);
    },
});

const memberMeetingsFixture = {
    items: [
        {
            key: 'group:72',
            meeting_id: 72,
            kind: 'group',
            title: 'Regional coordinators working meeting',
            status: 'polling',
            start_at: null,
            timezone: 'Europe/Warsaw',
            duration_minutes: 75,
            access: 'meeting_guest',
            can_manage: false,
            group: {
                id: 9,
                name: 'European Chapters',
                slug: 'european-chapters',
                avatar_url: null,
            },
            scheduling_poll_id: 18,
        },
        {
            key: 'personal:52',
            meeting_id: 52,
            kind: 'personal',
            title: 'Interfaith programme planning',
            status: 'scheduled',
            start_at: '2027-09-03T08:30:00Z',
            timezone: 'Europe/Warsaw',
            duration_minutes: 45,
            access: 'private_owner',
            can_manage: true,
            group: null,
            scheduling_poll_id: null,
        },
        {
            key: 'group:81',
            meeting_id: 81,
            kind: 'group',
            title: 'Education committee monthly meeting',
            status: 'scheduled',
            start_at: '2027-09-05T15:00:00Z',
            timezone: 'Europe/London',
            duration_minutes: 60,
            access: 'group_member',
            can_manage: false,
            group: {
                id: 12,
                name: 'Education Committee',
                slug: 'education-committee',
                avatar_url: null,
            },
            scheduling_poll_id: null,
        },
    ],
    meta: { page: 1, per_page: 100, total: 3, has_more: false },
};

const installMemberMeetingsApiFixture = (middlewares: ViteDevServer['middlewares']) => {
    middlewares.use((request, response, next) => {
        const url = new URL(request.url || '/', 'http://127.0.0.1');
        if (request.method === 'GET' && url.pathname === '/wp-json/iarf/v1/members/me/meetings') {
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify(memberMeetingsFixture));
            return;
        }
        if (
            request.method === 'GET' &&
            url.pathname === '/wp-json/iarf/v1/members/me/personal-meetings/52'
        ) {
            response.setHeader('Content-Type', 'application/json');
            response.end(
                JSON.stringify({
                    id: 52,
                    scope: 'personal',
                    title: 'Interfaith programme planning',
                    description: 'Prepare the autumn programme and agree the facilitation roles.',
                    agenda: '1. Programme outline\n2. Facilitators\n3. Follow-up',
                    status: 'scheduled',
                    start_at: '2027-09-03T08:30:00Z',
                    timezone: 'Europe/Warsaw',
                    duration_minutes: 45,
                    zoom_join_url: 'https://zoom.example.test/j/52',
                    zoom_created: false,
                    owner_user_id: 7,
                    can_manage: true,
                    can_view: true,
                }),
            );
            return;
        }
        if (request.method === 'GET' && url.pathname === '/wp-json/iarf/v1/directory/schema') {
            response.setHeader('Content-Type', 'application/json');
            response.end(
                JSON.stringify({
                    schema_version: 1,
                    revision: 'fixture',
                    filters: [],
                    details: [],
                    member_types: [],
                    defaults: { sort: 'active', view: 'grid' },
                }),
            );
            return;
        }
        if (request.method === 'GET' && url.pathname === '/wp-json/iarf/v1/directory/members') {
            const member = (id: number, name: string) => ({
                id,
                name,
                slug: String(id),
                avatar_urls: {},
                member_types_display: [],
                directory_details: [],
                directory_summary: '',
                directory_badges: [],
            });
            response.setHeader('Content-Type', 'application/json');
            response.end(
                JSON.stringify({
                    items: [member(14, 'Amina Rahman'), member(21, 'Daniel Okafor with an intentionally long display name')],
                    total: 2,
                    page: 1,
                    per_page: 20,
                    total_pages: 1,
                }),
            );
            return;
        }
        if (request.method === 'GET' && url.pathname === '/wp-json/buddypress/v1/members') {
            response.setHeader('Content-Type', 'application/json');
            response.setHeader('X-WP-Total', '2');
            response.setHeader('X-WP-TotalPages', '1');
            response.end(
                JSON.stringify([
                    { id: 14, name: 'Amina Rahman', avatar_urls: {} },
                    {
                        id: 21,
                        name: 'Daniel Okafor with an intentionally long display name',
                        avatar_urls: {},
                    },
                ]),
            );
            return;
        }
        next();
    });
};

const memberMeetingsApiFixture = () => ({
    name: 'member-meetings-api-fixture',
    configureServer(server: ViteDevServer) {
        installMemberMeetingsApiFixture(server.middlewares);
    },
    configurePreviewServer(server: PreviewServer) {
        installMemberMeetingsApiFixture(server.middlewares);
    },
});

const memberProfileFixtures = {
    luke: {
        id: 7,
        name: 'Alex (Al) Example',
        slug: 'luke',
        avatar: '',
        profile_email: 'luke@profile.example.test',
        account_email: 'private-account@example.test',
        email: 'private-account@example.test',
        member_types_display: ['Member'],
        friendship_status: null,
        xprofile_groups: [
            {
                id: 1,
                name: 'Base',
                fields: [
                    {
                        id: 10,
                        name: 'Function in IARF',
                        type: 'textbox',
                        value: 'Executive Secretary',
                        raw_value: 'Executive Secretary',
                        is_required: false,
                    },
                    {
                        id: 11,
                        name: 'Country',
                        type: 'textbox',
                        value: 'Netherlands',
                        raw_value: 'Netherlands',
                        is_required: false,
                    },
                    {
                        id: 12,
                        name: 'Phone number',
                        type: 'telephone',
                        value: '+31641744951',
                        raw_value: '+31641744951',
                        is_required: false,
                    },
                    {
                        id: 13,
                        name: 'Apps',
                        type: 'checkbox',
                        value: ['WhatsApp', 'Signal', 'Telegram', 'Messenger'],
                        raw_value: ['WhatsApp', 'Signal', 'Telegram', 'Messenger'],
                        is_required: false,
                    },
                    {
                        id: 14,
                        name: 'Bio',
                        type: 'textarea',
                        value: 'Working for religious freedom.',
                        raw_value: 'Working for religious freedom.',
                        is_required: false,
                    },
                ],
            },
        ],
    },
    maria: {
        id: 43,
        name: 'Maria del Carmen López-Oyelaran',
        slug: 'maria',
        avatar: '/member-photo.svg',
        member_types_display: ['Staff', 'Trustee'],
        friendship_status: 'is_friend',
        profile_semantics_managed: true,
        entity_links: { chapter: '/chapters/netherlands' },
        xprofile_groups: [
            {
                id: 1,
                name: 'Base',
                fields: [
                    ['function', 'Funkcja', 'Individual giving & communications lead'],
                    ['pronouns', 'Zaimki', 'she/her'],
                    ['country', 'Kraj', 'United Kingdom'],
                    ['chapter', 'Oddział', 'Dutch Chapter'],
                    ['organisation', 'Organizacja', "I'm not a member, I'm an invited guest"],
                    ['bio', 'O mnie', 'I run an interfaith circle in Leeds.'],
                ].map(([semantic_role, name, value], index) => ({
                    id: 30 + index,
                    semantic_role,
                    name,
                    type: 'textbox',
                    value,
                    raw_value: value,
                    is_required: false,
                })),
            },
        ],
    },
    'private-visitor': {
        id: 42,
        name: 'Private visitor',
        slug: 'private-visitor',
        avatar: '',
        account_email: 'private-account@example.test',
        email: 'private-account@example.test',
        friendship_status: 'not_friends',
        xprofile_groups: [{ id: 1, name: 'Base', fields: [] }],
    },
};

const installMemberProfileApiFixture = (middlewares: ViteDevServer['middlewares']) => {
    middlewares.use((request, response, next) => {
        const url = new URL(request.url || '/', 'http://127.0.0.1');
        if (url.pathname === '/member-photo.svg') {
            response.setHeader('Content-Type', 'image/svg+xml');
            response.end(
                '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="#c9b79c"/><circle cx="5" cy="4" r="2" fill="#5b4636"/><path d="M1 10a4 4 0 0 1 8 0Z" fill="#5b4636"/></svg>',
            );
            return;
        }
        const memberMatch = url.pathname.match(/^\/wp-json\/iarf\/v1\/members\/([a-z-]+)$/);
        if (
            request.method === 'GET' &&
            memberMatch &&
            Object.hasOwn(memberProfileFixtures, memberMatch[1])
        ) {
            response.setHeader('Content-Type', 'application/json');
            response.end(
                JSON.stringify((memberProfileFixtures as Record<string, unknown>)[memberMatch[1]]),
            );
            return;
        }
        if (
            request.method === 'GET' &&
            (url.pathname === '/wp-json/iarf/v1/members/me/group-invites' ||
                url.pathname === '/wp-json/iarf/v1/members/me/topic-invitations')
        ) {
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify([]));
            return;
        }
        next();
    });
};

const memberProfileApiFixture = () => ({
    name: 'member-profile-api-fixture',
    configureServer(server: ViteDevServer) {
        installMemberProfileApiFixture(server.middlewares);
    },
    configurePreviewServer(server: PreviewServer) {
        installMemberProfileApiFixture(server.middlewares);
    },
});

// The Network reads WordPress's i18n singleton from window.wp, which production always provides.
// Every harness page gets the English fallback first; a page that sets its own window.wp keeps it.
const wpI18nFallbackFixture = (): Plugin => {
    const fallbackPath = fileURLToPath(new URL('./harness/wp-i18n-fallback.js', import.meta.url));
    return {
        name: 'wp-i18n-fallback',
        transformIndexHtml: {
            order: 'pre',
            handler: () => [
                {
                    tag: 'script',
                    injectTo: 'head-prepend',
                    children: readFileSync(fallbackPath, 'utf8'),
                },
            ],
        },
    };
};

const e2eRoot = path.dirname(fileURLToPath(import.meta.url));
const frontendRoot = path.resolve(e2eRoot, '..');
const networkRoot = path.resolve(frontendRoot, '..');
const defaultLibraryRoot = path.resolve(networkRoot, '..', 'free_library_typescript');
const libraryRoot = path.resolve(process.env.IARF_FREE_LIBRARY_ROOT || defaultLibraryRoot);
const networkOnly = process.env.IARF_E2E_NETWORK_ONLY === '1';
const libraryPlayer = path.join(libraryRoot, 'src', 'components', 'item-view', 'VideoPlayer.tsx');

if (!networkOnly && !existsSync(libraryPlayer)) {
    throw new Error(
        `Library checkout not found at ${libraryRoot}. Set IARF_FREE_LIBRARY_ROOT to its absolute path.`,
    );
}

export default defineConfig({
    root: path.join(e2eRoot, 'harness'),
    plugins: [
        notificationApiFixture(),
        personalCalendarApiFixture(),
        memberMeetingsApiFixture(),
        memberProfileApiFixture(),
        wpI18nFallbackFixture(),
        tailwindcss(),
        react(),
    ],
    resolve: {
        alias: {
            '@': path.join(frontendRoot, 'src'),
            '@free-library': libraryRoot,
            // The two applications use React 19 and WordPress' React 18 facade in
            // production. The harness intentionally deduplicates them to one runtime
            // while retaining the applications' real hooks and components.
            react: path.join(frontendRoot, 'node_modules', 'react'),
            'react-dom': path.join(frontendRoot, 'node_modules', 'react-dom'),
            '@wordpress/api-fetch': path.join(
                libraryRoot,
                'node_modules',
                '@wordpress',
                'api-fetch',
            ),
            '@wordpress/element': path.join(libraryRoot, 'node_modules', '@wordpress', 'element'),
            '@wordpress/i18n': path.join(libraryRoot, 'node_modules', '@wordpress', 'i18n'),
        },
        dedupe: ['react', 'react-dom'],
    },
    server: {
        fs: {
            allow: [networkRoot, libraryRoot],
        },
    },
    preview: {
        host: '127.0.0.1',
        port: 4187,
        strictPort: true,
    },
    build: {
        outDir: path.join(e2eRoot, networkOnly ? 'reliability-dist' : 'dist'),
        emptyOutDir: true,
        rolldownOptions: {
            input: networkOnly
                ? {
                      lms: path.join(e2eRoot, 'harness', 'lms.html'),
                      sidebarPerformance: path.join(e2eRoot, 'harness', 'sidebar-performance.html'),
                      pushReconciliation: path.join(e2eRoot, 'harness', 'push-reconciliation.html'),
                      translations: path.join(e2eRoot, 'harness', 'translations.html'),
                  }
                : {
                      lms: path.join(e2eRoot, 'harness', 'lms.html'),
                      lmsMediaDelivery: path.join(e2eRoot, 'harness', 'lms-media-delivery.html'),
                      activityShare: path.join(e2eRoot, 'harness', 'activity-share.html'),
                      activityReply: path.join(e2eRoot, 'harness', 'activity-reply.html'),
                      lmsYoutubeMetadata: path.join(
                          e2eRoot,
                          'harness',
                          'lms-youtube-metadata.html',
                      ),
                      library: path.join(e2eRoot, 'harness', 'library.html'),
                      libraryActivityGroup: path.join(
                          e2eRoot,
                          'harness',
                          'library-activity-group.html',
                      ),
                      localTime: path.join(e2eRoot, 'harness', 'local-time.html'),
                      responsiveNavigation: path.join(
                          e2eRoot,
                          'harness',
                          'responsive-navigation.html',
                      ),
                      timezoneCombobox: path.join(e2eRoot, 'harness', 'timezone-combobox.html'),
                      routeLoadingApp: path.join(e2eRoot, 'harness', 'route-loading-app.html'),
                      universalActions: path.join(e2eRoot, 'harness', 'universal-actions.html'),
                      personalCalendar: path.join(e2eRoot, 'harness', 'personal-calendar.html'),
                      memberMeetings: path.join(e2eRoot, 'harness', 'member-meetings.html'),
                      memberProfile: path.join(e2eRoot, 'harness', 'member-profile.html'),
                      notifications: path.join(e2eRoot, 'harness', 'notifications.html'),
                      sidebarPerformance: path.join(e2eRoot, 'harness', 'sidebar-performance.html'),
                      pushReconciliation: path.join(e2eRoot, 'harness', 'push-reconciliation.html'),
                      mediaLightbox: path.join(e2eRoot, 'harness', 'media-lightbox.html'),
                      translations: path.join(e2eRoot, 'harness', 'translations.html'),
                  },
        },
    },
});
