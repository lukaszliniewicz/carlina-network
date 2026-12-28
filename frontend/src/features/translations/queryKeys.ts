import type { SuggestionListParams, TranslationItemParams, TranslationItemsParams } from './types';

/**
 * Query keys for the review screens, scoped as the LMS scopes its course
 * queries: the operation first (`translation-review` names the provider),
 * then the language, ref and paging a read depends on, so one screen's
 * invalidation cannot broaden into another's. Prefixes of these keys are
 * what a mutation invalidates.
 */
export const translationReviewKeys = {
    summary: () => ['translation-review', 'summary'] as const,
    items: (params: TranslationItemsParams) => ['translation-review', 'items', params] as const,
    item: (ref: string, params: TranslationItemParams) =>
        ['translation-review', 'item', ref, params] as const,
    history: (ref: string, language: string) =>
        ['translation-review', 'history', ref, language] as const,
    version: (ref: string, version: number, language: string) =>
        ['translation-review', 'version', ref, version, language] as const,
    suggestions: (params: SuggestionListParams) =>
        ['translation-review', 'suggestions', params] as const,
    suggestionPassages: (ref: string, language: string) =>
        ['translation-review', 'suggestion-passages', ref, language] as const,
};
