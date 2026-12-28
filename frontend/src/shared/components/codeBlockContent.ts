import { __ } from '../i18n/wordpress.ts';

/**
 * Common language identifiers are useful in the editor, but Markdown also
 * permits arbitrary language labels. Keep those labels as inert class-name
 * slugs so they remain round-trippable without becoming HTML or CSS input.
 *
 * This is a function rather than a constant because the readable labels are
 * translated, and the WordPress gettext bridge only exists while the app runs.
 * Language names are proper nouns and stay untranslated.
 */
export const commonCodeLanguages = () =>
    [
        { value: '', label: __('Plain text', 'iarf-network') },
        { value: 'json', label: 'JSON' },
        { value: 'javascript', label: 'JavaScript' },
        { value: 'typescript', label: 'TypeScript' },
        { value: 'php', label: 'PHP' },
        { value: 'css', label: 'CSS' },
        { value: 'html', label: 'HTML' },
        { value: 'shell', label: __('Shell / Bash', 'iarf-network') },
        { value: 'sql', label: 'SQL' },
        { value: 'yaml', label: 'YAML' },
    ] as const;

const CODE_LANGUAGE_PATTERN = /^[A-Za-z0-9][A-Za-z0-9._+#/-]{0,63}$/;

/**
 * Normalize a language attribute to a conservative, inert slug.
 *
 * The value is intentionally not lower-cased: preserving an imported
 * language label is part of the editor's HTML round-trip contract.
 */
export const normalizeCodeLanguage = (value: unknown): string | null => {
    const language = String(value ?? '').trim();
    return language && CODE_LANGUAGE_PATTERN.test(language) ? language : null;
};

const codeBlockSelector = 'pre > code';

/**
 * Remove unsafe language classes from code blocks while leaving all other
 * rich-text HTML and code text untouched. This runs in the browser because
 * editor content is browser-owned; when a DOM parser is unavailable the
 * caller still receives the original content rather than altering it.
 */
export const sanitizeCodeBlockHtml = (html: string): string => {
    const source = String(html ?? '');
    if (
        !source ||
        !/<pre\b/i.test(source) ||
        !/language-/i.test(source) ||
        typeof globalThis.DOMParser !== 'function'
    )
        return source;

    const document = new globalThis.DOMParser().parseFromString(source, 'text/html');
    let changed = false;

    document.querySelectorAll<HTMLElement>(codeBlockSelector).forEach((code) => {
        const originalClasses = Array.from(code.classList);
        const languageClass = originalClasses.find((className) =>
            className.startsWith('language-'),
        );
        const language = normalizeCodeLanguage(languageClass?.slice('language-'.length));
        const nextClasses = originalClasses.filter(
            (className) => !className.startsWith('language-'),
        );
        if (language) nextClasses.push(`language-${language}`);

        const nextClassName = nextClasses.join(' ');
        if (nextClassName !== code.className) {
            code.className = nextClassName;
            changed = true;
        }
    });

    return changed ? document.body.innerHTML : source;
};
