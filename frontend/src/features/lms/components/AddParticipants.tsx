import { useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { addCourseParticipants } from '@/api';
import type { PersonAnswer } from '@/api/people';
import { Button } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { answerInBatches, type BatchedAnswers } from '@/shared/members/answerInBatches';
import UserSearchModal from '@/shared/members/UserSearchModal';
import { getApiErrorMessage } from '@/shared/utils/errors';

/** Somebody who takes part already, or runs the course, needs no line of their own. */
const NOTHING_TO_DO: ReadonlySet<string> = new Set(['already_enrolled', 'course_team']);

/** The sentence for one refused person. The reason is read from the server's code, never from its words. */
const refusalSentence = ({ user_id, name, code }: PersonAnswer): string => {
    const who = name || sprintf(__('Member %d', 'iarf-network'), user_id);
    switch (code) {
        case 'left_course':
            return sprintf(
                /* translators: %s: a person's name. */
                __(
                    '%s left this course. You can bring them back in the list of participants on the course page.',
                    'iarf-network',
                ),
                who,
            );
        case 'enrollment_removed':
            return sprintf(
                /* translators: %s: a person's name. */
                __(
                    '%s was removed from this course. You can bring them back in the list of participants on the course page.',
                    'iarf-network',
                ),
                who,
            );
        case 'course_full':
            /* translators: %s: a person's name. */
            return sprintf(__('No place was left for %s.', 'iarf-network'), who);
        default:
            return sprintf(__('%s could not be added.', 'iarf-network'), who);
    }
};

/** "Add people": a manager picks members or a whole group, confirms, and hears who was not added and why. */
export default function AddParticipants({ courseId }: { courseId: number | string }) {
    const queryClient = useQueryClient();
    const [isPicking, setIsPicking] = useState(false);
    const [progress, setProgress] = useState<{ done: number; total: number } | null>(null);
    const [outcome, setOutcome] = useState<BatchedAnswers | null>(null);

    const add = async (userIds: number[]) => {
        const confirmed = await confirmDialog({
            title: sprintf(
                _n(
                    'Add %d person to this course?',
                    'Add %d people to this course?',
                    userIds.length,
                    'iarf-network',
                ),
                userIds.length,
            ),
            message: __(
                'Everyone you add gets an email that names you and says that they can leave. People who take part already are skipped.',
                'iarf-network',
            ),
            confirmLabel: __('Add people', 'iarf-network'),
            cancelLabel: __('Cancel', 'iarf-network'),
        });
        if (!confirmed) return;

        setOutcome(null);
        setProgress({ done: 0, total: userIds.length });
        const result = await answerInBatches(
            userIds,
            (batch) => addCourseParticipants(courseId, batch),
            (done) => setProgress({ done, total: userIds.length }),
        );
        setProgress(null);
        setOutcome(result);
        void queryClient.invalidateQueries({ queryKey: ['course-students', courseId] });
        void queryClient.invalidateQueries({ queryKey: ['lms-learning-participants', courseId] });
        if (result.failure) {
            toast.error(
                getApiErrorMessage(
                    result.failure,
                    __('The people could not be added.', 'iarf-network'),
                ),
            );
        }
    };

    const skipped = outcome?.refused.filter(({ code }) => NOTHING_TO_DO.has(code ?? '')) ?? [];
    const refused = outcome?.refused.filter(({ code }) => !NOTHING_TO_DO.has(code ?? '')) ?? [];

    return (
        <>
            <Button
                variant="primary"
                size="sm"
                icon="user-plus"
                onClick={() => setIsPicking(true)}
                disabled={progress !== null}
                label={__('Add people', 'iarf-network')}
            />

            {(progress || outcome) && (
                <div
                    role="status"
                    className="order-last w-full basis-full rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700"
                >
                    {progress &&
                        sprintf(
                            /* translators: 1: people answered so far, 2: people chosen in all. */
                            __('Working through the list: %1$d of %2$d.', 'iarf-network'),
                            progress.done,
                            progress.total,
                        )}
                    {outcome && (
                        <>
                            <p className="font-bold text-gray-800">
                                {outcome.accepted === 0
                                    ? outcome.failure
                                        ? __('The list could not be finished.', 'iarf-network')
                                        : __('Nobody was added.', 'iarf-network')
                                    : sprintf(
                                          _n(
                                              '%d person was added.',
                                              '%d people were added.',
                                              outcome.accepted,
                                              'iarf-network',
                                          ),
                                          outcome.accepted,
                                      )}
                            </p>
                            {skipped.length > 0 && (
                                <p className="mt-1">
                                    {sprintf(
                                        _n(
                                            '%d person takes part already or runs the course.',
                                            '%d people take part already or run the course.',
                                            skipped.length,
                                            'iarf-network',
                                        ),
                                        skipped.length,
                                    )}
                                </p>
                            )}
                            {refused.length > 0 && (
                                <ul className="mt-1 list-disc pl-5">
                                    {refused.map((person) => (
                                        <li key={person.user_id}>{refusalSentence(person)}</li>
                                    ))}
                                </ul>
                            )}
                            {outcome.notAnswered > 0 && (
                                <p className="mt-1">
                                    {__(
                                        'The request stopped before everyone was answered. The list of participants shows who was added.',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                            <button
                                type="button"
                                onClick={() => setOutcome(null)}
                                className="mt-3 font-bold text-primary hover:underline"
                            >
                                {__('Close', 'iarf-network')}
                            </button>
                        </>
                    )}
                </div>
            )}

            {isPicking && (
                <UserSearchModal
                    title={__('Add people to this course', 'iarf-network')}
                    offerGroups
                    onClose={() => setIsPicking(false)}
                    onUsersSelected={(users) => void add(users.map((user) => Number(user.id)))}
                />
            )}
        </>
    );
}
