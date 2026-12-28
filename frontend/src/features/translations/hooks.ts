/**
 * React Query hooks for the review screens, on the builders in ./api and the
 * keys in ./queryKeys. A write invalidates the reads it can change, by key
 * prefix: the item it acted on, the queue, the summary counts, its history
 * and its suggestions. Screen state (which passages are dirty, which intent
 * the person chose) stays with TR-32b's screens.
 */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    fetchSuggestionPassages,
    fetchSuggestions,
    fetchTranslationHistory,
    fetchTranslationItem,
    fetchTranslationItems,
    fetchTranslationSummary,
    fetchTranslationVersion,
    sendSuggestion,
    postDecideSuggestion,
    postTranslationConfirm,
    postTranslationIntent,
    postTranslationRestore,
} from './api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { translationReviewKeys } from './queryKeys';
import type {
    ConfirmRequestItem,
    CreateSuggestionRequest,
    IntentRequest,
    SuggestionDecisionRequest,
    SuggestionListParams,
    TranslationItemParams,
    TranslationItemsParams,
} from './types';

export function useTranslationSummary() {
    return useQuery({
        queryKey: translationReviewKeys.summary(),
        queryFn: fetchTranslationSummary,
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
}

export function useTranslationItems(params: TranslationItemsParams) {
    return useQuery({
        queryKey: translationReviewKeys.items(params),
        queryFn: () => fetchTranslationItems(params),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        enabled: params.language !== '',
    });
}

export function useTranslationItem(ref: string, params: TranslationItemParams) {
    return useQuery({
        queryKey: translationReviewKeys.item(ref, params),
        queryFn: () => fetchTranslationItem(ref, params),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        enabled: ref !== '' && params.language !== '',
    });
}

export function useTranslationHistory(ref: string, language: string) {
    return useQuery({
        queryKey: translationReviewKeys.history(ref, language),
        queryFn: () => fetchTranslationHistory(ref, language),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        enabled: ref !== '' && language !== '',
    });
}

export function useTranslationVersion(ref: string, version: number | null, language: string) {
    return useQuery({
        queryKey: translationReviewKeys.version(ref, version ?? 0, language),
        queryFn: () => fetchTranslationVersion(ref, version ?? 0, language),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        enabled: ref !== '' && language !== '' && version !== null && version > 0,
    });
}

export function useSuggestionPassages(ref: string, language: string) {
    return useQuery({
        queryKey: translationReviewKeys.suggestionPassages(ref, language),
        queryFn: () => fetchSuggestionPassages(ref, language),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        enabled: ref !== '' && language !== '',
    });
}

export function useSuggestions(params: SuggestionListParams) {
    return useQuery({
        queryKey: translationReviewKeys.suggestions(params),
        queryFn: () => fetchSuggestions(params),
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        enabled: params.language !== '',
    });
}

function useInvalidate() {
    const queryClient = useQueryClient();
    return (keys: ReadonlyArray<readonly unknown[]>) => {
        for (const queryKey of keys)
            void queryClient.invalidateQueries({ queryKey: [...queryKey] });
    };
}

/** One act on one item (save, publish, take_back and the rest), by intent body. */
export function useTranslationIntent() {
    const invalidate = useInvalidate();
    return useMutation({
        // The review screen shows the refusal itself.
        meta: { showsOwnError: true },
        mutationFn: ({ ref, body }: { ref: string; body: IntentRequest }) =>
            postTranslationIntent(ref, body),
        onSuccess: (_data, { ref, body }) =>
            invalidate([
                ['translation-review', 'item', ref],
                translationReviewKeys.items({ language: body.language }),
                translationReviewKeys.summary(),
                translationReviewKeys.history(ref, body.language),
                translationReviewKeys.suggestions({ language: body.language }),
            ]),
    });
}

/** "Looks right" on up to fifty items at once. */
export function useTranslationConfirm() {
    const invalidate = useInvalidate();
    return useMutation({
        // The queue shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: ({ language, items }: { language: string; items: ConfirmRequestItem[] }) =>
            postTranslationConfirm({ language, items }),
        onSuccess: (_data, { language, items }) =>
            invalidate([
                translationReviewKeys.items({ language }),
                translationReviewKeys.summary(),
                ...items.map((item) => ['translation-review', 'item', item.ref] as const),
            ]),
    });
}

export function useTranslationRestore() {
    const invalidate = useInvalidate();
    return useMutation({
        // The versions screen shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: ({
            ref,
            version,
            body,
        }: {
            ref: string;
            version: number;
            body: { language: string; revision: number };
        }) => postTranslationRestore(ref, version, body),
        onSuccess: (_data, { ref, body }) =>
            invalidate([
                ['translation-review', 'item', ref],
                translationReviewKeys.items({ language: body.language }),
                translationReviewKeys.summary(),
                translationReviewKeys.history(ref, body.language),
            ]),
    });
}

/** A reader's correction on one passage, fingerprints and all. */
export function useCreateSuggestion() {
    const invalidate = useInvalidate();
    return useMutation({
        // The suggestion form shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: (body: CreateSuggestionRequest) => sendSuggestion(body),
        onSuccess: (_data, body) =>
            invalidate([
                translationReviewKeys.suggestions({ language: body.language, ref: body.ref }),
                ['translation-review', 'item', body.ref],
            ]),
    });
}

export function useDecideSuggestion() {
    const invalidate = useInvalidate();
    return useMutation({
        // The dismiss action shows its failure; the bulk path reports its own.
        meta: { showsOwnError: true },
        mutationFn: ({ id, body }: { id: number; body: SuggestionDecisionRequest }) =>
            postDecideSuggestion(id, body),
        onSuccess: (data) =>
            invalidate([
                translationReviewKeys.suggestions({ language: data.suggestion.language }),
                ['translation-review', 'item', data.suggestion.ref],
            ]),
    });
}
