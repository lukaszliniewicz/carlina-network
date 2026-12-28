import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The last check before a draft is published shows the time zone, every proposed time, the post text and
// the documents. The real review component renders the preview a publication check answers with.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

let dom, app, root, container, createRoot;

before(async () => {
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
        pretendToBeVisual: true,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.DOMParser = dom.window.DOMParser;
    ({ createRoot } = require('react-dom/client'));
    window.wp = {
        i18n: {
            __: (text) => text,
            _x: (text) => text,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (text, ...values) => text.replace(/%[sd]/, String(values[0])),
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { MeetingPublishReview } from './features/groups/components/meetings/drafts/MeetingPublishReview.tsx';
                export { emptyMeetingEditor } from './features/groups/components/meetings/drafts/meetingDraftValues.ts';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-publish-review-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react', 'react-dom'],
        alias: { '@': path.join(frontend, 'src') },
        loader: { '.css': 'empty' },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    app = module.exports;
});

after(async () => {
    dom?.window.close();
});

function preview() {
    return {
        ready: true,
        errors: [],
        warnings: [],
        effects: { activity: true, notifications: true, storage: 'gdrive', calendar: false },
        effective_payload: {
            ...app.emptyMeetingEditor(),
            title: 'Board planning',
            schedule_mode: 'poll',
            timezone: 'Europe/Warsaw',
            duration_minutes: 90,
            announcement: '<p>Please bring the <strong>budget</strong> figures.</p>',
            poll: {
                poll_options: ['2027-03-10 15:00', '2027-03-12 09:30'],
                settings: { timezone: 'Europe/Warsaw', duration_minutes: 90 },
            },
            artifacts: [{ kind: 'agenda', title: 'Agenda March', create_google_file: true }],
        },
        preview_hash: 'hash-1',
    };
}

async function render(report) {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    await act(async () =>
        root.render(
            React.createElement(app.MeetingPublishReview, {
                preview: report,
                receipt: null,
                busy: false,
                onBack: () => {},
                onPublish: () => {},
            }),
        ),
    );
    return container;
}

test('the review names the time zone, lists every proposed time, and summarises the post and documents', async () => {
    const shown = await render(preview());
    try {
        const text = shown.textContent;
        assert.ok(text.includes('Proposed times in Europe/Warsaw'), 'the zone is named');
        const heading = [...shown.querySelectorAll('p')].find((node) =>
            node.textContent.includes('Proposed times in Europe/Warsaw'),
        );
        const times = [...heading.nextElementSibling.querySelectorAll('li')].map(
            (item) => item.textContent,
        );
        assert.equal(times.length, 2, 'every proposed time is listed');
        assert.ok(
            times.every((time) => time.includes('2027') && time !== '2027-03-10 15:00'),
            'each time is written out for reading',
        );
        assert.ok(text.includes('Post text: Please bring the budget figures.'), 'the post text');
        assert.ok(text.includes('1 document'), 'the number of documents');
        assert.ok(text.includes('Agenda March'), 'the documents by name');
    } finally {
        await act(async () => root.unmount());
        container.remove();
    }
});

test('the review names the documents that are shared with the calendar', async () => {
    const report = preview();
    report.effects.calendar = true;
    report.effective_payload.artifacts = [
        {
            kind: 'agenda',
            title: 'Agenda March',
            create_google_file: true,
            shared_with_calendar: true,
        },
        {
            kind: 'minutes',
            title: 'Private notes',
            create_google_file: true,
            shared_with_calendar: false,
        },
    ];
    const shown = await render(report);
    try {
        const text = shown.textContent;
        assert.ok(text.includes('2 documents'), 'both documents are counted');
        const sharing = [...shown.querySelectorAll('p')].find((node) =>
            node.textContent.startsWith('Shared with the calendar'),
        );
        assert.equal(
            sharing?.textContent,
            'Shared with the calendar: Agenda March',
            'only the shared document is named',
        );
    } finally {
        await act(async () => root.unmount());
        container.remove();
    }
});
