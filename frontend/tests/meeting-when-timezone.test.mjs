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
const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let dom, root, container, MeetingDetailModal, queryClient;

const meeting = {
    id: 42,
    title: 'Trustees call',
    start_at: '2026-10-10 14:30:00',
    timezone: 'America/New_York',
    duration_minutes: 60,
    status: 'scheduled',
    calendar_category_id: 0,
};

const fixtures = {
    '@/api': `
        export const downloadMeetingIcs = () => {};
        export const getCalCategories = async () => [];
        export const getGroupSettings = async () => ({});
        export const getMeetingParticipants = async () => [];
    `,
    '@/shared/hooks/useDocumentScrollLock': `export default () => {};`,
    '@/features/polls/components/PollVote': `export default () => null;`,
    '@/shared/components/ScopedPortal': `
        import React from 'react';
        export default function ScopedPortal({ children }) { return React.createElement('div', null, children); }
    `,
    '@/shared/components/Icon': `export default () => null;`,
    '@/shared/components/SafeHtml': `
        import React from 'react';
        export default function SafeHtml({ text }) { return React.createElement('span', null, text); }
    `,
    '@/shared/components/ui': `
        import React from 'react';
        export const Heading = ({ children }) => React.createElement('h2', null, children);
    `,
    '@/shared/feedback': `
        export const confirmDialog = async () => true;
        export const toast = { message: () => {}, error: () => {}, success: () => {} };
    `,
    '@/shared/attendance/AttendanceReplies': `export default () => null;`,
    './MeetingDocumentsPanel': `export const MeetingDocumentsPanel = () => null;`,
    './MeetingArtifacts': `export const ArtifactRow = () => null;`,
    './MeetingParticipantsEditor': `export const MeetingParticipantsEditor = () => null;`,
    './MeetingEditors': `
        export const MeetingOverviewEditor = () => null;
        export const MeetingSchedulingEditor = () => null;
        export const MeetingSettingsEditor = () => null;
    `,
    './useMeetingWorkspaceCommands': `
        export const useMeetingWorkspaceCommands = () => ({ isPending: false, canNavigate: () => true });
    `,
    './MeetingSettingsPanel': `export const MeetingSettingsPanel = () => null;`,
    './useMeetingSettingsIntent': `
        export const useMeetingSettingsIntent = () => ({
            republishSubject: '', setRepublishSubject: () => {},
            publishCategoryId: 0, setPublishCategoryOverride: () => {},
        });
    `,
};

before(async () => {
    process.env.TZ = 'Europe/Warsaw';
    dom = new JSDOM('<html lang="en-GB"><body><div id="root"></div></body></html>', {
        url: 'https://network.invalid/network/groups/trustees/meetings',
        locale: 'en-GB',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = {
        root: '/wp-json/',
        app_root: '/network',
        localeContext: { htmlLang: 'en-GB' },
    };
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    dom.window.HTMLElement.prototype.attachEvent = () => {};
    Object.defineProperties(globalThis, {
        window: { configurable: true, writable: true, value: dom.window },
        document: { configurable: true, writable: true, value: dom.window.document },
        HTMLElement: { configurable: true, writable: true, value: dom.window.HTMLElement },
        navigator: {
            configurable: true,
            writable: true,
            value: { language: 'en-GB', languages: ['en-GB'] },
        },
        IS_REACT_ACT_ENVIRONMENT: { configurable: true, writable: true, value: true },
    });

    const compiled = await build({
        stdin: {
            contents: `export { MeetingDetailModal } from './src/features/groups/components/meetings/MeetingDetailModal.tsx';`,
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
                name: 'meeting-when-fixtures',
                setup(builder) {
                    for (const [filter, contents] of Object.entries(fixtures)) {
                        const namespace = `fixture:${filter}`;
                        const pattern = new RegExp(
                            filter.startsWith('./')
                                ? filter.slice(2).replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$'
                                : '^' + filter.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$',
                        );
                        builder.onResolve({ filter: pattern }, () => ({ path: filter, namespace }));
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
    MeetingDetailModal = module.exports.MeetingDetailModal;
    container = dom.window.document.getElementById('root');
    root = createRoot(container);
});

after(async () => {
    await act(() => root?.unmount());
    queryClient?.clear();
    dom?.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.HTMLElement;
    delete globalThis.navigator;
    delete globalThis.IS_REACT_ACT_ENVIRONMENT;
    process.env.TZ = undefined;
});

const panelText = (title) => {
    const heading = Array.from(container.querySelectorAll('h4')).find(
        (item) => item.textContent?.trim() === title,
    );
    assert.ok(heading, `${title} panel is rendered`);
    return heading.parentElement?.textContent || '';
};

const renderModal = async (initialTab) => {
    const client =
        queryClient || new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient = client;
    await act(() => root.render(null));
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(MeetingDetailModal, {
                    group: { id: 7, slug: 'trustees', name: 'Trustees' },
                    meeting,
                    displayTimezone: 'Europe/Warsaw',
                    isLoading: false,
                    canManage: false,
                    types: [],
                    initialTab,
                    onClose: () => {},
                    onDelete: () => {},
                }),
            ),
        ),
    );
};

test('the When panel labels the reader time with the reader zone and adds the meeting time', async () => {
    await renderModal('overview');
    const when = panelText('When');
    assert.match(when, /16:30/, 'the reader sees the time in their own zone');
    assert.match(when, /Europe\/Warsaw/, 'the reader time is labelled with the reader zone');
    assert.match(when, /10:30/, 'the meeting time is shown as a second line');
    assert.match(when, /America\/New York/, 'the second line names the meeting zone');
});

test('the scheduling tab Date and time panel uses the same zone labelling', async () => {
    await renderModal('scheduling');
    const when = panelText('Date and time');
    assert.match(when, /16:30/);
    assert.match(when, /Europe\/Warsaw/);
    assert.match(when, /10:30/);
    assert.match(when, /America\/New York/);
});
