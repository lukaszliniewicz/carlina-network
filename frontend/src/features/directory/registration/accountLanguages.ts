/**
 * The sign-up language choice (TR-52b1): the languages the site offers, each by its own name, sent beside the
 * registration answers as `language` and stored server-side as the new account's locale. The server decides the
 * choices and their mapping (inc/site-languages.php, inc/notifications/class-mail-locale.php); this module only
 * reads them from the page settings.
 */

export interface AccountLanguage {
    value: string;
    label: string;
}

type OfferedLanguage = { value?: unknown; label?: unknown };

const isLanguage = (entry: OfferedLanguage): entry is AccountLanguage =>
    typeof entry.value === 'string' && entry.value !== '' && typeof entry.label === 'string';

/**
 * The choices the page offers. A page that sends none offers the site's own language alone, so the choice is not
 * shown on a site with one language.
 */
export function accountLanguagesFromSettings(
    settings: { interface_languages?: OfferedLanguage[]; source_language?: string } | undefined,
): AccountLanguage[] {
    const offered = Array.isArray(settings?.interface_languages)
        ? settings.interface_languages.filter(isLanguage)
        : [];
    if (offered.length > 0) return offered;
    const source =
        typeof settings?.source_language === 'string' && settings.source_language
            ? settings.source_language
            : 'en';
    return [{ value: source, label: source }];
}

const primaryCode = (tag: string): string => tag.trim().split(/[-_]/)[0]?.toLowerCase() ?? '';

/**
 * The preselected choice: the language of the page the person signs up on (the route's language prefix, else the
 * document's language), else the first choice the site offers.
 */
export function accountLanguageForPage(
    languages: readonly AccountLanguage[],
    routePrefix: string,
    documentLanguage: string,
): string {
    for (const candidate of [routePrefix, documentLanguage]) {
        const code = primaryCode(candidate);
        if (languages.some((language) => language.value === code)) return code;
    }
    return languages[0]?.value ?? 'en';
}
