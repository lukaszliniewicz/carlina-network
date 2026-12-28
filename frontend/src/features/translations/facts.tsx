/**
 * The facts line of rows and items, the counts of the start, how a version went live and
 * who suggested what, in words (anatomy 3.4, 3.5 and 3.11). Plain functions beside the
 * components that show them.
 */
import type { ReactNode } from 'react';
import type { Counts } from './logic';
import type { HistoryVersion, ItemRow, LiveVersion, Suggestion } from './types';
import { actor, day, n, word, type SingleId } from './words';

const STATE_WORDS = {
    missing: 'Not translated',
    to_review: 'To review',
    reviewed: 'Reviewed',
} as const satisfies Record<string, SingleId>;
const FLAG_WORDS = {
    source_changed: 'English changed',
    has_draft: 'Draft',
    submitted: 'Handed in',
    waiting: 'Waiting to be applied',
} as const satisfies Record<string, SingleId>;

/** How the live text went live, in words: a person's review, or a model's publication. */
function liveWords(live: LiveVersion | null): string | null {
    if (!live) return null;
    if (live.reviewed_by)
        return word(
            'Reviewed by %1$s on %2$s',
            actor(live.reviewed_by, live.reviewed_via),
            day(live.reviewed_at || live.published_at),
        );
    return word('Published by a model on %s', day(live.published_at));
}

/** The state words, flags and facts of an item or a row. */
export function itemFacts(
    item: Pick<ItemRow, 'state' | 'machine_checked' | 'flags' | 'suggestion_count' | 'live'>,
    suggestions: boolean,
): ReactNode[] {
    return [
        <span key="state" className={`iarf-review-state iarf-review-state--${item.state}`}>
            {word(STATE_WORDS[item.state])}
        </span>,
        item.machine_checked ? (
            <span key="checked">{word('Checked by a second model')}</span>
        ) : null,
        ...(['source_changed', 'has_draft', 'submitted', 'waiting'] as const)
            .filter((flag) => item.flags[flag])
            .map((flag) => (
                <span key={flag} className={`iarf-review-flag iarf-review-flag--${flag}`}>
                    {word(FLAG_WORDS[flag])}
                </span>
            )),
        suggestions && item.suggestion_count > 0 ? (
            <span key="suggestions">{n('%d suggestion', item.suggestion_count)}</span>
        ) : null,
        item.live ? <span key="live">{liveWords(item.live)}</span> : null,
    ];
}

/** What is left and what is done, in words. */
export function countWords(
    counts: Omit<Counts, 'all'>,
    total: number,
    suggestions: boolean,
): string[] {
    const words: string[] = [];
    if (!counts.to_review && !counts.missing && total > 0)
        words.push(word('Nothing left to review.'));
    if (counts.to_review) words.push(n('%d to review', counts.to_review));
    if (counts.reviewed) words.push(n('%d reviewed', counts.reviewed));
    if (counts.source_changed) words.push(n('%d with the English changed', counts.source_changed));
    if (counts.missing) words.push(n('%d not translated', counts.missing));
    if (counts.submitted) words.push(n('%d handed in', counts.submitted));
    if (suggestions && counts.suggestions) words.push(n('%d with suggestions', counts.suggestions));
    return words;
}

/** How a version went live, in words; a person's act through an agent is marked. */
export function versionByline(version: HistoryVersion): string {
    const accepter = version.accepted_by ? actor(version.accepted_by, version.accepted_via) : '';
    if (version.mode === 'review') {
        if (!version.written_by && accepter)
            return word('Written by a model, accepted by %s', accepter);
        if (version.written_by && accepter && version.written_by.id === version.accepted_by?.id)
            return word('Written and published by %s', accepter);
        if (version.written_by && accepter)
            return word('Written by %1$s, accepted by %2$s', version.written_by.name, accepter);
    }
    if (accepter) return word('Published by a model, confirmed by %s', accepter);
    if (version.published_by)
        return word('Published by a model on %s’s instruction', version.published_by.name);
    return word('Published by a model');
}

/** The id of a suggestion's aside; its by-line's id describes its buttons. */
export const asideId = (suggestion: Pick<Suggestion, 'id'>) =>
    `iarf-translations-suggestion-${suggestion.id}`;

/** "Suggested by …", the reader marked when an agent sent it for them. */
export const byLine = (suggestion: Suggestion) =>
    word('Suggested by %s', actor(suggestion.by, suggestion.by_via) || suggestion.by?.name || '');
