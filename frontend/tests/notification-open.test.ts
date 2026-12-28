import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    answerNotificationMessage,
    NOTIFICATION_OPEN,
    NOTIFICATION_PROBE,
    NOTIFICATION_READY,
    openNotificationTarget,
} from '../src/shared/push/notificationOpen.ts';

const ORIGIN = 'https://iarf.test';
const TARGET = `${ORIGIN}/network/messages?thread_id=12`;

type FakeWindow = {
    url: string;
    focused: number;
    navigated: number;
    messages: unknown[];
    focus(): Promise<FakeWindow>;
    navigate(url: string): Promise<FakeWindow>;
    postMessage(message: unknown, transfer: Transferable[]): void;
};

/**
 * A window of the site. An app window answers a probe on the port it was sent, after
 * `replyAfterMs`; any other window stays silent. Every message it receives is recorded.
 */
function fakeWindow(
    url: string,
    { answers = false, replyAfterMs = 0, focusFails = false } = {},
): FakeWindow {
    const client: FakeWindow = {
        url,
        focused: 0,
        navigated: 0,
        messages: [],
        async focus() {
            client.focused += 1;
            if (focusFails) throw new Error('focus refused');
            return client;
        },
        async navigate() {
            client.navigated += 1;
            return client;
        },
        postMessage(message, transfer) {
            client.messages.push(message);
            if (answers && (message as { type?: unknown }).type === NOTIFICATION_PROBE) {
                const port = transfer[0] as MessagePort;
                setTimeout(() => port.postMessage({ type: NOTIFICATION_READY }), replyAfterMs);
            }
        },
    };
    return client;
}

function siteWindows(windows: FakeWindow[]) {
    const opened: string[] = [];
    return {
        opened,
        clients: {
            matchAll: async () => windows,
            openWindow: async (url: string) => {
                opened.push(url);
                return null;
            },
        },
    };
}

const isOpenRequest = (message: unknown) =>
    (message as { type?: unknown }).type === NOTIFICATION_OPEN;

describe('opening a notification from the worker', () => {
    it('focuses a window that already shows the target and sends it nothing', async () => {
        const shown = fakeWindow(TARGET, { answers: true });
        const other = fakeWindow(`${ORIGIN}/network/groups/`, { answers: true });
        const { clients, opened } = siteWindows([other, shown]);

        await openNotificationTarget(TARGET, clients, ORIGIN, 50);

        assert.equal(shown.focused, 1);
        assert.deepEqual(shown.messages, []);
        assert.deepEqual(other.messages, []);
        assert.deepEqual(opened, []);
    });

    it('asks the app window that answers, focuses it, and never navigates a window itself', async () => {
        const page = fakeWindow(`${ORIGIN}/network/members/`);
        const app = fakeWindow(`${ORIGIN}/network/groups/`, { answers: true });
        const { clients, opened } = siteWindows([page, app]);

        await openNotificationTarget(TARGET, clients, ORIGIN, 500);

        assert.equal(app.focused, 1);
        assert.equal(page.focused, 0);
        assert.equal(app.navigated, 0);
        assert.equal(page.navigated, 0);
        assert.equal(app.messages.filter(isOpenRequest).length, 1);
        assert.deepEqual(app.messages.at(-1), { type: NOTIFICATION_OPEN, url: TARGET });
        assert.deepEqual(opened, []);
    });

    it('opens a new window when no window of the site answers in time', async () => {
        const page = fakeWindow(`${ORIGIN}/network/members/`);
        const { clients, opened } = siteWindows([page]);

        await openNotificationTarget(TARGET, clients, ORIGIN, 30);

        assert.deepEqual(opened, [TARGET]);
        assert.equal(page.focused, 0);
        assert.equal(page.messages.some(isOpenRequest), false);
    });

    it('opens a new window at once when the site has no window open', async () => {
        const started = Date.now();
        const { clients, opened } = siteWindows([]);

        await openNotificationTarget(TARGET, clients, ORIGIN);

        assert.deepEqual(opened, [TARGET]);
        assert.ok(Date.now() - started < 500, 'waited for a reply that could not come');
    });

    it('takes the window that answers first, and only that one', async () => {
        const quick = fakeWindow(`${ORIGIN}/network/a`, { answers: true, replyAfterMs: 0 });
        const slow = fakeWindow(`${ORIGIN}/network/b`, { answers: true, replyAfterMs: 40 });
        const { clients, opened } = siteWindows([quick, slow]);

        await openNotificationTarget(TARGET, clients, ORIGIN, 500);
        await new Promise((resolve) => setTimeout(resolve, 60));

        assert.equal(quick.focused, 1);
        assert.equal(slow.focused, 0);
        assert.equal(slow.messages.some(isOpenRequest), false);
        assert.equal(quick.messages.filter(isOpenRequest).length, 1);
        assert.deepEqual(opened, []);
    });

    it('still delivers the request to a window that refuses focus', async () => {
        const app = fakeWindow(`${ORIGIN}/network/groups/`, { answers: true, focusFails: true });
        const { clients, opened } = siteWindows([app]);

        await openNotificationTarget(TARGET, clients, ORIGIN, 500);

        assert.deepEqual(app.messages.at(-1), { type: NOTIFICATION_OPEN, url: TARGET });
        assert.deepEqual(opened, []);
    });

    it('does not ask windows of another site', async () => {
        const foreign = fakeWindow('https://elsewhere.test/network/', { answers: true });
        const { clients, opened } = siteWindows([foreign]);

        await openNotificationTarget(TARGET, clients, ORIGIN, 30);

        assert.deepEqual(foreign.messages, []);
        assert.deepEqual(opened, [TARGET]);
    });
});

describe('answering the worker in an app window', () => {
    function appRouting({ canRoute, leave }: { canRoute: boolean; leave: boolean }) {
        const moved: string[] = [];
        return {
            moved,
            routing: {
                canRouteTo: () => canRoute,
                confirmLeaving: async () => leave,
                open: (url: string) => moved.push(url),
            },
        };
    }

    async function probeAnswers(canRoute: boolean): Promise<unknown[]> {
        const channel = new MessageChannel();
        const answers: unknown[] = [];
        channel.port1.onmessage = (event: MessageEvent) => answers.push(event.data);
        answerNotificationMessage(
            { type: NOTIFICATION_PROBE, url: TARGET },
            channel.port2,
            appRouting({ canRoute, leave: true }).routing,
        );
        // An answer that is due may take a while on a busy machine; silence is judged after a moment.
        const deadline = Date.now() + (canRoute ? 5000 : 20);
        while (!answers.length && Date.now() < deadline)
            await new Promise((resolve) => setTimeout(resolve, 5));
        channel.port1.close();
        return answers;
    }

    it('answers a probe for an address it can route to', async () => {
        assert.deepEqual(await probeAnswers(true), [{ type: NOTIFICATION_READY }]);
    });

    it('stays silent for an address it cannot route to, so the worker opens a window', async () => {
        assert.deepEqual(await probeAnswers(false), []);
    });

    it('moves once the member agrees to leave unsaved work', async () => {
        const { moved, routing } = appRouting({ canRoute: true, leave: true });
        answerNotificationMessage({ type: NOTIFICATION_OPEN, url: TARGET }, undefined, routing);
        await new Promise((resolve) => setTimeout(resolve, 5));
        assert.deepEqual(moved, [TARGET]);
    });

    it('stays where it is when the member keeps unsaved work', async () => {
        const { moved, routing } = appRouting({ canRoute: true, leave: false });
        answerNotificationMessage({ type: NOTIFICATION_OPEN, url: TARGET }, undefined, routing);
        await new Promise((resolve) => setTimeout(resolve, 5));
        assert.deepEqual(moved, []);
    });

    it('ignores messages of other kinds and malformed payloads', async () => {
        const { moved, routing } = appRouting({ canRoute: true, leave: true });
        answerNotificationMessage({ type: 'SKIP_WAITING' }, undefined, routing);
        answerNotificationMessage({ type: NOTIFICATION_OPEN, url: 7 }, undefined, routing);
        answerNotificationMessage(null, undefined, routing);
        await new Promise((resolve) => setTimeout(resolve, 5));
        assert.deepEqual(moved, []);
    });
});
