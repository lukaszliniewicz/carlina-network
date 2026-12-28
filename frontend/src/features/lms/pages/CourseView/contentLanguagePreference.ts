export type CourseContentLanguagePreferenceInput = {
    explicitContentLanguage?: string | null;
    explicitLanguage?: string | null;
    savedLanguage?: string | null;
    browserLanguage?: string | null;
    siteLocale?: string | null;
    documentLanguage?: string | null;
};

export type CourseContentLanguagePreference = {
    requestedLanguage?: string;
    useSiteDefaultFallback: boolean;
    origin: 'explicit' | 'saved' | 'automatic' | 'site-default';
};

export type AvailableCourseLanguageInput = {
    requestedLanguage?: string | null;
    sourceLanguage?: string | null;
    availableLanguages?: Array<string | null | undefined>;
};

const languageValue = (value?: string | null) => {
    const normalized = String(value ?? '').trim();
    return normalized || undefined;
};

export const preserveCourseContentLanguage = (path: string, search?: string | null) => {
    const source = new URLSearchParams(String(search ?? ''));
    const language = source.get('lang');
    const preview = source.get('view') === 'working_draft';
    if (!language && !preview) return path;
    const hashIndex = path.indexOf('#');
    const fragment = hashIndex >= 0 ? path.slice(hashIndex) : '';
    const base = hashIndex >= 0 ? path.slice(0, hashIndex) : path;
    const [pathname, currentSearch = ''] = base.split('?', 2);
    const params = new URLSearchParams(currentSearch);
    if (language) params.set('lang', language);
    if (preview) params.set('view', 'working_draft');
    return `${pathname}?${params.toString()}${fragment}`;
};

export const courseContentLanguageMatches = (left?: string, right?: string) => {
    if (!left || !right) return false;
    const normalizedLeft = left.toLowerCase();
    const normalizedRight = right.toLowerCase();
    return (
        normalizedLeft === normalizedRight ||
        normalizedLeft.split('-')[0] === normalizedRight.split('-')[0]
    );
};

/**
 * URL and saved course choices are authoritative. Browser/UI locale is an
 * automatic preference. The server accepts an automatic locale only when the
 * individual course has at least one learner-ready translated session; otherwise it falls
 * directly to that course's canonical source language. Automatic outcomes are
 * deliberately never persisted as a learner choice.
 */
export const resolveCourseContentLanguagePreference = ({
    explicitContentLanguage,
    explicitLanguage,
    savedLanguage,
    browserLanguage,
    siteLocale,
    documentLanguage,
}: CourseContentLanguagePreferenceInput): CourseContentLanguagePreference => {
    // A language-prefixed route is the server's explicit choice and outranks
    // every other source, including `?lang`, storage and the browser locale.
    const prefixed = languageValue(explicitContentLanguage);
    if (prefixed) {
        return {
            requestedLanguage: prefixed,
            useSiteDefaultFallback: false,
            origin: 'explicit',
        };
    }

    const explicit = languageValue(explicitLanguage);
    if (explicit)
        return { requestedLanguage: explicit, useSiteDefaultFallback: false, origin: 'explicit' };

    const saved = languageValue(savedLanguage);
    if (saved) return { requestedLanguage: saved, useSiteDefaultFallback: false, origin: 'saved' };

    const automatic =
        languageValue(browserLanguage) ||
        languageValue(siteLocale) ||
        languageValue(documentLanguage);
    if (automatic)
        return { requestedLanguage: automatic, useSiteDefaultFallback: false, origin: 'automatic' };

    return { requestedLanguage: undefined, useSiteDefaultFallback: false, origin: 'site-default' };
};

/**
 * Course API responses are authoritative about which complete learner-facing
 * variants exist. This small client-side guard keeps catalogue links and the
 * course selector on one resolved, available language even while a response is
 * being refreshed.
 */
export const resolveAvailableCourseLanguage = ({
    requestedLanguage,
    sourceLanguage,
    availableLanguages = [],
}: AvailableCourseLanguageInput): string | undefined => {
    const available = availableLanguages
        .map(languageValue)
        .filter((language): language is string => Boolean(language));
    const requested = languageValue(requestedLanguage);
    const source = languageValue(sourceLanguage);

    const requestedMatch = pickVariant(available, requested);
    if (requestedMatch) return requestedMatch;

    const sourceMatch = pickVariant(available, source);
    if (sourceMatch) return sourceMatch;

    // English is only a fallback if the response explicitly says it is usable.
    const englishMatch = pickVariant(available, 'en');
    return englishMatch || source || available[0];
};

/**
 * The available variant that is the wanted code itself, ignoring case, and otherwise one of its
 * language: zh-Hant asks for zh-Hant before it accepts zh-Hans.
 */
const pickVariant = (available: string[], wanted: string | undefined): string | undefined => {
    if (!wanted) return undefined;
    const exact = wanted.toLowerCase();
    return (
        available.find((language) => language.toLowerCase() === exact) ??
        available.find((language) => courseContentLanguageMatches(language, wanted))
    );
};
