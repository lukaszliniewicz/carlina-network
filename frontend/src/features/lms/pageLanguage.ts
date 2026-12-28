import {
    resolveCourseContentLanguagePreference,
    type CourseContentLanguagePreference,
} from './pages/CourseView/contentLanguagePreference.ts';
import { readContentLanguageChoice, themeOwnsContentLanguage } from './contentLanguageChoice.ts';

/**
 * The language a course page or the catalogue asks for its content in. One function for the
 * pages and `early.ts`, so the read started early is the one the page needs. The browser's
 * language counts only where the theme's language control is not on the page.
 */
export const pageLanguagePreference = (
    search: string,
    explicitContentLanguage: string | null | undefined,
): CourseContentLanguagePreference => {
    const settings = window.IARF_Settings || {};
    return resolveCourseContentLanguagePreference({
        explicitContentLanguage,
        explicitLanguage: new URLSearchParams(search).get('lang'),
        savedLanguage: readContentLanguageChoice(),
        browserLanguage: themeOwnsContentLanguage(settings) ? undefined : navigator.language,
        siteLocale: settings.locale,
        documentLanguage: document.documentElement.lang,
    });
};

/** Header texts follow the interface language: its primary subtag. */
export const primaryLanguage = (locale: string): string =>
    locale.trim().toLowerCase().split(/[-_]/)[0] ?? '';
