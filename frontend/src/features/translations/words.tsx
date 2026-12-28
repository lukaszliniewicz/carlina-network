/**
 * The screens' words: the contract's shared wording by its English text (the generated
 * SINGLE and PLURAL maps, context `translation review`, domain `iarf-network`), the few
 * words of the Network's own, and names and dates in the interface language. Every
 * shared string is looked up by its exact msgid, which TypeScript checks.
 */
import { Fragment, createElement, type ReactNode } from 'react';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale, formatDateTime, languageName as nameIn } from '@/shared/i18n';
import { PLURAL, SINGLE } from './reviewWording';
import type { ReviewPassage, ReviewPerson, Via } from './types';

export type SingleId = keyof typeof SINGLE;
export type PluralId = keyof typeof PLURAL;

/** sprintf over a template whose placeholders are known only at run time. */
const fillText = (template: string, values: (string | number)[]): string =>
    (sprintf as (format: string, ...args: (string | number)[]) => string)(template, ...values);

/** A shared string, filled with plain values. */
export function word(msgid: SingleId, ...values: (string | number)[]): string {
    const template: string = SINGLE[msgid]();
    return values.length ? fillText(template, values) : template;
}

/** A shared plural string for `count`, filled with `values` or with the count. */
export function n(msgid: PluralId, count: number, ...values: (string | number)[]): string {
    return fillText(PLURAL[msgid](count), values.length ? values : [count]);
}

/** A template whose placeholders take elements: cut at each `%s`, `%d` or `%1$s`. */
export function fill(template: string, ...values: ReactNode[]): ReactNode {
    const parts: ReactNode[] = [];
    let next = 0;
    let last = 0;
    template.replace(
        /%(?:(\d+)\$)?([sd])/g,
        (match: string, position: string | undefined, _type: string, offset: number) => {
            parts.push(template.slice(last, offset));
            parts.push(values[position ? Number(position) - 1 : next++]);
            last = offset + match.length;
            return match;
        },
    );
    parts.push(template.slice(last));
    // Passed as separate children, so the pieces need no keys.
    return createElement(
        Fragment,
        null,
        ...parts.filter((part) => part !== '' && part !== null && part !== undefined),
    );
}

/** A shared string whose values are elements (a title or a note in its own language). */
export const tx = (msgid: SingleId, ...values: ReactNode[]): ReactNode =>
    fill(SINGLE[msgid](), ...values);

/** The Network's own words on these screens, beside the shared wording. */
export const own = {
    loadFailed: () => __('This page could not be loaded.', 'iarf-network'),
    notTaken: () =>
        /* translators: In the reader's "Suggest a correction" form, when the site refuses the post on opening: it went private, or its translation is no longer live. */
        __('Corrections cannot be suggested on this post.', 'iarf-network'),
    failed: () =>
        /* translators: After an action on translations that the site refused for an unexpected reason or could not receive. */
        __('That did not work. Please try again.', 'iarf-network'),
    leave: () => __('Leave without saving?', 'iarf-network'),
    leaveButton: () => __('Leave without saving', 'iarf-network'),
    lose: () =>
        /* translators: Asked before leaving a translation, or sending it back, withdrawing it or deleting its draft, while corrections typed on it are not saved. */
        __('Your corrections are not saved and will be lost.', 'iarf-network'),
    discardChanges: () => __('Discard changes', 'iarf-network'),
    replaceDraft: () =>
        /* translators: Asked before restoring an earlier version of a translation over a draft that is waiting. */
        __('A draft is waiting. Restoring this version replaces it. Go on?', 'iarf-network'),
    deleteDraft: () =>
        /* translators: A button: delete the saved draft of a translation, keeping the text that is on the site. */
        __('Delete the draft', 'iarf-network'),
    deleteDraftQuestion: () =>
        /* translators: Asked before deleting the saved draft of a translation. */
        __('Delete the saved draft? The text on the site stays as it is.', 'iarf-network'),
    draftDeleted: () =>
        /* translators: In the status line after the saved draft of a translation was deleted. */
        __('Draft deleted.', 'iarf-network'),
    courseLine: () =>
        /* translators: Under a course or a session in the list of translations: its translation is reviewed on another screen. */
        __('Courses and sessions are reviewed in the course workspace.', 'iarf-network'),
    alreadySent: () =>
        /* translators: A reader sent the same correction of a translated post a second time. */
        __('You have already sent this suggestion. The editors have it.', 'iarf-network'),
    moreWaiting: (count: number) =>
        sprintf(
            /* translators: %d: how many more readers' suggestions wait on this translation beyond those shown beside its passages. */
            _n(
                '%d more suggestion is waiting. It will show here once some of these are dismissed or published.',
                '%d more suggestions are waiting. They will show here as these are dismissed or published.',
                count,
                'iarf-network',
            ),
            count,
        ),
};

/** The passage reasons that have words of their own (contract section 8). */
export const KNOWN_REASONS = new Set([
    'markup_changed',
    'not_plain',
    'line_breaks',
    'empty',
    'too_long',
    'invalid_text',
    'unknown_passage',
    'source_changed',
    'moved',
    'person_passage',
    'same_as_live',
    'live_changed',
]);

/** A refused passage's reason in words (contract section 8). */
export function reasonWords(reason: string | null, passage?: Pick<ReviewPassage, 'line_breaks'>) {
    switch (reason) {
        case 'markup_changed':
            return word('Keep the links and formatting as they are.');
        case 'not_plain':
            return word('Use plain text here.');
        case 'line_breaks':
            return typeof passage?.line_breaks === 'number'
                ? n('Keep %d line break.', passage.line_breaks)
                : word('Use plain text here.');
        case 'empty':
            return word('This cannot be empty.');
        case 'too_long':
            return word('This is too long.');
        case 'invalid_text':
            return word('This contains characters that cannot be saved.');
        case 'unknown_passage':
            return word('This passage is no longer in the English.');
        case 'source_changed':
            return word('The English of this passage changed.');
        case 'moved':
            return word('The English was rearranged, and your text was put where it now belongs.');
        case 'live_changed':
            return SINGLE['Changed meanwhile']();
        case 'person_passage':
            return word('A person reviewed this version. Ask staff before an agent replaces it.');
        case 'same_as_live':
            return word('This is the same as the text on the page.');
        default:
            return word('Something went wrong. Your text is still here.');
    }
}

/** Codes that mean the person's sign-in has ended. */
export const SIGNED_OUT = [
    'review_not_signed_in',
    'rest_cookie_invalid_nonce',
    'rest_not_logged_in',
];

/** The words for a refusal of an act on an item, whose text is kept. */
export function refusalWords(code: string): string {
    switch (code) {
        case 'review_conflict':
            return word(
                'Someone saved this while you were working. Your text is kept under each passage, so you can compare it with theirs.',
            );
        case 'review_source_changed':
            return word(
                'The English changed while you were working. Your text is kept; the passages marked below need a look.',
            );
        case 'review_person_version_present':
            return word('A person reviewed this version. Ask staff before an agent replaces it.');
        case 'review_state_invalid':
            return word('Someone changed it meanwhile');
        case 'review_forbidden':
            return word('You cannot do this.');
        case 'review_requires_person':
            return word(
                'This needs a person’s own sign-in. Open the page in your browser and try again.',
            );
        case 'offline':
            return word('Could not reach the site. Your text is still here.');
        default:
            return SIGNED_OUT.includes(code)
                ? word('Sign in to review translations.')
                : word('Something went wrong. Your text is still here.');
    }
}

/** The words for a refusal with no typed text at stake (lists, versions, decisions). */
export function failureWords(code: string): string {
    if (SIGNED_OUT.includes(code)) return word('Sign in to review translations.');
    if (code === 'review_forbidden' || code === 'review_language_unknown')
        return word('You cannot do this.');
    if (code === 'review_not_found')
        return word('This could not be found. It may have been removed or made private.');
    if (code === 'review_requires_person')
        return word(
            'This needs a person’s own sign-in. Open the page in your browser and try again.',
        );
    if (code === 'review_conflict' || code === 'review_state_invalid')
        return word('Someone changed it meanwhile');
    if (code === 'offline') return word('Could not reach the site. Your text is still here.');
    return own.failed();
}

// ------------------------------------------------------------------
// Names and dates in the interface language
// ------------------------------------------------------------------

/** The interface language's tag, as the app reads it. */
export function interfaceLang(): string {
    const settings = window.IARF_Settings;
    return String(
        settings?.localeContext?.htmlLang ||
            settings?.interface_language ||
            settings?.locale ||
            document.documentElement.lang ||
            'en',
    ).replace(/_/g, '-');
}

/**
 * A language's name as written mid-sentence in the interface language ("Polish" in
 * English, "polski" in Polish), as the shared wording asks.
 */
export const languageName = (tag: string): string => nameIn(tag, tag);

/** A language's own name, as a language tab and a column head show it ("Polski"). */
export function ownName(tag: string): string {
    let name = tag;
    try {
        name = new Intl.DisplayNames([tag], { type: 'language' }).of(tag) || tag;
    } catch {
        name = tag;
    }
    return name.charAt(0).toLocaleUpperCase(tag) + name.slice(1);
}

/** A day: "3 December", with the year when it is not this year. */
export function day(value: string | null | undefined): string {
    const date = new Date(value || '');
    if (Number.isNaN(date.getTime())) return '';
    const sameYear = date.getFullYear() === new Date().getFullYear();
    return formatDateTime(
        date,
        sameYear ? { day: 'numeric', month: 'long' } : { dateStyle: 'long' },
    );
}

/** A day with its year: "3 December 2026". */
export const fullDay = (value: string | null | undefined): string =>
    value ? formatDateTime(value, { dateStyle: 'long' }) : '';

/** A person's name for an act, marked when an agent did it on their instruction. */
export function actor(person: ReviewPerson | null | undefined, via?: Via | null): string {
    if (!person || !person.name) return '';
    return via === 'agent' ? word('%s (through an agent)', person.name) : person.name;
}

/** The locale dates and names are formatted with (exported for the tests' sake). */
export const formatLocale = displayLocale;
