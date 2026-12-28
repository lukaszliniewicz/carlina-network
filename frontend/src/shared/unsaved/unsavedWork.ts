import { confirmDialog } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';

/**
 * One guard for everything a member has written and not yet saved.
 *
 * An editor holds its unsaved work here (`useUnsavedWork`), and every way out of the page asks
 * once: a link anywhere on the page, the browser's Back and Forward, and closing or reloading.
 * A button that leaves by `navigate()` asks for itself with `confirmLeaving()`.
 *
 * Best effort at Back and Forward: a browser without the Navigation API, a Back pressed before
 * any interaction with the page or twice in a row (browsers do not let a page trap anybody),
 * and moves that change only the search parameters of the page (`?tab=`) go through, unless
 * the editor asks for them with `addressMoves`; `#section` moves always go through.
 */
export type UnsavedWork = {
    /** True when the page may be left. It may save instead of asking. Without it, the shared question. */
    confirmLeave?: () => Promise<boolean>;
    /** Lets go of the work once the member has agreed to leave. */
    onLeave?: () => void;
    /** Asks also before a move that changes only the search parameters of the page, for a page whose views share one address. */
    addressMoves?: boolean;
};

const PROCEED = 'iarf-unsaved-work-proceed';
const held: UnsavedWork[] = [];
let asking: Promise<boolean> | null = null;
/** The member has agreed: the page may close without a second question from the browser. */
let leaving = false;

export function holdUnsavedWork(work: UnsavedWork): () => void {
    held.push(work);
    return () => {
        const index = held.indexOf(work);
        if (index >= 0) held.splice(index, 1);
    };
}

export const hasUnsavedWork = (): boolean => held.length > 0;

const askTheMember = () =>
    confirmDialog({
        title: __('Leave without saving?', 'iarf-network'),
        message: __('Your changes have not been saved.', 'iarf-network'),
        confirmLabel: __('Leave without saving', 'iarf-network'),
        tone: 'danger',
    });

async function askEachEditor(): Promise<boolean> {
    let asked = false;
    // The editor opened last lies on top, so it is asked first.
    for (const work of [...held].reverse()) {
        // An earlier answer may have saved or closed this one.
        if (!held.includes(work)) continue;
        if (work.confirmLeave) {
            if (!(await work.confirmLeave())) return false;
        } else if (!asked) {
            if (!(await askTheMember())) return false;
            asked = true;
        }
    }
    for (const work of [...held]) work.onLeave?.();
    return true;
}

/**
 * Asks, once for all open editors, whether the page may be left. True at once when nothing is
 * unsaved, and for the moves that follow a link the member has just agreed to (the link is replayed,
 * and its own handler asks no second time).
 */
export function confirmLeaving(): Promise<boolean> {
    if (!held.length || leaving) return Promise.resolve(true);
    asking ??= askEachEditor().finally(() => {
        asking = null;
    });
    return asking;
}

const samePlace = (url: URL) =>
    url.origin === window.location.origin && url.pathname === window.location.pathname;

/** Whether a move leaves the work: to another page, or to another view of this page when an editor asks for those too. */
const leavesWork = (url: URL) =>
    !samePlace(url) ||
    (url.search !== window.location.search && held.some((work) => work.addressMoves));

function linkOut(event: MouseEvent): HTMLAnchorElement | null {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)
        return null;
    const link = (event.target as Element | null)?.closest?.<HTMLAnchorElement>('a[href]');
    if (!link || link.hasAttribute('download') || !['', '_self'].includes(link.target)) return null;
    const url = new URL(link.href, window.location.href);
    return /^https?:$/.test(url.protocol) && leavesWork(url) ? link : null;
}

let installed = false;

/** Installed once for the page, before the app renders. */
export function installUnsavedWorkGuard(): void {
    if (installed || typeof window === 'undefined') return;
    installed = true;

    window.addEventListener('beforeunload', (event) => {
        if (!held.length || leaving) return;
        event.preventDefault();
        // Older browsers ask only when this is set.
        event.returnValue = '';
    });

    let passing: HTMLAnchorElement | null = null;
    // On the way down, so that neither the router nor another handler has acted on the click yet.
    document.addEventListener(
        'click',
        (event) => {
            const link = held.length ? linkOut(event) : null;
            if (!link || link === passing) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            const { href } = link;
            void confirmLeaving().then((leave) => {
                if (!leave) return;
                leaving = true;
                // A link that is still there keeps its own way of navigating.
                if (link.isConnected) {
                    passing = link;
                    link.click();
                    passing = null;
                } else {
                    window.location.assign(href);
                }
                // The page may have stayed: a link of the app changes the view, not the document.
                window.setTimeout(() => {
                    leaving = false;
                }, 1000);
            });
        },
        true,
    );

    const { navigation } = window;
    navigation?.addEventListener('navigate', (event) => {
        if (
            !held.length ||
            event.navigationType !== 'traverse' ||
            !event.cancelable ||
            event.hashChange ||
            event.info === PROCEED ||
            !leavesWork(new URL(event.destination.url))
        )
            return;
        event.preventDefault();
        const { key } = event.destination;
        void confirmLeaving().then((leave) => {
            if (!leave) return;
            const move = navigation.traverseTo(key, { info: PROCEED });
            move.committed?.catch(() => undefined);
            move.finished?.catch(() => undefined);
        });
    });
}
