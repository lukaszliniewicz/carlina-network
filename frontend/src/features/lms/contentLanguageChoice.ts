/**
 * One content-language choice for the whole page.
 *
 * The theme's `window.IARFContentLanguage` owns the choice when it renders its
 * control: it applies consent, the served-language registry and its own mirror.
 * Without that API the apps keep the plain key, but only where the server allows
 * functional storage, and only when the visitor chooses a language explicitly.
 */

export const CONTENT_LANGUAGE_KEY = 'iarf-content-language';

export type ContentLanguageWriteResult = 'saved' | 'consent-required' | 'unavailable' | 'invalid';

export type ThemeLanguageApi = {
    version: string;
    get: () => string;
    set: (language: string) => ContentLanguageWriteResult;
    clear: () => void;
};

export type ContentLanguageSettings = {
    content_language_control?: string | null;
};

const host = () => {
    try {
        return typeof window === 'undefined' ? undefined : window;
    } catch {
        return undefined;
    }
};

const storage = () => {
    try {
        return host()?.localStorage;
    } catch {
        return undefined;
    }
};

/** How the server asks for functional storage: a cookie rule, or null when the site has no consent tool. */
export type FunctionalStorageRule = { name: string; version: string; key: string };

const cookieHeader = () => {
    try {
        return typeof document === 'undefined' ? '' : String(document.cookie || '');
    } catch {
        return '';
    }
};

/**
 * The released consent test for a rule from the server. The cookie named by the rule must hold JSON whose `version` equals
 * the rule's version and whose key is strictly `true`. A missing, broken or otherwise shaped cookie or rule gives no.
 */
export function consentCookieGranted(cookie: string, rule: unknown): boolean {
    if (!rule || typeof rule !== 'object' || Array.isArray(rule)) return false;
    const { name, version, key } = rule as Record<string, unknown>;
    if (typeof name !== 'string' || typeof version !== 'string' || typeof key !== 'string') {
        return false;
    }
    if (name === '' || key === '') return false;
    const prefix = `${name}=`;
    const part = cookie
        .split(';')
        .map((item) => item.trim())
        .find((item) => item.startsWith(prefix));
    if (part === undefined) return false;
    try {
        const parsed: unknown = JSON.parse(decodeURIComponent(part.slice(prefix.length)));
        if (!parsed || typeof parsed !== 'object') return false;
        const record = parsed as Record<string, unknown>;
        return record.version === version && record[key] === true;
    } catch {
        return false;
    }
}

/**
 * Whether the browser may keep the visitor's explicit choice right now. The server sends how to ask
 * (`functional_storage_consent` in the app settings): null keeps the choice, because the site has no consent tool; a rule
 * is checked against the cookies at the moment of the choice. Missing or malformed settings keep nothing.
 */
export function functionalStorageAllowed(): boolean {
    try {
        const settings = (host() as unknown as { IARF_Settings?: Record<string, unknown> })
            ?.IARF_Settings;
        if (!settings || !('functional_storage_consent' in settings)) return false;
        const rule = settings.functional_storage_consent;
        if (rule === null) return true;
        return consentCookieGranted(cookieHeader(), rule);
    } catch {
        return false;
    }
}

/** The theme control's API, or undefined when it is absent or malformed. */
export function themeLanguageApi(): ThemeLanguageApi | undefined {
    try {
        const candidate = (host() as unknown as { IARFContentLanguage?: unknown })
            ?.IARFContentLanguage;
        if (!candidate || typeof candidate !== 'object') return undefined;
        const api = candidate as Partial<ThemeLanguageApi>;
        if (api.version !== '1') return undefined;
        if (
            typeof api.get !== 'function' ||
            typeof api.set !== 'function' ||
            typeof api.clear !== 'function'
        ) {
            return undefined;
        }
        return api as ThemeLanguageApi;
    } catch {
        return undefined;
    }
}

/**
 * The visitor's explicit content-language choice, or '' when there is none.
 * Never throws.
 */
export function readContentLanguageChoice(): string {
    const api = themeLanguageApi();
    if (api) {
        try {
            const value = api.get();
            return typeof value === 'string' ? value : '';
        } catch {
            return '';
        }
    }
    try {
        if (!functionalStorageAllowed()) return '';
        const value = storage()?.getItem(CONTENT_LANGUAGE_KEY);
        return typeof value === 'string' ? value : '';
    } catch {
        return '';
    }
}

/**
 * Store an explicit choice. Without the theme API the plain key is written only
 * with functional consent; nothing here throws.
 */
export function writeContentLanguageChoice(language: string): ContentLanguageWriteResult {
    const api = themeLanguageApi();
    if (api) {
        try {
            return api.set(language);
        } catch {
            return 'unavailable';
        }
    }
    const store = storage();
    if (!store) return 'unavailable';
    if (!functionalStorageAllowed()) return 'consent-required';
    try {
        store.setItem(CONTENT_LANGUAGE_KEY, language);
        return 'saved';
    } catch {
        return 'unavailable';
    }
}

/** Forget the choice ("automatic"). Never throws. */
export function clearContentLanguageChoice(): void {
    const api = themeLanguageApi();
    if (api) {
        try {
            api.clear();
        } catch {
            // The theme owns its own storage; a failing clear is still its call.
        }
        return;
    }
    try {
        storage()?.removeItem(CONTENT_LANGUAGE_KEY);
    } catch {
        // Nothing to clear.
    }
}

/** Whether the theme's control owns the page's content language. */
export function themeOwnsContentLanguage(settings?: ContentLanguageSettings | null): boolean {
    try {
        return settings?.content_language_control === 'theme';
    } catch {
        return false;
    }
}

/**
 * Whether the theme forwards the page to the chosen language itself: it owns
 * the choice, or its runtime is on the page despite the settings. A second
 * forwarder could then ping-pong past the theme's one-load guard.
 */
export function themeForwardsContentLanguage(settings?: ContentLanguageSettings | null): boolean {
    return themeOwnsContentLanguage(settings) || themeLanguageApi() !== undefined;
}

/** The path this document was loaded or reloaded at; '' when the browser cannot say. */
export function loadedPath(): string {
    try {
        const entry = host()?.performance?.getEntriesByType('navigation')[0];
        return entry?.name ? new URL(entry.name).pathname : '';
    } catch {
        return '';
    }
}

/**
 * Whether the theme has already decided where this route belongs. Wherever it
 * forwards, it does so on every full load, so the route the document loaded at
 * is its call (it moved the visitor or deliberately stayed); after in-app
 * navigation to another path, the app's own forwarder applies.
 */
export function themeDecidedRoute(settings?: ContentLanguageSettings | null): boolean {
    if (!themeForwardsContentLanguage(settings)) return false;
    const loaded = loadedPath();
    if (!loaded) return true;
    return samePath(loaded, host()?.location?.pathname ?? '');
}

/** Compare two paths whatever their escaping (`%E6` or `%e6`) or trailing slash. */
function samePath(a: string, b: string): boolean {
    const normal = (path: string) => {
        let decoded = path;
        try {
            decoded = decodeURIComponent(path);
        } catch {
            // A malformed escape compares as written.
        }
        return decoded.replace(/\/+$/, '');
    };
    return normal(a) === normal(b);
}
