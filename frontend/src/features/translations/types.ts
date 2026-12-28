/**
 * The shapes the Network's translation review provider serves (contract
 * revision 5, base iarf/v1/translation-review), as the screens need them.
 * Field by field against inc/localization/class-translation-review-provider.php
 * and the contract's vendored examples; the provider serves no `waiting`
 * feature and no course glossary, so neither appears here.
 */

export type ReviewKind = 'activity' | 'event' | 'course' | 'session' | 'subtitle';
export type ItemState = 'missing' | 'to_review' | 'reviewed';
export type Opens = 'editor' | 'link';
export type LiveMode = 'model' | 'review';
export type Via = 'person' | 'agent';
export type PassageFormat = 'plain' | 'text' | 'html';
export type ItemFilter =
    | 'all'
    | 'missing'
    | 'to_review'
    | 'reviewed'
    | 'source_changed'
    | 'has_draft'
    | 'submitted'
    | 'suggestions'
    | 'waiting';
export type IntentName =
    | 'save'
    | 'mark_reviewed'
    | 'submit'
    | 'publish'
    | 'check'
    | 'accept'
    | 'return'
    | 'withdraw'
    | 'discard'
    | 'take_back';
export type IntentResult =
    | 'saved'
    | 'confirmed'
    | 'handed_in'
    | 'published'
    | 'checked'
    | 'accepted'
    | 'returned'
    | 'withdrawn'
    | 'restored'
    | 'discarded'
    | 'queued';
export type SuggestionState = 'open' | 'applied' | 'declined';
export type SuggestionDecision = 'applied' | 'declined';

export type ReviewPerson = {
    id: number;
    name: string;
};

export type MachineCheck = {
    at: string;
    by: ReviewPerson;
    worker: string | null;
    note: string;
    doubts: string[];
};

export type LiveVersion = {
    mode: LiveMode;
    version: number;
    published_at: string;
    published_by: ReviewPerson | null;
    worker: string | null;
    reviewed_by: ReviewPerson | null;
    reviewed_at: string | null;
    reviewed_via: Via | null;
};

export type ItemFlags = {
    source_changed: boolean;
    has_draft: boolean;
    submitted: boolean;
    /** Contract revision 5; this provider does not send it. */
    waiting?: boolean;
};

export type ItemUrls = {
    source: string | null;
    translation: string | null;
};

export type WithinRef = {
    ref: string;
    label: string;
};

export type ItemRow = {
    ref: string;
    kind: ReviewKind;
    title: string | null;
    source_title: string;
    state: ItemState;
    flags: ItemFlags;
    suggestion_count: number;
    revision: number;
    live: LiveVersion | null;
    machine_checked: MachineCheck | null;
    urls: ItemUrls;
    within: WithinRef[];
    opens: Opens;
    open_url: string | null;
    updated_at: string | null;
};

export type SummaryCounts = {
    missing: number;
    to_review: number;
    reviewed: number;
    source_changed: number;
    has_draft: number;
    submitted: number;
    suggestions: number;
    waiting?: number;
};

export type SummaryKind = {
    kind: ReviewKind;
    label: string;
    opens: Opens;
    total: number;
    counts: SummaryCounts;
};

export type SummaryLanguage = {
    language: string;
    role: 'staff' | 'editor' | 'reviewer';
    kinds: SummaryKind[];
};

export type TranslationSummary = {
    contract: number;
    owner: string;
    label: string;
    features: string[];
    languages: SummaryLanguage[];
};

export type ItemsResponse = {
    contract: number;
    owner: string;
    language: string;
    page: number;
    per_page: number;
    total: number;
    items: ItemRow[];
};

export type ReviewPassage = {
    key: string;
    label: string;
    context: string | null;
    format: PassageFormat;
    line_breaks: number | null;
    source: string;
    working: string | null;
    live: string | null;
    fingerprint: string;
    source_changed: boolean;
    /** Contract revision 5 subtitle timings; this provider sends none. */
    start_ms?: number | null;
    end_ms?: number | null;
    live_changed?: boolean;
};

export type Suggestion = {
    id: number;
    language: string;
    ref: string;
    kind: ReviewKind;
    key: string;
    fingerprint: string;
    text: string;
    note: string;
    state: SuggestionState;
    by: ReviewPerson;
    by_via: Via;
    at: string;
    decided_by: ReviewPerson | null;
    decided_via: Via | null;
    decided_at: string | null;
    decided_note: string | null;
    base_text: string | null;
};

export type CanMatrix = {
    view: boolean;
    take: boolean;
    save: boolean;
    confirm: boolean;
    submit: boolean;
    publish: boolean;
    publish_model: boolean;
    check: boolean;
    accept: boolean;
    return: boolean;
    restore: boolean;
    withdraw: boolean;
    discard: boolean;
    suggest: boolean;
    /** Contract revision 5; this provider does not send it. */
    take_back?: boolean;
};

export type HandedIn = {
    by: ReviewPerson | null;
    via: Via;
    worker: string | null;
    at: string;
    note: string;
};

export type Returned = {
    by: ReviewPerson;
    via: Via;
    at: string;
    note: string;
};

export type ReviewItem = ItemRow & {
    language: string;
    dir: 'ltr' | 'rtl';
    source_language: string;
    source_hash: string;
    passages: ReviewPassage[];
    passages_total: number;
    written_by: ReviewPerson | null;
    written_as: 'person' | 'model' | null;
    handed_in: HandedIn | null;
    returned: Returned | null;
    suggestions: Suggestion[];
    can: CanMatrix;
    next: { ref: string; title: string | null } | null;
};

export type RefusedPassage = {
    key: string;
    reason: string;
    text: string | null;
    placed: string | null;
};

export type IntentResponse = {
    contract: number;
    result: IntentResult;
    item: ReviewItem;
    /** Present only on a partial `published` or `accepted`. */
    passages?: RefusedPassage[];
};

export type ConfirmRequestItem = {
    ref: string;
    revision: number;
};

export type ConfirmResponse = {
    contract: number;
    language: string;
    results: Array<
        | { ref: string; result: 'confirmed' }
        | { ref: string; error: { code: string; message: string } }
    >;
};

export type HistoryVersion = {
    id: number;
    published_at: string;
    mode: LiveMode;
    written_by: ReviewPerson | null;
    accepted_by: ReviewPerson | null;
    accepted_via: Via | null;
    published_by: ReviewPerson | null;
    machine_checked: MachineCheck | null;
    source_hash: string;
    current: boolean;
};

export type HistoryList = {
    contract: number;
    versions: HistoryVersion[];
};

export type VersionPassage = {
    key: string;
    label: string;
    format: PassageFormat;
    text: string;
};

export type VersionResponse = {
    contract: number;
    version: HistoryVersion & { passages: VersionPassage[] };
};

export type SuggestionPassage = {
    key: string;
    label: string;
    context: string | null;
    format: PassageFormat;
    line_breaks: number | null;
    english: string;
    text: string | null;
    fingerprint: string;
    live_fingerprint: string | null;
};

export type SuggestionPassagesResponse = {
    contract: number;
    ref: string;
    kind: ReviewKind;
    title: string | null;
    language: string;
    dir: 'ltr' | 'rtl';
    passages: SuggestionPassage[];
};

export type SuggestionResponse = {
    contract: number;
    suggestion: Suggestion;
};

export type SuggestionsList = {
    contract: number;
    page: number;
    per_page: number;
    total: number;
    suggestions: Suggestion[];
};

/** One passage as an intent body carries it: only the passages that changed. */
export type IntentPassageInput = {
    key: string;
    fingerprint: string;
    text: string;
};

/** A model's second-pass check, recorded on a model publication. */
export type MachineCheckInput = {
    note?: string;
    doubts: string[];
};

/**
 * A POST to items/{ref}. Every intent carries language, intent and
 * source_hash; `check` carries `version` and `doubts` instead of `revision`
 * and passages; the rest carry `revision` (which keys beyond that each intent
 * accepts are the provider's BODY_KEYS table).
 */
export type IntentRequest = {
    language: string;
    intent: IntentName;
    source_hash: string;
    revision?: number;
    version?: number;
    passages?: IntentPassageInput[];
    note?: string;
    as?: 'person' | 'model';
    check?: MachineCheckInput;
    doubts?: string[];
    replace_person_version?: boolean;
    worker?: string;
};

export type CreateSuggestionRequest = {
    language: string;
    ref: string;
    key: string;
    fingerprint: string;
    live_fingerprint: string | null;
    text: string;
    note?: string;
};

export type SuggestionDecisionRequest = {
    state: SuggestionDecision;
    note?: string;
};

export type TranslationItemsParams = {
    language: string;
    filter?: ItemFilter;
    kind?: ReviewKind;
    search?: string;
    within?: string;
    refs?: string;
    orderby?: 'title' | 'updated';
    page?: number;
    per_page?: number;
};

export type TranslationItemParams = {
    language: string;
    filter?: ItemFilter;
    kind?: ReviewKind;
    passages?: 'all' | 'changed' | 'doubted';
    from?: number;
    limit?: number;
};

export type SuggestionListParams = {
    language: string;
    ref?: string;
    state?: SuggestionState;
    page?: number;
    per_page?: number;
};
