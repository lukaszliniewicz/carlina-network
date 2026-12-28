import { __, sprintf } from '../../../shared/i18n/wordpress.ts';

export interface EventLanguageChoice {
    code: string;
    name: string;
}

export interface EventLanguageChoices {
    default: string;
    languages: EventLanguageChoice[];
}

/**
 * Language choices for an event form, or null while event translations are
 * switched off (the form then shows no field). A stored language the registry
 * no longer offers stays listed, so an unrelated edit neither drops nor
 * rejects it.
 */
export function eventLanguageOptions(
    choices: EventLanguageChoices | null | undefined,
    current?: string,
): EventLanguageChoices | null {
    if (!choices || !Array.isArray(choices.languages)) return null;
    const languages = choices.languages.filter((language) => Boolean(language.code));
    if (current && !languages.some((language) => language.code === current)) {
        languages.push({
            code: current,
            name: sprintf(__('%s (not enabled)', 'iarf-network'), current),
        });
    }
    return { default: choices.default, languages };
}

/**
 * The `content_language` part of an event write. A new event always states
 * its language; an edit sends it only when the editor changed it, so saving
 * never turns the site default into a stored value by accident.
 */
export function eventLanguagePayload(
    choices: EventLanguageChoices | null,
    isEdit: boolean,
    changed: boolean,
    value: string,
): { content_language?: string } {
    if (!choices || !value) return {};
    if (isEdit && !changed) return {};
    return { content_language: value };
}
