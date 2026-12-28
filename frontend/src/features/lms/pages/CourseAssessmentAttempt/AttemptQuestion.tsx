import type { ComponentProps } from 'react';
import type { AssessmentAttempt } from '@/api';
import { useDraftKeeper } from '@/shared/drafts/useDraftKeeper';
import { DRAFT_KIND, draftPlace, isTextAnswer, textOf } from './answers';
import { Question } from './Question';

type QuestionProps = ComponentProps<typeof Question>;

/** A question of a stored attempt: with what the server holds for it, and typed words kept on this device. */
export function AttemptQuestion({
    attempt,
    ...question
}: Omit<QuestionProps, 'showPoints' | 'response' | 'artifacts' | 'uploadsOff'> & {
    attempt: AssessmentAttempt;
}) {
    const { item, value } = question;
    const response = attempt.responses.find((row) => row.item_uuid === item.item_uuid);
    const text = textOf(value);
    // The copy on this device is kept only while the server does not hold these words.
    useDraftKeeper(
        DRAFT_KIND,
        draftPlace(attempt.id, String(item.item_uuid)),
        isTextAnswer(item) && text !== textOf(response?.response) ? text : null,
    );
    return (
        <Question
            {...question}
            showPoints={attempt.evaluation_mode === 'graded'}
            response={response}
            artifacts={attempt.artifacts.filter(
                (artifact) => artifact.item_uuid === item.item_uuid,
            )}
        />
    );
}
