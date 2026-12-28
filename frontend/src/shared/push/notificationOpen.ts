/**
 * Opening a notification without unloading a page the member is already using.
 *
 * The service worker focuses a window that already shows the target. Otherwise it asks the
 * app windows of the site which of them can route there with their own router, and focuses
 * the first one that answers; the router asks about unsaved work before it moves. A new window
 * opens only when no window answers in time. The worker never navigates a window itself.
 */

export const NOTIFICATION_PROBE = 'IARF_NOTIFICATION_PROBE';
export const NOTIFICATION_READY = 'IARF_NOTIFICATION_READY';
export const NOTIFICATION_OPEN = 'IARF_NOTIFICATION_OPEN';

/**
 * How long the worker waits for an app window to answer before it opens a new one. Firefox lets a click on an
 * alert open a window for one second only, so the wait has to end well inside that.
 */
export const NOTIFICATION_REPLY_MS = 400;

export type ClientWindow = {
    readonly url: string;
    focus(): Promise<unknown>;
    postMessage(message: unknown, transfer: Transferable[]): void;
};

export type ClientWindows = {
    matchAll(): Promise<readonly ClientWindow[]>;
    openWindow(url: string): Promise<unknown>;
};

export async function openNotificationTarget(
    target: string,
    windows: ClientWindows,
    origin: string,
    replyMs: number = NOTIFICATION_REPLY_MS,
): Promise<void> {
    const targetUrl = new URL(target, origin);
    const siteWindows = (await windows.matchAll()).filter(
        (client) => parseUrl(client.url)?.origin === origin,
    );

    const shown = siteWindows.find((client) => samePage(client.url, targetUrl));
    if (shown) {
        await focusWindow(shown);
        return;
    }

    const ready = await firstReply(
        siteWindows,
        { type: NOTIFICATION_PROBE, url: targetUrl.href },
        replyMs,
    );
    if (ready) {
        await focusWindow(ready);
        ready.postMessage({ type: NOTIFICATION_OPEN, url: targetUrl.href }, []);
        return;
    }

    await windows.openWindow(targetUrl.href);
}

export type AppRouting = {
    /** True when this window can reach the address through its own router, without a document load. */
    canRouteTo(url: string): boolean;
    /** Resolves true when the member agrees to leave whatever is unsaved. */
    confirmLeaving(): Promise<boolean>;
    open(url: string): void;
};

/**
 * Answers the worker in an app window. A probe is answered only for an address this window can
 * route to, and the reply goes back on the port the worker sent. An open request moves the window
 * once the member has agreed to leave any unsaved work.
 */
export function answerNotificationMessage(
    data: unknown,
    reply: MessagePort | undefined,
    routing: AppRouting,
): void {
    if (!data || typeof data !== 'object') return;
    const { type, url } = data as { type?: unknown; url?: unknown };
    if (typeof url !== 'string') return;

    if (type === NOTIFICATION_PROBE) {
        if (reply && routing.canRouteTo(url)) {
            reply.postMessage({ type: NOTIFICATION_READY });
        }
        return;
    }
    if (type === NOTIFICATION_OPEN && routing.canRouteTo(url)) {
        void routing.confirmLeaving().then((leave) => {
            if (leave) routing.open(url);
        });
    }
}

function parseUrl(value: string): URL | null {
    try {
        return new URL(value);
    } catch {
        return null;
    }
}

function samePage(value: string, target: URL): boolean {
    const url = parseUrl(value);
    return (
        url !== null &&
        url.origin === target.origin &&
        url.pathname === target.pathname &&
        url.search === target.search
    );
}

async function focusWindow(client: ClientWindow): Promise<void> {
    try {
        await client.focus();
    } catch {
        // A window that refuses focus still receives the notification.
    }
}

/** Resolves with the first window that answers the probe, or null when none does within the reply time. */
function firstReply(
    clients: readonly ClientWindow[],
    message: unknown,
    replyMs: number,
): Promise<ClientWindow | null> {
    if (clients.length === 0) return Promise.resolve(null);
    return new Promise((resolve) => {
        const channels: MessageChannel[] = [];
        let settled = false;
        const finish = (client: ClientWindow | null) => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            channels.forEach((channel) => channel.port1.close());
            resolve(client);
        };
        const timer = setTimeout(() => finish(null), replyMs);
        for (const client of clients) {
            const channel = new MessageChannel();
            channels.push(channel);
            channel.port1.onmessage = () => finish(client);
            try {
                client.postMessage(message, [channel.port2]);
            } catch {
                // A window that closed in the meantime cannot answer.
            }
        }
    });
}
