/**
 * The members app's translations come in parts. The core catalogue is part of the page; a feature's part is a
 * classic script that holds the messages only that feature's screens use. A lazy screen loads its part before its
 * module, so the screen never draws in English and changes once the translations arrive.
 */

type TranslationPartSettings = { locale?: string; urls?: Record<string, string> };

const pending = new Map<string, Promise<void>>();
const warned = new Set<string>();

const englishLocale = (locale: string) => /^en(?:[-_]|$)/i.test(locale);

const warnMissing = (name: string, locale: string) => {
    if (warned.has(name) || englishLocale(locale)) return;
    warned.add(name);
    console.warn(
        `IARF: the "${name}" translations for ${locale} did not load; their text shows in English.`,
    );
};

const loadScript = (url: string) =>
    new Promise<void>((resolve, reject) => {
        const script = document.createElement('script');
        script.src = url;
        script.onload = () => resolve();
        script.onerror = () => reject(new Error(`Could not load ${url}`));
        document.head.appendChild(script);
    });

/**
 * Resolves once the part's messages are in WordPress's store. It also resolves when the part is missing or fails to
 * load: the page then shows English for those messages and logs one warning, and nothing stops.
 */
export function loadTranslationPart(name: string): Promise<void> {
    const cached = pending.get(name);
    if (cached) return cached;
    const settings = (
        window as unknown as { IARF_Settings?: { translation_parts?: TranslationPartSettings } }
    ).IARF_Settings;
    const parts = settings?.translation_parts;
    const locale = parts?.locale ?? 'en_US';
    const url = parts?.urls?.[name];
    const loading = url
        ? loadScript(url).catch(() => warnMissing(name, locale))
        : Promise.resolve(warnMissing(name, locale));
    pending.set(name, loading);
    return loading;
}
