import type { ReadParams } from './earlyReads.ts';

/** Where a course, the catalogue and their settings are read, for the app and `early.ts` alike. */
export type Read = { path: string; params?: ReadParams };

const withParams = (path: string, params: ReadParams): Read => {
    const given = Object.entries(params).filter(([, value]) => value !== undefined && value !== '');
    return given.length > 0 ? { path, params: Object.fromEntries(given) } : { path };
};

export const courseRead = (
    id: string | number,
    language?: string,
    options: { useSiteDefaultFallback?: boolean; view?: 'working_draft' } = {},
): Read => {
    const identifier = String(id);
    return withParams(
        /^\d+$/.test(identifier)
            ? `iarf-lms/v1/courses/${identifier}`
            : `iarf-lms/v1/courses/by-slug/${encodeURIComponent(identifier)}`,
        {
            lang: language,
            locale_fallback: options.useSiteDefaultFallback ? 'site' : undefined,
            view: options.view,
        },
    );
};

export const catalogueRead = (language: string, prefixed: boolean): Read =>
    withParams('iarf-lms/v1/courses', {
        scope: 'all',
        lang: language,
        // Under a language prefix each item says which languages it has a page in.
        equivalents: prefixed ? 1 : undefined,
        // The catalogue reads the card fields only.
        fields: 'card',
    });

export const lmsSettingsRead = (interfaceLanguage = ''): Read =>
    withParams('iarf-lms/v1/settings', { lang: interfaceLanguage });

export const contentLanguagesRead: Read = { path: 'iarf-lms/v1/languages' };
