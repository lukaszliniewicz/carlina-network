import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let dom, root, container, GroupEvents, getCalendarEventForLink, queryClient;
const originalTimezone = process.env.TZ;
const originalDate = globalThis.Date;
const nodeSetTimeout = globalThis.setTimeout;
const tick = (ms = 30) => new Promise((resolve) => nodeSetTimeout(resolve, ms));

/** MySQL UTC transport strings, as the calendar REST responses return them. */
const mysqlUtc = (date) => date.toISOString().replace('T', ' ').slice(0, 19);
const dayUtc = (date) => date.toISOString().slice(0, 10);
const tokyoToday = () => dayUtc(new Date(Date.now() + 9 * 3600000));
const timedStart = new Date(Date.now() + 7 * 86400000);
timedStart.setUTCHours(14, 30, 0, 0);
const timeOfTimedEvent = (timeZone) =>
    new Intl.DateTimeFormat('en-GB', {
        timeZone,
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(timedStart);
const allDayDate = () => dayUtc(new Date(Date.now() + 10 * 86400000));

const fixtureEvents = () => {
    const now = Date.now();
    const timedEnd = new Date(timedStart.getTime() + 90 * 60000);
    const date = allDayDate();
    return [
        {
            id: 1,
            title: 'Timed event',
            description: '',
            start_date: mysqlUtc(timedStart),
            end_date: mysqlUtc(timedEnd),
            event_timezone: 'America/New_York',
            all_day: 0,
        },
        {
            id: 2,
            title: 'Running event',
            description: '',
            start_date: mysqlUtc(new Date(now - 3600000)),
            end_date: mysqlUtc(new Date(now + 3600000)),
            event_timezone: 'UTC',
            all_day: 0,
        },
        {
            id: 3,
            title: 'All-day event',
            description: '',
            // As the save stores it: from midnight to 23:59 in the event's zone (UTC+9), in UTC.
            start_date: mysqlUtc(new Date(`${date}T00:00:00+09:00`)),
            end_date: mysqlUtc(new Date(`${date}T23:59:00+09:00`)),
            event_timezone: 'Asia/Tokyo',
            all_day: 1,
        },
        {
            id: 4,
            title: 'All day today',
            description: '',
            start_date: mysqlUtc(new Date(`${tokyoToday()}T00:00:00+09:00`)),
            end_date: mysqlUtc(new Date(`${tokyoToday()}T00:00:00+09:00`)),
            event_timezone: 'Asia/Tokyo',
            all_day: 1,
        },
    ];
};

/** A FullCalendar stand-in that applies the same parsing rules for explicit zones and all-day dates. */
const CalendarFixture = `
import React from 'react';
export default function FullCalendar({ events, timeZone, datesSet }) {
    React.useEffect(() => {
        datesSet?.(window.__visibleRange ?? { startStr: '2026-12-01T00:00:00Z', endStr: '2027-01-01T00:00:00Z' });
    }, []);
    window.__calendar = { events, timeZone };
    return React.createElement('div', { 'data-testid': 'calendar' }, events.map((event) => {
        const zone = timeZone === 'local' ? undefined : timeZone;
        if (event.allDay) {
            return React.createElement('div', {
                key: event.id,
                'data-event-day': event.start + ' to ' + event.end,
                'data-event-title': event.title,
                'data-all-day': '1',
            }, event.title);
        }
        const start = String(event.start);
        const time = /(?:z|[+-]\\d{2}:?\\d{2})$/i.test(start)
            ? new Intl.DateTimeFormat('en-GB', {
                timeZone: zone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
              }).format(new Date(start))
            : start.slice(11, 16);
        return React.createElement('div', {
            key: event.id,
            'data-event-time': time,
            'data-event-title': event.title,
        }, event.title);
    }));
}
`;

before(async () => {
    // The query cache keeps entries for up to 20 minutes; those timers must not hold the test process open.
    globalThis.setTimeout = (callback, delay, ...args) => {
        const timer = nodeSetTimeout(callback, delay, ...args);
        if (delay > 60000) timer.unref?.();
        return timer;
    };
    process.env.TZ = 'Asia/Kolkata';
    dom = new JSDOM('<html lang="en-GB"><body><div id="root"></div></body></html>', {
        url: 'https://network.invalid/network/groups/trustees/events',
        locale: 'en-GB',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = { root: '/wp-json/', localeContext: { htmlLang: 'en-GB' } };
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    dom.window.HTMLElement.prototype.attachEvent = () => {};
    Object.defineProperties(globalThis, {
        window: { configurable: true, writable: true, value: dom.window },
        document: { configurable: true, writable: true, value: dom.window.document },
        // A dialog closing checks what it was opened over, so the element classes must exist too.
        HTMLElement: { configurable: true, writable: true, value: dom.window.HTMLElement },
        Element: { configurable: true, writable: true, value: dom.window.Element },
        navigator: {
            configurable: true,
            writable: true,
            value: { language: 'en-GB', languages: ['en-GB'] },
        },
        IS_REACT_ACT_ENVIRONMENT: { configurable: true, writable: true, value: true },
    });
    dom.window.__rawEvents = fixtureEvents();
    dom.window.__apiGet = () => ({ data: dom.window.__rawEvents });

    const fixtures = {
        '@/api': `
            export * from '@/api/index.ts';
            export { default } from '@/api/client.ts';
            export { getGroupEvents } from '@/api/events.ts';
        `,
        '@/shared/feedback': `
            export const toast = { message: () => {}, error: () => {}, success: () => {} };
            export const confirmDialog = async () => true;
            export const promptDialog = async () => null;
        `,
        '@/shared/components/Icon': `export default function Icon() { return null; }`,
        '@/shared/components/ProductState': `export default function ProductState() { return null; }`,
        '@/shared/calendar/networkCalendarTheme': `export default {};`,
        '@fullcalendar/react': CalendarFixture,
        '@fullcalendar/react/daygrid': `export default {};`,
        '@fullcalendar/react/list': `export default {};`,
        '@fullcalendar/react/timegrid': `export default {};`,
        '@fullcalendar/react/interaction': `export default {};`,
        'react-router': `
            import React from 'react';
            export const useOutletContext = () => ({
                group: window.__group || { id: 7, name: 'Trustees', user_status: {} },
            });
            export const useSearchParams = () => [new URLSearchParams(window.__search || ''), () => {}];
            export const useLocation = () => ({ pathname: '/network/groups/trustees/events' });
        `,
    };

    const compiled = await build({
        stdin: {
            contents: `export { default } from './src/features/groups/pages/GroupEvents.tsx';\nexport { getCalendarEventForLink } from './src/api/events.ts';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        outdir: 'fixture-out',
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'group-events-fixtures',
                setup(builder) {
                    builder.onResolve({ filter: /^\.\/client$/ }, (args) =>
                        args.importer.endsWith('/src/api/events.ts')
                            ? { path: 'events-client', namespace: 'fixture:events-client' }
                            : undefined,
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'fixture:events-client' }, () => ({
                        loader: 'js',
                        contents: `export const UPLOAD_REQUEST_TIMEOUT_MS = 0; export default { get: async (url, config) => window.__apiGet(url, config) };`,
                    }));
                    for (const [filter, contents] of Object.entries(fixtures)) {
                        const namespace = `fixture:${filter}`;
                        builder.onResolve(
                            {
                                filter: new RegExp(
                                    '^' + filter.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$',
                                ),
                            },
                            () => ({
                                path: filter,
                                namespace,
                            }),
                        );
                        builder.onLoad({ filter: /.*/, namespace }, () => ({
                            loader: 'js',
                            contents,
                        }));
                    }
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    GroupEvents = module.exports.default;
    getCalendarEventForLink = module.exports.getCalendarEventForLink;
    container = dom.window.document.getElementById('root');
    root = createRoot(container);
});

after(async () => {
    // Unmount inside act, then let React's queued work finish while window still exists.
    await act(async () => {
        root?.unmount();
    });
    queryClient?.clear();
    await tick();
    dom?.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.HTMLElement;
    delete globalThis.Element;
    delete globalThis.navigator;
    delete globalThis.IS_REACT_ACT_ENVIRONMENT;
    globalThis.Date = originalDate;
    process.env.TZ = originalTimezone;
    globalThis.setTimeout = nodeSetTimeout;
});

const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');

const renderApp = async (waitForText = 'Upcoming Events') => {
    // Cleared clients stop their cache timers, which would otherwise keep the test process alive.
    queryClient?.clear();
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient = client;
    // A fresh root per render, so the state of one test does not carry into the next.
    root.unmount();
    root = createRoot(container);
    await act(() =>
        root.render(
            React.createElement(QueryClientProvider, { client }, React.createElement(GroupEvents)),
        ),
    );
    for (
        let attempt = 0;
        attempt < 30 && !container.textContent?.includes(waitForText);
        attempt++
    ) {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 20));
        });
    }
};

const clickButton = async (label) => {
    const button = Array.from(container.querySelectorAll('button')).find(
        (item) => item.textContent?.trim() === label,
    );
    assert.ok(button, `button ${label} is rendered`);
    await act(() => button.click());
};

const waitUntil = async (condition, message) => {
    for (let attempt = 0; attempt < 50 && !condition(); attempt++) {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 20));
        });
    }
    assert.ok(condition(), message);
};

test('group events use UTC transport dates in the list, calendar view and upcoming split', async () => {
    await renderApp();

    const text = container.textContent || '';
    assert.match(text, /20:00/, 'the list shows the UTC event at 20:00 in Asia/Kolkata');

    const sectionText = (heading) => {
        const node = Array.from(container.querySelectorAll('h3')).find(
            (item) => item.textContent?.trim() === heading,
        );
        assert.ok(node, `${heading} section is rendered`);
        const parent = node.parentElement?.parentElement;
        return parent?.textContent || '';
    };
    assert.match(sectionText('Upcoming Events'), /Timed event/);
    assert.match(
        sectionText('Upcoming Events'),
        /Running event/,
        'an event still in progress remains upcoming until it ends',
    );
    assert.match(sectionText('Upcoming Events'), /All day today/);

    await clickButton('Calendar');
    await waitUntil(
        () => dom.window.__calendar?.events?.length > 0,
        'the calendar shows its events',
    );
    let calendar = dom.window.__calendar;
    assert.equal(calendar.timeZone, 'local');
    const timed = calendar.events.find((event) => event.title === 'Timed event');
    assert.match(timed.start, /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/);
    assert.equal(
        container
            .querySelector('[data-event-title="Timed event"]')
            ?.getAttribute('data-event-time'),
        '20:00',
        'the calendar view shows the same hour as the list',
    );

    const select = container.querySelector('select');
    assert.ok(select);
    await act(() => {
        select.value = 'Europe/Warsaw';
        select.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    });
    calendar = dom.window.__calendar;
    assert.equal(calendar.timeZone, 'Europe/Warsaw');
    assert.equal(
        container
            .querySelector('[data-event-title="Timed event"]')
            ?.getAttribute('data-event-time'),
        timeOfTimedEvent('Europe/Warsaw'),
        'the calendar view follows the selected timezone',
    );

    const allDay = calendar.events.find((event) => event.title === 'All-day event');
    assert.equal(allDay.allDay, true);
    assert.equal(
        container
            .querySelector('[data-event-title="All-day event"]')
            ?.getAttribute('data-event-day'),
        `${allDayDate()} to ${dayUtc(new Date(Date.parse(allDayDate()) + 86400000))}`,
        'the all-day event covers its own day and no other',
    );

    await act(() => {
        select.value = 'event';
        select.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    });
    assert.equal(
        container
            .querySelector('[data-event-title="Timed event"]')
            ?.getAttribute('data-event-time'),
        timeOfTimedEvent('America/New_York'),
        'in event time each event shows its own local time',
    );
});

test('all-day events keep their day in the list and on the cards, whatever zone is chosen', async () => {
    const select = container.querySelector('select');
    for (const view of ['List', 'Cards']) {
        await clickButton(view);
        for (const zone of ['local', 'America/New_York', 'UTC']) {
            await act(() => {
                select.value = zone;
                select.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
            });
            const title = Array.from(container.querySelectorAll('h3, h4')).find(
                (item) => item.textContent?.trim() === 'All-day event',
            );
            const entry = title?.closest('.event-card, .cursor-pointer');
            const day = entry
                ?.querySelector('.event-card-date-day, .text-2xl')
                ?.textContent?.trim();
            assert.equal(day, String(Number(allDayDate().slice(8))), `${view}, ${zone}`);
            assert.match(entry.textContent, /All day/);
            assert.doesNotMatch(entry.textContent, /\d\d:\d\d/);
        }
    }
});

const buttonNamed = (label) =>
    Array.from(container.querySelectorAll('button')).find(
        (item) => item.textContent?.trim() === label,
    );
const documentText = () => dom.window.document.body.textContent || '';
const eventLinks = () => container.querySelectorAll('a[href^="?event_id="]').length;
const pastGathering = {
    id: 2000,
    title: 'Past gathering',
    description: '',
    start_date: mysqlUtc(new Date(Date.now() - 5 * 86400000)),
    end_date: mysqlUtc(new Date(Date.now() - 5 * 86400000 + 3600000)),
    event_timezone: 'UTC',
    all_day: 0,
};
const restoreApi = () => {
    dom.window.__apiGet = () => ({ data: dom.window.__rawEvents });
    dom.window.__group = undefined;
    dom.window.__search = '';
    dom.window.__visibleRange = undefined;
};

test('the list asks for upcoming events a page at a time, and past events only once opened', async () => {
    const requests = [];
    const upcomingEvent = (number) => ({
        id: 1000 + number,
        title: `Upcoming ${number}`,
        description: '',
        start_date: mysqlUtc(new Date(Date.now() + number * 3600000)),
        end_date: mysqlUtc(new Date(Date.now() + number * 3600000 + 1800000)),
        event_timezone: 'UTC',
        all_day: 0,
    });
    dom.window.__apiGet = (url, config) => {
        const params = config?.params ?? {};
        if (url !== 'iarf-cal/v1/events') return { data: [] };
        requests.push(params);
        if (params.upcoming === true) {
            const first = params.page === 1 ? 1 : 101;
            const count = params.page === 1 ? 100 : 2;
            return {
                data: Array.from({ length: count }, (_, index) => upcomingEvent(first + index)),
            };
        }
        if (params.upcoming === false) return { data: [pastGathering] };
        return { data: [] };
    };
    try {
        await renderApp();
        const first = requests.find((params) => params.upcoming === true);
        assert.deepEqual(
            [first.page, first.per_page, first.order, first.working_group],
            [1, 100, 'ASC', 7],
            'the first page asks for the soonest 100 events of the group',
        );
        await waitUntil(() => eventLinks() === 100, 'the first page of 100 events is listed');
        assert.ok(
            !requests.some((params) => params.upcoming === false),
            'past events are not asked for until they are opened',
        );
        await clickButton('Show later events');
        await waitUntil(() => eventLinks() === 102, 'the next page is added to the list');
        assert.equal(
            buttonNamed('Show later events'),
            undefined,
            'a short page offers no further page',
        );
        await clickButton('Past Events');
        await waitUntil(() => container.textContent.includes('Past gathering'), 'past events open');
        const past = requests.find((params) => params.upcoming === false);
        assert.deepEqual(
            [past.order, past.page],
            ['DESC', 1],
            'past events are asked newest first',
        );
    } finally {
        restoreApi();
    }
});

test('a group with nothing coming up says so, offers Add Event to editors and keeps past events behind a button', async () => {
    dom.window.__group = { id: 7, name: 'Trustees', user_status: { is_admin: true } };
    dom.window.__apiGet = (url, config) => {
        if (url !== 'iarf-cal/v1/events') return { data: [] };
        return { data: config?.params?.upcoming === false ? [pastGathering] : [] };
    };
    try {
        await renderApp('No upcoming events');
        assert.match(container.textContent, /No upcoming events/);
        assert.doesNotMatch(
            container.textContent,
            /Upcoming Events/,
            'no section heading without events',
        );
        const addButtons = Array.from(container.querySelectorAll('button')).filter(
            (item) => item.textContent?.trim() === 'Add Event',
        );
        assert.equal(addButtons.length, 2, 'the header and the empty list both offer Add Event');
        assert.doesNotMatch(
            container.textContent,
            /Past gathering/,
            'past events stay closed at first',
        );
        await clickButton('Past Events');
        await waitUntil(() => container.textContent.includes('Past gathering'), 'past events open');
    } finally {
        restoreApi();
    }
});

test('an address to a session resolves to the session as its parent lists it', async () => {
    const start = mysqlUtc(new Date(Date.now() + 3 * 86400000));
    const end = mysqlUtc(new Date(Date.now() + 3 * 86400000 + 3600000));
    const sessionRow = {
        id: 7,
        title: 'Session one',
        description: '',
        event_type: 'session',
        parent_id: 5,
        start_date: start,
        end_date: end,
        event_timezone: 'UTC',
        all_day: 0,
        location_type: 'online',
    };
    const parentRow = {
        id: 5,
        title: 'Series',
        description: '',
        event_type: 'parent',
        recurrence_id: null,
        start_date: start,
        end_date: end,
        event_timezone: 'UTC',
        all_day: 0,
        sessions: [{ ...sessionRow, online_link: 'https://join.example.org/room-7' }],
    };
    const requested = [];
    dom.window.__apiGet = (url) => {
        if (url.startsWith('iarf-cal/v1/events/')) requested.push(url);
        if (url === 'iarf-cal/v1/events/7') return { data: sessionRow };
        if (url === 'iarf-cal/v1/events/5') return { data: parentRow };
        return { data: [] };
    };
    try {
        const session = await getCalendarEventForLink(7);
        assert.deepEqual(requested, ['iarf-cal/v1/events/7', 'iarf-cal/v1/events/5']);
        assert.equal(session.event_type, 'session');
        assert.equal(session.title, 'Session one');
        assert.equal(
            session.online_link,
            'https://join.example.org/room-7',
            'the session carries the join link that its parent gives it',
        );
    } finally {
        restoreApi();
    }
});

test('an address to an event opens its details', async () => {
    dom.window.__search = 'event_id=5';
    dom.window.__apiGet = (url) => {
        if (url === 'iarf-cal/v1/events/5') {
            return {
                data: {
                    id: 5,
                    title: 'Series opened by address',
                    description: '',
                    event_type: 'parent',
                    recurrence_id: null,
                    start_date: mysqlUtc(new Date(Date.now() + 3 * 86400000)),
                    end_date: mysqlUtc(new Date(Date.now() + 3 * 86400000 + 3600000)),
                    event_timezone: 'UTC',
                    all_day: 0,
                    sessions: [],
                },
            };
        }
        return { data: [] };
    };
    try {
        await renderApp('No upcoming events');
        await waitUntil(
            () => documentText().includes('Series opened by address'),
            'the event named by the address opens',
        );
    } finally {
        restoreApi();
    }
});

test('the calendar asks for the days it shows and for the events that run into them', async () => {
    const requests = [];
    dom.window.__visibleRange = {
        startStr: '2026-12-01T00:00:00Z',
        endStr: '2027-01-01T00:00:00Z',
    };
    dom.window.__apiGet = (url, config) => {
        if (url === 'iarf-cal/v1/events') requests.push(config?.params ?? {});
        return { data: [] };
    };
    try {
        await renderApp('No upcoming events');
        await clickButton('Calendar');
        await waitUntil(
            () => requests.some((params) => params.end_date_after),
            'the calendar asks for its days',
        );
        const days = requests.find((params) => params.end_date_after);
        assert.deepEqual(
            [days.end_date_after, days.start_date_before, days.per_page, days.upcoming],
            ['2026-11-30', '2027-01-02', 100, undefined],
            'the view is asked for with a day either side, and without the upcoming filter',
        );
    } finally {
        restoreApi();
    }
});
