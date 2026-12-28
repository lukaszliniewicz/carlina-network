import type { AssessmentAttempt, AssessmentItem } from '@/api';

/** How long typing must stop before a written answer is sent. */
export const ANSWER_PAUSE_MS = 2_000;
/** The kind and place of a written answer kept on this device until the server holds it. */
export const DRAFT_KIND = 'assessment-answer';
export const draftPlace = (attemptId: number, itemUuid: string) => `${attemptId}:${itemUuid}`;
export const isTextAnswer = (item: AssessmentItem) =>
    item.item_type === 'short_answer' || item.item_type === 'long_answer';
/** The words of a written answer, or nothing when the stored value holds none. */
export const textOf = (value: unknown): string =>
    typeof value === 'object' &&
    value !== null &&
    typeof (value as { text?: unknown }).text === 'string'
        ? (value as { text: string }).text
        : '';

/** Whether the learner has given a question no answer, so that the empty ones can be counted. */
export function answerIsEmpty(
    item: AssessmentItem,
    value: unknown,
    attempt: AssessmentAttempt,
): boolean {
    if (item.item_type === 'file_submission')
        return !attempt.artifacts.some((artifact) => artifact.item_uuid === item.item_uuid);
    if (typeof value !== 'object' || value === null) return true;
    const answer = value as {
        text?: unknown;
        selected_option_uuid?: unknown;
        selected_option_uuids?: unknown;
    };
    if (typeof answer.text === 'string') return answer.text.trim() === '';
    if (Array.isArray(answer.selected_option_uuids))
        return answer.selected_option_uuids.length === 0;
    return !answer.selected_option_uuid;
}

/** The server closed the attempt at its time limit with the answers it held; the page then shows the attempt as it stands. */
/** How much later than the words kept on this device an answer must have been saved to count as newer. */
const NEWER_ANSWER_MARGIN_MS = 120_000;

/**
 * Whether the server's answer was saved after the words kept on this device. The margin covers a save that was
 * on its way while the learner went on typing: those words are newer although its time is later.
 */
export function savedAfterDraft(
    savedAt: string | undefined,
    keptAt: number,
    serverOffsetMs: number,
): boolean {
    const saved = Date.parse(savedAt ?? '');
    return !Number.isNaN(saved) && saved > keptAt + serverOffsetMs + NEWER_ANSWER_MARGIN_MS;
}

export class TimeEndedError extends Error {}
