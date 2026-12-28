import type { Course } from '@/types';

export interface TranslationAccess {
    read?: boolean;
    can_translate?: boolean;
    can_submit_review?: boolean;
    can_approve?: boolean;
    editable?: string[] | 'all';
    submittable?: string[] | 'all';
    approvable?: string[] | 'all';
}

/**
 * Whether the translation workspace offers `language` to this reader: an editor gets every
 * target, a translator their assigned languages (all of them while the server sends no list).
 * The server checks again on every read and write.
 */
export const workspaceOffersLanguage = (
    capabilities: Course['capabilities'] | undefined,
    language: string,
): boolean => {
    if (capabilities?.can_manage_course) return true;
    const access = capabilities?.translation_access;
    if (access) {
        return Object.keys(access).some((code) => code.toLowerCase() === language.toLowerCase());
    }
    const assigned = capabilities?.assigned_translation_languages;
    if (!assigned?.length) return true;
    return assigned.some((code) => code.toLowerCase() === language.toLowerCase());
};

/** The per-language access answer for one language, when the server sends it. */
export const translationAccessFor = (
    capabilities: Course['capabilities'] | undefined,
    language: string,
): TranslationAccess | undefined => {
    const access = capabilities?.translation_access;
    if (!access || !language) return undefined;
    const key = Object.keys(access).find((code) => code.toLowerCase() === language.toLowerCase());
    return key ? access[key] : undefined;
};

/** Whether one entity key is covered by an "all"-or-list answer. */
export const entityCovered = (answer: string[] | 'all' | undefined, entityKey: string): boolean =>
    answer === 'all' || Boolean(answer?.includes(entityKey));

/**
 * Whether this entity's target text may be edited: the server's per-language
 * editable list decides when it is sent; otherwise the course-level flags.
 */
export const entityEditable = (
    access: TranslationAccess | undefined,
    entityKey: string,
    fallback: boolean,
): boolean => {
    if (!access) return fallback;
    if (access.editable !== undefined) return entityCovered(access.editable, entityKey);
    return Boolean(access.can_translate);
};

/** Whether this entity may be handed in for review in this language. */
export const entitySubmittable = (
    access: TranslationAccess | undefined,
    entityKey: string,
    fallback: boolean,
): boolean => {
    if (!access) return fallback;
    if (!access.can_submit_review) return false;
    if (access.submittable !== undefined) return entityCovered(access.submittable, entityKey);
    return entityEditable(access, entityKey, fallback);
};

/** Whether this entity may be approved in this language. */
export const entityApprovable = (
    access: TranslationAccess | undefined,
    entityKey: string,
    fallback: boolean,
): boolean => {
    if (!access) return fallback;
    if (!access.can_approve) return false;
    if (access.approvable !== undefined) return entityCovered(access.approvable, entityKey);
    return fallback;
};
