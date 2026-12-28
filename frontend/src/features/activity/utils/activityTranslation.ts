import type { Activity } from '../../../types';

// wp_localize_script serializes scalar booleans as "1" or "".
export const activityTranslationEnabled = (value: unknown): boolean =>
    value === true || value === '1';

const primaryLanguage = (value: unknown): string =>
    typeof value === 'string' ? (value.trim().toLowerCase().split(/[-_]/)[0] ?? '') : '';

/**
 * The language a reader sees main-feed posts in: their interface language when
 * it is a launched language other than the site's source language.
 * `?translation_language=<lang>` overrides it for a launched language, and
 * `?translation_language=original` turns translation off.
 */
export const activityTranslationLanguage = (
    enabled: boolean,
    requested: string | null,
    readerLanguage: string,
    launched: readonly string[],
    source: string,
): string | undefined => {
    if (!enabled || requested === 'original') return undefined;
    const sourceLanguage = primaryLanguage(source);
    const served = launched
        .map(primaryLanguage)
        .filter((language) => language !== '' && language !== sourceLanguage);
    const override = primaryLanguage(requested);
    if (override && served.includes(override)) return override;
    const reader = primaryLanguage(readerLanguage);
    return served.includes(reader) ? reader : undefined;
};

export const activityOriginalHtml = (item: Activity): string =>
    typeof item.content === 'string' ? item.content : item.content?.rendered || '';

export const activityTranslatedHtml = (
    item: Activity,
    language: string | undefined,
): string | undefined => {
    const translation = item.content_translation;
    return language &&
        translation?.status === 'active' &&
        primaryLanguage(translation.language) === language &&
        typeof translation.html === 'string'
        ? translation.html
        : undefined;
};

/**
 * The translated topic title the same selection shows for the body. The
 * projection only ever sends it from an active title translation, so a shown
 * title's language is the translation's language; with no translated title the
 * stored title is shown with no lang at all, never a guessed source language.
 */
export const activityTranslatedTitle = (
    item: Activity,
    language: string | undefined,
): string | undefined => {
    const translation = item.content_translation;
    return language &&
        translation?.status === 'active' &&
        primaryLanguage(translation.language) === language &&
        typeof translation.title === 'string' &&
        translation.title.trim() !== ''
        ? translation.title
        : undefined;
};
