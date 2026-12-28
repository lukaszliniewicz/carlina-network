import type { ReactNode } from 'react';
import type { AssessmentPreview } from '@/api';
import { formatDateTime } from '@/shared/i18n';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-3 py-1.5">
            <dt className="text-gray-500">{label}</dt>
            <dd className="text-right font-semibold text-gray-900">{children}</dd>
        </div>
    );
}

/** The limits a learner works under, and what only the course team knows. */
export function PreviewFacts({ preview }: { preview: AssessmentPreview }) {
    const { policy, placement, placements, assessment } = preview;
    const personGrades = assessment.items.some((item) =>
        ['short_answer', 'long_answer', 'file_submission'].includes(item.item_type),
    );
    // In a pass/fail activity that a person grades, that person decides: the percentage is not used.
    const passMark = assessment.evaluation_mode === 'graded' || !personGrades;
    const notes = [
        !placements.length &&
            __(
                'It has no place in the course yet. Learners see it once it is placed and the course is published.',
                'iarf-network',
            ),
        policy.shuffle_items &&
            __('Each learner gets the questions in a different order.', 'iarf-network'),
        policy.shuffle_options &&
            __(
                'Each learner gets the answers to choose from in a different order.',
                'iarf-network',
            ),
        policy.time_limit_minutes > 0 &&
            __('The time limit does not run in this preview.', 'iarf-network'),
    ].filter((note): note is string => Boolean(note));
    return (
        <div className="rounded-2xl border border-gray-200 bg-white p-5 text-sm shadow-sm">
            <dl>
                <Fact label={__('Attempts', 'iarf-network')}>{policy.max_attempts}</Fact>
                <Fact label={__('Time limit', 'iarf-network')}>
                    {policy.time_limit_minutes > 0
                        ? sprintf(
                              /* translators: %d: the time limit, in minutes. */
                              _n(
                                  '%d minute',
                                  '%d minutes',
                                  policy.time_limit_minutes,
                                  'iarf-network',
                              ),
                              policy.time_limit_minutes,
                          )
                        : __('No time limit', 'iarf-network')}
                </Fact>
                {placement && (
                    <Fact label={__('Due', 'iarf-network')}>
                        {placement.due_at
                            ? formatDateTime(placement.due_at)
                            : __('No due date', 'iarf-network')}
                    </Fact>
                )}
                {passMark && (
                    <Fact label={__('Pass mark (learners do not see it)', 'iarf-network')}>
                        {policy.passing_percent}%
                    </Fact>
                )}
            </dl>
            {notes.length > 0 && (
                <ul className="mt-3 space-y-2 border-t border-gray-100 pt-3 leading-5 text-gray-600">
                    {notes.map((note) => (
                        <li key={note}>{note}</li>
                    ))}
                </ul>
            )}
        </div>
    );
}
