import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { defineConfig, type Plugin } from 'vite';
import {
    attentionPollFixture,
    calledPollFixture,
    completedPollFixture,
    notRequestedPollFixture,
    schedulingPollFixture,
} from './fixtures/scheduling-poll.ts';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const networkRoot = path.resolve(frontendRoot, '..');

// A Network-only fixture: no sibling Library checkout or IARF theme is required.
const bootstrapFixture = (): Plugin => ({
    name: 'appearance-bootstrap-fixture',
    configureServer(server) {
        server.middlewares.use((request, response, next) => {
            const route = request.url?.split('?')[0];
            if (
                route === '/appearance-meetings.html' &&
                request.url?.includes('clipboard=blocked')
            ) {
                response.setHeader('Permissions-Policy', 'clipboard-write=()');
            }
            // Read-only synthetic responses for manual local settings/Browse review.
            if (route?.startsWith('/wp-json/')) {
                response.setHeader('Content-Type', 'application/json');
                if (request.method !== 'GET') {
                    response.statusCode = 405;
                    response.end(JSON.stringify({ message: 'Read-only appearance fixture' }));
                    return;
                }
                const fixtures: Record<string, unknown> = {
                    '/wp-json/iarf-polls/v1/polls/90': schedulingPollFixture,
                    '/wp-json/iarf-polls/v1/polls/91': calledPollFixture,
                    '/wp-json/iarf-polls/v1/polls/92': attentionPollFixture,
                    '/wp-json/iarf-polls/v1/polls/93': completedPollFixture,
                    '/wp-json/iarf-polls/v1/polls/94': notRequestedPollFixture,
                    '/wp-json/iarf-lms/v1/settings': {
                        partner_learning_status: 'unconfigured',
                        partner_learning_enabled: false,
                        localization_migration_ready: false,
                    },
                    '/wp-json/iarf-lms/v1/courses': [
                        {
                            id: 101,
                            title: 'Synthetic course: Learning together',
                            status: 'published',
                            next_session_id: 201,
                            next_session_title: 'A shared discussion',
                            next_session_time: '2030-10-23T08:00:00Z',
                            catalogue_group_override: 'auto',
                        },
                    ],
                    '/wp-json/iarf/v1/settings': { forum_themes: [] },
                    '/wp-json/iarf/v1/attendance/meeting/72': {
                        kind: 'meeting',
                        id: 72,
                        start_at: '2027-09-03T08:30:00+00:00',
                        open: true,
                        can_answer: true,
                        answer: 'yes',
                        earlier_answer: null,
                        counts: { yes: 2, maybe: 0, no: 1 },
                        waiting: 4,
                        people: [
                            { user_id: 1, name: 'Ada Example', avatar: '', answer: 'yes' },
                            { user_id: 2, name: 'Ben Example', avatar: '', answer: 'yes' },
                            { user_id: 3, name: 'Cara Example', avatar: '', answer: 'no' },
                        ],
                    },
                    '/wp-json/iarf/v1/admin/stats/prefs': [],
                    '/wp-json/iarf/v1/admin/stats/settings': {
                        raw_retention_days: 90,
                        min_raw_retention_days: 30,
                        max_raw_retention_days: 3650,
                    },
                    '/wp-json/iarf/v1/admin/stats/overview': {
                        totals: {
                            total_registered: 291,
                            active_users: 58,
                            items_viewed: 791,
                            post_global: 12,
                            post_group: 2,
                            comment: 48,
                        },
                        chart: [],
                        periods: {
                            week: [
                                {
                                    start: '2026-08-28',
                                    end: '2026-08-30',
                                    active_users: 12,
                                    items_viewed: 81,
                                    post_global: 2,
                                    post_group: 0,
                                    comment: 8,
                                },
                                {
                                    start: '2026-08-31',
                                    end: '2026-09-06',
                                    active_users: 23,
                                    items_viewed: 180,
                                    post_global: 3,
                                    post_group: 1,
                                    comment: 11,
                                },
                                {
                                    start: '2026-09-07',
                                    end: '2026-09-13',
                                    active_users: 30,
                                    items_viewed: 210,
                                    post_global: 3,
                                    post_group: 0,
                                    comment: 14,
                                },
                                {
                                    start: '2026-09-14',
                                    end: '2026-09-20',
                                    active_users: 27,
                                    items_viewed: 150,
                                    post_global: 2,
                                    post_group: 0,
                                    comment: 7,
                                },
                                {
                                    start: '2026-09-21',
                                    end: '2026-09-27',
                                    active_users: 34,
                                    items_viewed: 170,
                                    post_global: 2,
                                    post_group: 1,
                                    comment: 8,
                                },
                            ],
                            month: [
                                {
                                    start: '2026-08-28',
                                    end: '2026-08-31',
                                    active_users: 12,
                                    items_viewed: 81,
                                    post_global: 2,
                                    post_group: 0,
                                    comment: 8,
                                },
                                {
                                    start: '2026-09-01',
                                    end: '2026-09-27',
                                    active_users: 52,
                                    items_viewed: 710,
                                    post_global: 10,
                                    post_group: 2,
                                    comment: 40,
                                },
                            ],
                        },
                        top_searches: [
                            { term: 'freedom', count: 12 },
                            { term: 'community', count: 8 },
                        ],
                    },
                    '/wp-json/iarf/v1/admin/stats/demographics': {
                        demographics: [
                            {
                                field_key: 'country',
                                label: 'Country',
                                values: [
                                    { value: 'JP', label: 'Japan', count: 80 },
                                    { value: 'US', label: 'United States', count: 40 },
                                    { value: 'NL', label: 'Netherlands', count: 23 },
                                ],
                            },
                        ],
                        digests: [],
                    },
                };
                response.end(JSON.stringify(fixtures[route] ?? []));
                return;
            }
            // Optional cross-product checks use explicit checkouts, never a runtime dependency.
            const library = process.env.IARF_FREE_LIBRARY_ROOT;
            const theme = process.env.IARF_THEME_ROOT;
            if (route === '/group-page-appearance.html') {
                response.setHeader('Content-Type', 'text/html');
                response.end(
                    execFileSync('php', [
                        path.join(networkRoot, 'tests/fixtures/group-page-appearance.php'),
                    ]),
                );
                return;
            }
            if (route === '/activity-cards.json' && library) {
                response.setHeader('Content-Type', 'application/json');
                response.end(
                    execFileSync('php', [
                        path.join(library, 'tests/fixtures/activity-appearance.php'),
                    ]),
                );
                return;
            }
            if (route === '/library-activity.css' && library) {
                response.setHeader('Content-Type', 'text/css');
                response.end(
                    readFileSync(
                        path.join(library, 'free-library/assets/css/free-library-activity.css'),
                    ),
                );
                return;
            }
            if (route === '/theme.css' && theme) {
                response.setHeader('Content-Type', 'text/css');
                response.end(readFileSync(path.join(theme, 'assets/build/index.css')));
                return;
            }
            if (route !== '/appearance-bootstrap.js') return next();
            response.setHeader('Content-Type', 'text/javascript');
            response.end(
                readFileSync(
                    path.join(
                        networkRoot,
                        'wp-content/plugins/iarf-network/inc/appearance-v1/bootstrap.js',
                    ),
                ),
            );
        });
    },
});

export default defineConfig({
    root: path.join(frontendRoot, 'e2e/harness'),
    cacheDir: path.join(frontendRoot, 'node_modules/.vite-appearance'),
    plugins: [bootstrapFixture(), tailwindcss(), react()],
    optimizeDeps: { entries: ['appearance-meetings.html', 'appearance-controls.html'] },
    resolve: { alias: { '@': path.join(frontendRoot, 'src') } },
    server: { fs: { allow: [networkRoot] } },
});
