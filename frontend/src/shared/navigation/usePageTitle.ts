import { useEffect, useRef, useSyncExternalStore } from 'react';
import { __ } from '@/shared/i18n/wordpress';

const SEPARATOR = ' – ';

/** What the page on screen calls itself. Null while it has not said. */
let current: { name: string } | null = null;
const listeners = new Set<() => void>();
const publish = (next: typeof current) => {
    current = next;
    listeners.forEach((listener) => listener());
};
const subscribe = (listener: () => void) => {
    listeners.add(listener);
    return () => {
        listeners.delete(listener);
    };
};

/**
 * Names a page that shows a record, the most exact name first: `usePageTitle(tab, group.name)`.
 * Leave out what has not loaded. Pages with a fixed name are listed below and need no call.
 */
export function usePageTitle(...names: Array<string | false | null | undefined>) {
    const name = [...new Set(names.filter(Boolean))].join(SEPARATOR);
    useEffect(() => {
        if (!name) return undefined;
        const mine = { name };
        publish(mine);
        return () => {
            if (current === mine) publish(null);
        };
    }, [name]);
}

// The administration screens are in English.
const ADMIN_TITLES: Record<string, string> = {
    documents: 'Manage Group Documents',
    users: 'User management',
    profiles: 'Profiles and registration',
    'member-types': 'Member Types',
    'group-types': 'Group Types',
    feeds: 'Global Discussion Themes',
    zoom: 'Zoom Integration Settings',
    email: 'Email configuration',
    contacts: 'Group contacts',
    stats: 'Network Analytics',
    redirects: 'Redirects',
};

/** The name of a page that shows no single record, by its address below the app's root. */
export function routeTitle(path: string): string {
    const [first = '', second = ''] = path.replace(/^\/+/, '').split('/');
    switch (first) {
        case '':
        case 'activity':
            return __('Network Hub', 'iarf-network');
        case 'groups':
            return second === 'create'
                ? __('Create a Group', 'iarf-network')
                : __('Groups', 'iarf-network');
        case 'members':
            return __('Members', 'iarf-network');
        case 'messages':
            return __('Messages', 'iarf-network');
        case 'calendar':
            return __('Calendar', 'iarf-network');
        case 'courses':
            return __('E-Learning Platform', 'iarf-network');
        case 'translations':
            return __('Translations', 'iarf-network');
        case 'submit-content':
            return __('Submit an Article', 'iarf-network');
        case 'admin':
            return ADMIN_TITLES[second] ?? '';
        default:
            return '';
    }
}

/** The site's name, which ends every title the server writes. */
const siteName =
    typeof document === 'undefined' ? '' : (document.title.split(SEPARATOR).at(-1) ?? '').trim();

/** What the page is called without the site's name, as for a bookmark. */
export const pageName = (): string => {
    const ending = SEPARATOR + siteName;
    return document.title.endsWith(ending)
        ? document.title.slice(0, -ending.length)
        : document.title;
};

/**
 * Keeps the window's title in step with the page at `path`, an address below the app's root, and
 * returns the page's name, for a screen reader to say when it changes. A path of null is a page
 * of the website around the app, whose title is not ours to write.
 */
export function useDocumentTitle(path: string | null): string {
    const named = useSyncExternalStore(subscribe, () => current);
    const firstRef = useRef<string | null | undefined>(path);
    const name = path === null ? '' : (named?.name ?? routeTitle(path));
    useEffect(() => {
        const isFirstPage = firstRef.current === path;
        if (!isFirstPage) firstRef.current = undefined;
        // The server may know a record's name before the page has loaded it.
        if (!name || (!named && isFirstPage && document.title !== siteName)) return;
        document.title = siteName ? name + SEPARATOR + siteName : name;
    }, [name, named, path]);
    return name;
}
