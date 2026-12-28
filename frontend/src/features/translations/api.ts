/**
 * The Network's translation review data layer: request builders and the
 * calls that send them, on the app's axios client (baseURL is the REST root,
 * see api/client.ts). The builders are pure and say exactly what the provider
 * registers in class-translation-review-provider.php's route table: method,
 * path under iarf/v1/translation-review, query parameter names, and body keys
 * per intent (its BODY_KEYS table). Undefined fields are left out entirely.
 */
// Relative, like deviceTimezoneSync's client import, so the node tests can load this module.
import client, { silentRequestConfig } from '../../api/client.ts';
import type {
    ConfirmRequestItem,
    ConfirmResponse,
    CreateSuggestionRequest,
    HistoryList,
    IntentRequest,
    IntentResponse,
    ItemsResponse,
    ReviewItem,
    SuggestionDecisionRequest,
    SuggestionListParams,
    SuggestionPassagesResponse,
    SuggestionResponse,
    SuggestionsList,
    TranslationItemParams,
    TranslationItemsParams,
    TranslationSummary,
    VersionResponse,
} from './types';

export const TRANSLATION_REVIEW_BASE = 'iarf/v1/translation-review';

export type TranslationReviewRequest<Body = unknown> = {
    method: 'GET' | 'POST';
    path: string;
    params?: Record<string, string | number>;
    body?: Body;
};

type Defined<T extends Record<string, unknown>> = {
    [K in keyof T]: Exclude<T[K], undefined>;
};

function defined<T extends Record<string, unknown>>(value: T): Defined<T> {
    return Object.fromEntries(
        Object.entries(value).filter(([, field]) => field !== undefined),
    ) as Defined<T>;
}

const itemsPath = (ref: string) => `${TRANSLATION_REVIEW_BASE}/items/${encodeURIComponent(ref)}`;

// Readers

export function summaryRequest(): TranslationReviewRequest {
    return { method: 'GET', path: `${TRANSLATION_REVIEW_BASE}/summary` };
}

export function itemsRequest(params: TranslationItemsParams): TranslationReviewRequest {
    return {
        method: 'GET',
        path: `${TRANSLATION_REVIEW_BASE}/items`,
        params: defined({ ...params }),
    };
}

export function itemRequest(ref: string, params: TranslationItemParams): TranslationReviewRequest {
    return { method: 'GET', path: itemsPath(ref), params: defined({ ...params }) };
}

export function historyRequest(ref: string, language: string): TranslationReviewRequest {
    return {
        method: 'GET',
        path: `${itemsPath(ref)}/history`,
        params: { language },
    };
}

export function versionRequest(
    ref: string,
    version: number,
    language: string,
): TranslationReviewRequest {
    return {
        method: 'GET',
        path: `${itemsPath(ref)}/history/${version}`,
        params: { language },
    };
}

export function suggestionPassagesRequest(ref: string, language: string): TranslationReviewRequest {
    return {
        method: 'GET',
        path: `${TRANSLATION_REVIEW_BASE}/suggestions/passages`,
        params: { ref, language },
    };
}

export function suggestionsRequest(params: SuggestionListParams): TranslationReviewRequest {
    return {
        method: 'GET',
        path: `${TRANSLATION_REVIEW_BASE}/suggestions`,
        params: defined({ ...params }),
    };
}

// Writes

export function intentRequest(
    ref: string,
    body: IntentRequest,
): TranslationReviewRequest<IntentRequest> {
    return { method: 'POST', path: itemsPath(ref), body: defined({ ...body }) };
}

export function confirmRequest(body: {
    language: string;
    items: ConfirmRequestItem[];
}): TranslationReviewRequest<typeof body> {
    return { method: 'POST', path: `${TRANSLATION_REVIEW_BASE}/confirm`, body };
}

export function restoreRequest(
    ref: string,
    version: number,
    body: { language: string; revision: number },
): TranslationReviewRequest<typeof body> {
    return {
        method: 'POST',
        path: `${itemsPath(ref)}/history/${version}/restore`,
        body,
    };
}

export function createSuggestionRequest(
    body: CreateSuggestionRequest,
): TranslationReviewRequest<CreateSuggestionRequest> {
    return {
        method: 'POST',
        path: `${TRANSLATION_REVIEW_BASE}/suggestions`,
        body: defined({ ...body }),
    };
}

export function decideSuggestionRequest(
    id: number,
    body: SuggestionDecisionRequest,
): TranslationReviewRequest<SuggestionDecisionRequest> {
    return {
        method: 'POST',
        path: `${TRANSLATION_REVIEW_BASE}/suggestions/${id}`,
        body: defined({ ...body }),
    };
}

// Calls

// Review calls are silent (anatomy 7.3): a refusal is said once, in the screen. The
// shell still speaks for a sign-in that ended or an account that changed.
async function sendWithStatus<T>(
    request: TranslationReviewRequest,
): Promise<{ status: number; data: T }> {
    const response =
        request.method === 'GET'
            ? await client.get<T>(request.path, {
                  params: request.params,
                  ...silentRequestConfig(),
              })
            : await client.post<T>(request.path, request.body, silentRequestConfig());
    return { status: response.status, data: response.data };
}

async function send<T>(request: TranslationReviewRequest): Promise<T> {
    return (await sendWithStatus<T>(request)).data;
}

export const fetchTranslationSummary = () => send<TranslationSummary>(summaryRequest());

export const fetchTranslationItems = (params: TranslationItemsParams) =>
    send<ItemsResponse>(itemsRequest(params));

export const fetchTranslationItem = (ref: string, params: TranslationItemParams) =>
    send<ReviewItem>(itemRequest(ref, params));

export const fetchTranslationHistory = (ref: string, language: string) =>
    send<HistoryList>(historyRequest(ref, language));

export const fetchTranslationVersion = (ref: string, version: number, language: string) =>
    send<VersionResponse>(versionRequest(ref, version, language));

export const fetchSuggestionPassages = (ref: string, language: string) =>
    send<SuggestionPassagesResponse>(suggestionPassagesRequest(ref, language));

export const fetchSuggestions = (params: SuggestionListParams) =>
    send<SuggestionsList>(suggestionsRequest(params));

export const postTranslationIntent = (ref: string, body: IntentRequest) =>
    send<IntentResponse>(intentRequest(ref, body));

export const postTranslationConfirm = (body: { language: string; items: ConfirmRequestItem[] }) =>
    send<ConfirmResponse>(confirmRequest(body));

export const postTranslationRestore = (
    ref: string,
    version: number,
    body: { language: string; revision: number },
) => send<IntentResponse>(restoreRequest(ref, version, body));

export const postCreateSuggestion = (body: CreateSuggestionRequest) =>
    send<SuggestionResponse>(createSuggestionRequest(body));

/**
 * A reader's suggestion, saying whether it was new (201) or the same text the reader
 * already sent while it is still open (200, the existing suggestion, contract 7.6 step 6).
 */
export async function sendSuggestion(
    body: CreateSuggestionRequest,
): Promise<SuggestionResponse & { created: boolean }> {
    const { status, data } = await sendWithStatus<SuggestionResponse>(
        createSuggestionRequest(body),
    );
    return { ...data, created: status !== 200 };
}

export const postDecideSuggestion = (id: number, body: SuggestionDecisionRequest) =>
    send<SuggestionResponse>(decideSuggestionRequest(id, body));
