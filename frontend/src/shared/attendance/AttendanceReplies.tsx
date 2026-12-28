import { useId, useState } from 'react';
import type { Attendance, AttendanceAnswer, GatheringKind } from '@/api/attendance';
import Avatar from '@/shared/components/Avatar';
import { Button, Heading } from '@/shared/components/ui';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { isRefused } from '@/shared/utils/isRefused';
import { useAttendance } from './useAttendance';

const ANSWERS: AttendanceAnswer[] = ['yes', 'maybe', 'no'];

const answerLabel = (answer: AttendanceAnswer): string => {
    switch (answer) {
        case 'yes':
            return _x('Coming', 'reply to a meeting or event', 'iarf-network');
        case 'maybe':
            return _x('Maybe', 'reply to a meeting or event', 'iarf-network');
        case 'no':
            return _x("Can't come", 'reply to a meeting or event', 'iarf-network');
    }
};

const countLabel = (answer: AttendanceAnswer, count: number): string => {
    switch (answer) {
        case 'yes':
            /* translators: %d: how many people said they are coming to a meeting or event. */
            return sprintf(_n('%d coming', '%d coming', count, 'iarf-network'), count);
        case 'maybe':
            /* translators: %d: how many people said they may come to a meeting or event. */
            return sprintf(_n('%d maybe', '%d maybe', count, 'iarf-network'), count);
        case 'no':
            /* translators: %d: how many people said they can't come to a meeting or event. */
            return sprintf(_n("%d can't come", "%d can't come", count, 'iarf-network'), count);
    }
};

/** "6 coming · 2 maybe", and for organisers how many have not answered. Answers nobody gave are left out. */
const summary = ({ counts, waiting }: Attendance): string => {
    const parts = ANSWERS.filter((answer) => counts[answer] > 0).map((answer) =>
        countLabel(answer, counts[answer]),
    );
    if (waiting) {
        parts.push(
            sprintf(
                /* translators: %d: how many invited people have not said yet whether they are coming. */
                _n('%d has not answered', '%d have not answered', waiting, 'iarf-network'),
                waiting,
            ),
        );
    }
    return parts.join(' · ');
};

const heading = (attendance: Attendance): string => {
    if (!attendance.open) return __('Who said they were coming', 'iarf-network');
    return attendance.can_answer
        ? __('Are you coming?', 'iarf-network')
        : __("Who's coming", 'iarf-network');
};

function Notice({
    attendance,
    newTime,
    suggestion,
}: {
    attendance: Attendance;
    newTime?: string;
    suggestion?: AttendanceAnswer;
}) {
    if (!attendance.can_answer) return null;
    if (newTime) {
        return (
            <p className="mb-0 mt-1 text-gray-600">
                {sprintf(
                    /* translators: %s: the date and time at which the meeting or event now starts. */
                    __('The time has changed. New time: %s', 'iarf-network'),
                    newTime,
                )}
            </p>
        );
    }
    if (suggestion && attendance.answer !== suggestion) {
        return (
            <p className="mb-0 mt-1 text-gray-600">
                {sprintf(
                    /* translators: %s: the answer chosen in the mail, "Coming", "Maybe" or "Can't come". */
                    __('You chose “%s” in the mail. Press it here to send it.', 'iarf-network'),
                    answerLabel(suggestion),
                )}
            </p>
        );
    }
    if (!attendance.answer && attendance.earlier_answer) {
        return (
            <p className="mb-0 mt-1 text-gray-600">
                {sprintf(
                    /* translators: %s: the answer given before the time changed, "Coming", "Maybe" or "Can't come". */
                    __(
                        'The time has changed. For the earlier time you said “%s”. Please answer again.',
                        'iarf-network',
                    ),
                    answerLabel(attendance.earlier_answer),
                )}
            </p>
        );
    }
    return null;
}

function People({ people }: { people: NonNullable<Attendance['people']> }) {
    const [open, setOpen] = useState(false);
    const listId = useId();
    if (!people.length) return null;
    return (
        <div className="mt-2">
            <Button
                variant="ghost"
                size="sm"
                aria-expanded={open}
                aria-controls={listId}
                iconAfter={open ? 'chevron-up' : 'chevron-down'}
                label={open ? __('Hide names', 'iarf-network') : __('Show names', 'iarf-network')}
                onClick={() => setOpen(!open)}
            />
            <div id={listId} hidden={!open} className="mt-2 space-y-3">
                {ANSWERS.map((answer) => {
                    const group = people.filter((person) => person.answer === answer);
                    if (!group.length) return null;
                    return (
                        <section key={answer} aria-label={answerLabel(answer)}>
                            <p className="m-0 font-bold text-gray-900">{answerLabel(answer)}</p>
                            <ul className="m-0 mt-1 flex list-none flex-wrap gap-x-4 gap-y-2 p-0">
                                {group.map((person) => (
                                    <li
                                        key={person.user_id}
                                        className="flex min-w-0 items-center gap-2 text-gray-700"
                                    >
                                        <span aria-hidden="true" className="flex">
                                            <Avatar
                                                url={person.avatar}
                                                alt={person.name}
                                                userId={person.user_id}
                                                size="xs"
                                            />
                                        </span>
                                        <span className="break-words">{person.name}</span>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    );
                })}
            </div>
        </div>
    );
}

/**
 * Coming, maybe or can't come, for one meeting or event, with the numbers and, for organisers, the names. Shows
 * nothing where the server has no replies for the reader.
 *
 * An answer counts for one start, so the reader must have seen it: where the window still shows an earlier one, the
 * new time is said here.
 */
export default function AttendanceReplies({
    kind,
    id,
    shownTime,
    timeText,
    suggestion,
    className = '',
}: {
    kind: GatheringKind;
    id: number;
    /** The start as the window shows it, and how the window writes a start. */
    shownTime: string | undefined;
    timeText: (startAt: string) => string | undefined;
    /** The answer a mail link carries. It is pointed out, never sent by itself: mail programs open links too. */
    suggestion?: AttendanceAnswer;
    className?: string;
}) {
    const headingId = useId();
    const { query, change, moved } = useAttendance(
        kind,
        id,
        (startAt) => timeText(startAt) !== shownTime,
    );
    const attendance = query.data;
    if (!attendance) {
        if (!query.isLoadingError || isRefused(query.error)) return null;
        return (
            <p role="alert" className={`m-0 text-sm text-gray-600 ${className}`}>
                {__('The replies could not be loaded.', 'iarf-network')}{' '}
                <button
                    type="button"
                    className="font-bold text-primary hover:underline"
                    disabled={query.isFetching}
                    onClick={() => void query.refetch()}
                >
                    {__('Try again', 'iarf-network')}
                </button>
            </p>
        );
    }
    const line = summary(attendance);
    if (!attendance.can_answer && !line) return null;
    const chosen = change.isPending ? change.variables.answer : attendance.answer;
    return (
        <section aria-labelledby={headingId} className={`text-sm ${className}`}>
            <Heading as="h3" size="card" weight="bold" id={headingId} className="text-gray-900">
                {heading(attendance)}
            </Heading>
            {/* Once something was answered here, the mail's choice is history. */}
            <Notice
                attendance={attendance}
                newTime={moved ? timeText(attendance.start_at) : undefined}
                suggestion={change.isIdle ? suggestion : undefined}
            />
            {attendance.can_answer && (
                <div role="group" aria-labelledby={headingId} className="mt-2 flex flex-wrap gap-2">
                    {ANSWERS.map((answer) => (
                        <Button
                            key={answer}
                            variant={chosen === answer ? 'primary' : 'outline'}
                            aria-pressed={chosen === answer}
                            icon={chosen === answer ? 'check' : undefined}
                            label={answerLabel(answer)}
                            className="grow sm:grow-0"
                            disabled={change.isPending}
                            onClick={() =>
                                change.mutate({
                                    answer: attendance.answer === answer ? null : answer,
                                    startAt: attendance.start_at,
                                })
                            }
                        />
                    ))}
                </div>
            )}
            <p aria-live="polite" className={line ? 'mb-0 mt-2 text-gray-600' : 'sr-only'}>
                {line}
            </p>
            {attendance.people && <People people={attendance.people} />}
        </section>
    );
}
