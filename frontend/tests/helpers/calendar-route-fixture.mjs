import { wpI18nStubScript } from './wp-i18n-stub.mjs';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { collectStaticAssets } from '../../scripts/bundle-report.mjs';

export const fixtureVersion = 'calendar-routes-v2';
export async function startCalendarRouteFixture(dist, calendarBuild) {
    const manifestBytes = await readFile(path.join(dist, '.vite/manifest.json'));
    const manifest = JSON.parse(manifestBytes);
    const styles = collectStaticAssets(manifest, 'index.html').css;
    const servedAssets = new Map();
    const now = new Date();
    const base = Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), 1, 12);
    const mysql = (offset) =>
        new Date(base + offset * 86400000).toISOString().slice(0, 19).replace('T', ' ');
    const events = Array.from({ length: 20 }, (_, index) => ({
        id: index + 1,
        title: `Calendar fixture ${index + 1}`,
        description: 'Representative inert event',
        start_date: mysql(index),
        end_date: mysql(index),
        event_timezone: 'UTC',
        all_day: 0,
        event_type: 'single',
        status: 'approved',
        event_url: `/events/${index + 1}`,
        working_group_id: 42,
        location_type: 'online',
        location_detail: '',
        category_name: 'Fixture',
        organisers: [],
        tags: [],
        sessions: [],
        cover_image_url: '',
        can_edit: false,
    }));
    events[1].all_day = 1;
    events[1].end_date = mysql(3);
    events[2].event_type = 'parent';
    events[2].end_date = mysql(5);
    events[2].sessions = [3, 5].map((offset, index) => ({
        id: 301 + index,
        title: `Session ${index + 1}`,
        start_date: mysql(offset),
        end_date: mysql(offset),
        event_timezone: 'UTC',
        all_day: 0,
    }));
    const items = events.map((event) => ({
        id: `event:${event.id}`,
        event_id: event.id,
        group_id: 42,
        course_id: 0,
        title: event.title,
        description: event.description,
        start: event.all_day
            ? event.start_date.slice(0, 10)
            : event.start_date.replace(' ', 'T') + 'Z',
        end: event.all_day
            ? new Date(Date.parse(event.end_date.replace(' ', 'T') + 'Z') + 86400000)
                  .toISOString()
                  .slice(0, 10)
            : event.end_date.replace(' ', 'T') + 'Z',
        allDay: Boolean(event.all_day),
        timezone: 'UTC',
        url: event.event_url,
        action_url: event.event_url,
        location: '',
        category: 'Fixture',
        saved: false,
        ics_uid: `fixture-${event.id}`,
        google_calendar_url: '',
        sources: ['calendar_event', 'group_event'],
        source_refs: [
            { type: 'calendar_event', id: event.id, label: 'Event', url: event.event_url },
        ],
        conflict_ids: [],
        conflict_count: 0,
        owner_actions: null,
        reminder_supported: false,
        notification_coverage: {
            timed: [],
            effective: [],
            announcement: null,
            deduplication: 'canonical_source_start_lead_channel',
        },
    }));
    const preferences = {
        schema_version: 1,
        revision: 1,
        timezone: 'UTC',
        conflict_warnings: false,
        reminder_defaults: { lead_minutes: 15, channels: ['in_app'] },
        default_view_id: '',
        views: [],
        updated_at: '',
    };
    const requests = [],
        violations = [];
    const member = {
        id: 7,
        name: 'Fixture member',
        slug: 'fixture',
        mention_name: 'fixture',
        avatar_urls: {},
        cover_url: '',
        xprofile: { groups: {} },
        friendship_status: 'not_friends',
        last_activity: '',
    };
    const fixtures = {
        '/wp-json/iarf/v1/members/fixture': member,
        '/wp-json/iarf/v1/members/me/group-invites': [],
        '/wp-json/iarf/v1/members/me/topic-invitations': [],
        '/wp-json/iarf/v1/sidebar/groups': [],
        '/wp-json/iarf/v1/messages/unread-count': { count: 0 },
        '/wp-json/iarf/v1/notifications/unread-count': { count: 0 },
        '/wp-json/iarf/v1/members/me/calendar': {
            items,
            meta: {
                preferences,
                timezone: 'UTC',
                from: '',
                to: '',
                counts: {
                    total: items.length,
                    group_event: items.length,
                    meeting: 0,
                    course: 0,
                    personal: 0,
                    task: 0,
                    saved: 0,
                },
                saved_event_ids: [],
                deduplication: 'calendar_event_id_or_source_reference',
                conflicts: { items: 0, pairs: 0, all_day_excluded: true },
                notification_deduplication: 'canonical_source_start_lead_channel',
            },
        },
        '/wp-json/buddypress/v1/groups': [
            {
                id: 42,
                slug: 'fixture',
                name: 'Fixture group',
                status: 'public',
                description: { rendered: 'Inert group events' },
                avatar_urls: {},
                user_status: { is_member: true },
                nav_items: [
                    { slug: 'home', name: 'Home', is_native: true },
                    {
                        slug: 'events',
                        name: 'Events',
                        is_native: false,
                        link: '/network/groups/fixture/events',
                    },
                ],
            },
        ],
        '/wp-json/iarf-cal/v1/events': events,
        '/wp-json/iarf-cal/v1/categories': [],
        '/wp-json/iarf-cal/v1/organisers': [],
    };
    const settings = {
        root: '/wp-json/',
        rest_url: '/wp-json/',
        base_path: '/',
        app_root: '/network',
        user_id: 7,
        user_slug: 'fixture',
        user_name: 'Fixture member',
        approval_status: 'approved',
        is_site_admin: false,
        is_lms_instructor: false,
        locale: 'en',
        initial_groups: [],
        capabilities: { actions: {} },
    };
    const legacySettings = {
        rest_url: '/wp-json/iarf-cal/v1/',
        rest_nonce: 'fixture',
        is_logged_in: true,
        user_id: 7,
        can_moderate: false,
        timezones: ['UTC'],
        saved_event_ids: [],
        organiser_types: [],
        event_page_size: 50,
        design_options: { first_day: 0, title_link_only: false, time_options: ['local', 'utc'] },
    };
    const server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://fixture');
            if (url.pathname.startsWith('/wp-json/'))
                requests.push({ method: request.method, path: url.pathname, search: url.search });
            response.setHeader(
                'Content-Security-Policy',
                "default-src 'self' data: blob:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self'; frame-src 'none'",
            );
            if (request.method === 'POST' && url.pathname === '/wp-json/iarf/v1/analytics/visit') {
                response.setHeader('Content-Type', 'application/json');
                response.end('{"success":true}');
                return;
            }
            if (request.method !== 'GET') {
                violations.push(`${request.method} ${url.pathname}`);
                response.writeHead(405).end();
                return;
            }
            let asset;
            if (url.pathname.startsWith('/assets/'))
                asset = path.join(dist, 'assets', path.basename(url.pathname));
            if (url.pathname.startsWith('/calendar-assets/'))
                asset = path.join(calendarBuild, path.basename(url.pathname));
            if (url.pathname === '/calendar-appearance.css')
                asset = path.resolve(calendarBuild, '../assets/css/iarf-cal-appearance.css');
            if (url.pathname === '/calendar-tokens.css')
                asset = path.resolve(calendarBuild, '../../../../appearance-v1/tokens.css');
            if (asset) {
                if (!servedAssets.has(url.pathname))
                    servedAssets.set(url.pathname, await readFile(asset));
                const body = servedAssets.get(url.pathname);
                response.setHeader(
                    'Content-Type',
                    asset.endsWith('.css') ? 'text/css' : 'text/javascript',
                );
                response.setHeader('Cache-Control', 'public,max-age=31536000,immutable');
                response.setHeader('Content-Encoding', 'gzip');
                response.end(gzipSync(body));
                return;
            }
            response.setHeader('Cache-Control', 'no-store');
            if (url.pathname.startsWith('/wp-json/')) {
                if (!Object.hasOwn(fixtures, url.pathname))
                    violations.push(`Unspecified API ${url.pathname}`);
                response.setHeader('Content-Type', 'application/json');
                let payload = fixtures[url.pathname] ?? {};
                if (url.pathname === '/wp-json/iarf/v1/members/me/calendar') {
                    const from = Date.parse(url.searchParams.get('from'));
                    const to = Date.parse(url.searchParams.get('to'));
                    const rangeItems = items.filter(
                        (item) =>
                            Date.parse(item.start) < to &&
                            Math.max(Date.parse(item.start), Date.parse(item.end)) >= from,
                    );
                    payload = {
                        items: rangeItems,
                        meta: {
                            ...payload.meta,
                            from: url.searchParams.get('from'),
                            to: url.searchParams.get('to'),
                            counts: {
                                ...payload.meta.counts,
                                total: rangeItems.length,
                                group_event: rangeItems.length,
                            },
                        },
                    };
                }
                response.end(JSON.stringify(payload));
                return;
            }
            const embedded = url.pathname.includes('/groups/fixture/events');
            const controls = `<button class="iarf-cal-view-btn" data-view="cards">Event cards</button><button class="iarf-cal-view-btn" data-view="calendar">Event calendar</button>`;
            const content = `<div id="buddypress"><section class="iarf-cal-container iarf-cal-root iarf-plugin iarf-plugin--calendar" data-iarf-product="calendar" data-iarf-appearance="v1" data-atts='{"view":"cards","working_group":"42","show_past_events":false}'><div class="iarf-cal-view-selector">${controls}</div><div class="iarf-cal-loading"></div><div class="iarf-cal-content"></div></section></div>`;
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="/${file}">`).join('')}${embedded ? '<link rel="stylesheet" href="/calendar-tokens.css"><link rel="stylesheet" href="/calendar-assets/index.css"><link rel="stylesheet" href="/calendar-appearance.css">' : ''}</head><body class="iarf-app-page has-app-sidebar"><main class="content-area"><div class="site-main">${embedded ? content : ''}<div id="iarf-network-app-root"></div></div></main><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};window.iarf_cal_data=${JSON.stringify(legacySettings)};</script><script type="module" src="/${manifest['index.html'].file}"></script>${embedded ? '<script defer src="/calendar-assets/index.js"></script>' : ''}</body></html>`,
            );
        } catch (error) {
            violations.push(String(error));
            response.writeHead(500).end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    return {
        origin: `http://127.0.0.1:${server.address().port}`,
        manifest,
        manifestBytes,
        servedAssets,
        requests,
        violations,
        base: new Date(base).toISOString(),
        expected: { native: 20, embedded: 21 },
        close: () => new Promise((resolve) => server.close(resolve)),
    };
}
