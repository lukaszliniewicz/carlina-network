/**
 * The screens' decisions, kept pure so unit tests can read them directly: counts, the
 * language the start opens in, what an item offers from its `can` (contract section
 * 7.3, never guessed), the intent bodies a person's browser sends, and which readers'
 * suggestions a publication settles (anatomy 3.11). No imports but types and the
 * passage editor's pure helpers.
 */
import {
    gapsOf,
    serialize,
} from '../../../../wp-content/plugins/iarf-network/inc/review-v1/ui/passage-editor.js';
import type {
    CreateSuggestionRequest,
    IntentPassageInput,
    IntentRequest,
    ItemRow,
    ReviewItem,
    ReviewPassage,
    Suggestion,
    SuggestionDecisionRequest,
    SuggestionPassage,
    SummaryCounts,
    SummaryKind,
    SummaryLanguage,
    TranslationSummary,
} from './types';

export type Counts = Required<Omit<SummaryCounts, 'waiting'>> & { all: number };

/** Counts added over several kinds, with `all` the total. */
export function addCounts(kinds: readonly SummaryKind[]): Counts {
    const total: Counts = {
        all: 0,
        missing: 0,
        to_review: 0,
        reviewed: 0,
        source_changed: 0,
        has_draft: 0,
        submitted: 0,
        suggestions: 0,
    };
    for (const kind of kinds) {
        total.all += kind.total;
        for (const name of [
            'missing',
            'to_review',
            'reviewed',
            'source_changed',
            'has_draft',
            'submitted',
            'suggestions',
        ] as const)
            total[name] += Number(kind.counts[name]) || 0;
    }
    return total;
}

/** The summary's entry for one language, or null. */
export const entryFor = (summary: TranslationSummary, language: string | null) =>
    summary.languages.find((entry) => entry.language === language) ?? null;

const hasWork = (entry: SummaryLanguage) => {
    const counts = addCounts(entry.kinds);
    return counts.to_review + counts.submitted + counts.source_changed > 0;
};

/**
 * The language the start opens in: the interface language when it holds something to
 * review, else the first that does, else the interface language or the first.
 */
export function startLanguage(summary: TranslationSummary, interfaceTag: string): string | null {
    const primary = interfaceTag.split(/[-_]/)[0]?.toLowerCase() ?? '';
    const own = summary.languages.find((entry) => entry.language.toLowerCase() === primary) ?? null;
    return (
        [own, ...summary.languages].find((entry) => entry && hasWork(entry))?.language ??
        own?.language ??
        summary.languages[0]?.language ??
        null
    );
}

// ------------------------------------------------------------------
// What an item offers (section 7.3), in the action bar's order
// ------------------------------------------------------------------

export type ItemAction =
    'open' | 'accept' | 'return' | 'publish' | 'submit' | 'confirm' | 'save' | 'suggest' | 'skip';

export interface OfferedAction {
    action: ItemAction;
    kind: 'primary' | 'default' | 'quiet';
}

type ItemFacts = Pick<
    ReviewItem,
    'can' | 'flags' | 'handed_in' | 'opens' | 'open_url' | 'state' | 'next'
>;

/** Whether the person reads what someone handed in, to accept it or send it back. */
export function isReviewing(item: Pick<ReviewItem, 'can' | 'flags' | 'handed_in'>): boolean {
    return Boolean(item.flags.submitted && item.handed_in && item.can.accept);
}

/** Whether the passages can be changed here. */
export function isEditable(item: Pick<ReviewItem, 'can' | 'flags' | 'handed_in' | 'opens'>) {
    return item.opens !== 'link' && (isReviewing(item) || item.can.save);
}

/**
 * The action bar's buttons, in order, with at most one filled: the next step.
 * `changed` is whether the person changed a passage in this visit.
 */
export function itemActions(item: ItemFacts, changed: boolean): OfferedAction[] {
    const can = item.can;
    const out: OfferedAction[] = [];
    if (item.opens === 'link') {
        if (item.open_url) out.push({ action: 'open', kind: 'primary' });
        return out;
    }
    const draft = item.flags.has_draft;
    if (isReviewing(item)) {
        out.push({ action: 'accept', kind: 'primary' });
        if (can.return) out.push({ action: 'return', kind: 'default' });
    } else {
        // Publishing needs a text to publish: the provider refuses an unchanged one.
        if (can.publish && (changed || draft)) out.push({ action: 'publish', kind: 'primary' });
        else if (!can.publish && can.submit && (changed || draft))
            out.push({ action: 'submit', kind: 'primary' });
        else if (
            can.confirm &&
            !changed &&
            !draft &&
            item.state === 'to_review' &&
            !item.flags.source_changed
        )
            out.push({ action: 'confirm', kind: 'primary' });
        if (can.save && changed) out.push({ action: 'save', kind: 'default' });
        // A read-only item (anatomy 7.1): a reader's form instead of the editor.
        if (!can.save && can.suggest) out.push({ action: 'suggest', kind: 'default' });
    }
    if (item.next) out.push({ action: 'skip', kind: 'quiet' });
    return out;
}

/** Whether a row may be ticked for "Looks right": live text no one has confirmed, nothing pending. */
export function confirmable(row: Pick<ItemRow, 'state' | 'opens' | 'flags'>): boolean {
    return (
        row.state === 'to_review' &&
        row.opens === 'editor' &&
        !row.flags.source_changed &&
        !row.flags.has_draft &&
        !row.flags.submitted &&
        !row.flags.waiting
    );
}

// ------------------------------------------------------------------
// Bodies (section 7.4): a person's acts from a browser; none says `as: model`
// ------------------------------------------------------------------

export type IntentBase = Pick<IntentRequest, 'language' | 'source_hash'> & { revision: number };

/** What every intent on this item carries, as it was last read. */
export const intentBase = (item: Pick<ReviewItem, 'language' | 'source_hash' | 'revision'>) => ({
    language: item.language,
    source_hash: item.source_hash,
    revision: item.revision,
});

export const saveBody = (base: IntentBase, passages: IntentPassageInput[]): IntentRequest => ({
    ...base,
    intent: 'save',
    passages,
});

export const markReviewedBody = (base: IntentBase): IntentRequest => ({
    ...base,
    intent: 'mark_reviewed',
});

export const submitBody = (base: IntentBase, passages: IntentPassageInput[]): IntentRequest => ({
    ...base,
    intent: 'submit',
    passages,
    note: '',
});

export const publishBody = (base: IntentBase, passages: IntentPassageInput[]): IntentRequest => ({
    ...base,
    intent: 'publish',
    as: 'person',
    passages,
});

export const acceptBody = (base: IntentBase, passages: IntentPassageInput[]): IntentRequest => ({
    ...base,
    intent: 'accept',
    passages,
});

export const returnBody = (base: IntentBase, note: string): IntentRequest => ({
    ...base,
    intent: 'return',
    note: note.trim().slice(0, 2000),
});

export const withdrawBody = (base: IntentBase): IntentRequest => ({ ...base, intent: 'withdraw' });

export const discardBody = (base: IntentBase): IntentRequest => ({ ...base, intent: 'discard' });

/** A reader's suggestion on one passage, as the passages read gave it; the note only when written. */
export function suggestionBody(
    where: { language: string; ref: string },
    passage: Pick<SuggestionPassage, 'key' | 'fingerprint' | 'live_fingerprint'>,
    text: string,
    note = '',
): CreateSuggestionRequest {
    const body: CreateSuggestionRequest = {
        language: where.language,
        ref: where.ref,
        key: passage.key,
        fingerprint: passage.fingerprint,
        live_fingerprint: passage.live_fingerprint ?? null,
        text,
    };
    const written = note.trim().slice(0, 2000);
    if (written) body.note = written;
    return body;
}

/** A decision on a suggestion, with the note only when one was written. */
export function decisionBody(state: 'applied' | 'declined', note = ''): SuggestionDecisionRequest {
    const written = note.trim().slice(0, 2000);
    return written ? { state, note: written } : { state };
}

/**
 * Whether a refused decision still settled what was asked: `review_suggestion_decided`
 * carrying the suggestion already in the state that was sent counts as done (section 7.6).
 */
export function decisionSettled(
    code: string,
    data: { suggestion?: Partial<Suggestion> } | null | undefined,
    state: 'applied' | 'declined',
): boolean {
    return code === 'review_suggestion_decided' && data?.suggestion?.state === state;
}

// ------------------------------------------------------------------
// Readers' suggestions beside their passage (anatomy 3.11)
// ------------------------------------------------------------------

/** A passage's open suggestions, oldest first, as the item gives them. */
export const suggestionsOf = (item: Pick<ReviewItem, 'suggestions'>, key: string) =>
    item.suggestions.filter((suggestion) => suggestion.key === key && suggestion.state === 'open');

/** How many open suggestions wait beyond those the item embeds. */
export function waitingBeyond(item: Pick<ReviewItem, 'suggestions' | 'suggestion_count'>) {
    const shown = item.suggestions.filter((suggestion) => suggestion.state === 'open').length;
    return Math.max(0, item.suggestion_count - shown);
}

/** A text as the passage editor writes it back, so two spellings of the same markup match. */
function canonicalText(
    passage: Pick<ReviewPassage, 'format' | 'source'>,
    text: string | null,
): string | null {
    if (text === null) return null;
    if (passage.format !== 'html') return text;
    return serialize(passage.source, gapsOf(passage.source, text).gaps);
}

/**
 * The open suggestions to mark applied once a publish or an accept went through: each
 * whose passage went live with the text "Use this" last loaded there in this visit,
 * changed afterwards or not, or with exactly its text. `sent` is the act's passages;
 * `used` maps a passage's key to the id of the suggestion last used on it.
 */
export function appliedAfterPublish(
    item: Pick<ReviewItem, 'passages' | 'suggestions'>,
    sent: readonly { key: string; text: string }[],
    used: ReadonlyMap<string, number>,
): number[] {
    const passages = new Map(item.passages.map((passage) => [passage.key, passage]));
    const live = new Map<string, string | null>(
        item.passages.map((passage) => [passage.key, passage.working ?? passage.live]),
    );
    for (const one of sent) live.set(one.key, one.text);
    const sentKeys = new Set(sent.map((one) => one.key));
    return item.suggestions
        .filter((suggestion) => {
            const passage = passages.get(suggestion.key);
            if (!passage || suggestion.state !== 'open') return false;
            if (used.get(suggestion.key) === suggestion.id && sentKeys.has(suggestion.key))
                return true;
            const text = live.get(suggestion.key) ?? null;
            return (
                text !== null &&
                canonicalText(passage, text) === canonicalText(passage, suggestion.text)
            );
        })
        .map((suggestion) => suggestion.id);
}

/**
 * The page a queue moves to when its page came back empty while the queue still has rows:
 * the last page, once confirming the last rows of the last page has emptied it. Null otherwise.
 */
export function pageToGoTo(
    total: number,
    rows: number,
    page: number,
    perPage: number,
): number | null {
    if (rows > 0 || total <= 0) return null;
    const last = Math.ceil(total / perPage);
    return last < page ? last : null;
}
