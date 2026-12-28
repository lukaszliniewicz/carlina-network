import languages from '../../../../wp-content/plugins/iarf-network/inc/profiles/data/languages.json';
import { displayLocale } from './locale';

/** Profile languages are stored as the English names in the plugin's shared list. */
const CODES = new Map(languages.map(({ code, name }) => [name, code]));

/** A stored language in the display language; an unknown one keeps its stored text. */
export function languageName(stored: string): string {
    const code = CODES.get(stored);
    const locale = displayLocale();
    if (!code || /^en(?:-|$)/i.test(locale)) return stored;
    try {
        const names = new Intl.DisplayNames([locale], { type: 'language', fallback: 'none' });
        return names.of(code) ?? stored;
    } catch {
        return stored;
    }
}

/** Stored languages, labelled in the display language and sorted by that label. */
export function languageOptions<T extends { value: string; label: string }>(options: T[]): T[] {
    const collator = new Intl.Collator(displayLocale());
    return options
        .map((option) => ({ ...option, label: languageName(option.value) }))
        .sort((a, b) => collator.compare(a.label, b.label));
}

/** The shared language list, recognised by its contents; any other choices stay as they are. */
export function localiseLanguageOptions<T extends { value: string; label: string }>(
    options: T[],
): T[] {
    return options.length >= 100 && options.every(({ value }) => CODES.has(value))
        ? languageOptions(options)
        : options;
}
