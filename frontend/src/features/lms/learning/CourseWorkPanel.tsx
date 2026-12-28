import { Link } from 'react-router';
import type { CourseWork, CourseWorkItem } from '@/api';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import CourseUnitSection from '../pages/CourseView/CourseUnitSection';
import { UNIT_SECTION_ID } from '../pages/CourseView/unitPageModel';
import { workLockSentence } from '../utils/workLock';
import { useSessionActivities, type SessionActivitySource } from './sessionActivities';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';

const settings = window.IARF_Settings || {};
const ROOT = (settings.app_root || '/network').replace(/\/+$/, '') || '/network';

const groupOrder: Array<keyof CourseWork['groups']> = [
    'in_progress',
    'returned',
    'available',
    'upcoming',
    'awaiting_feedback',
    'completed',
    'closed',
];

const groupMetadata = (): Record<
    keyof CourseWork['groups'],
    { label: string; icon: string; tone: string }
> => ({
    available: {
        label: __('Available', 'iarf-network'),
        icon: 'play-circle',
        tone: 'border-blue-200 bg-blue-50 text-blue-800',
    },
    upcoming: {
        label: __('Upcoming', 'iarf-network'),
        icon: 'clock',
        tone: 'border-gray-200 bg-gray-50 text-gray-600',
    },
    in_progress: {
        label: __('In progress', 'iarf-network'),
        icon: 'pen',
        tone: 'border-amber-200 bg-amber-50 text-amber-900',
    },
    awaiting_feedback: {
        label: __('Awaiting feedback', 'iarf-network'),
        icon: 'hourglass-half',
        tone: 'border-violet-200 bg-violet-50 text-violet-800',
    },
    returned: {
        label: __('Feedback returned', 'iarf-network'),
        icon: 'comment',
        tone: 'border-orange-200 bg-orange-50 text-orange-900',
    },
    completed: {
        label: __('Completed', 'iarf-network'),
        icon: 'check-circle',
        tone: 'border-emerald-200 bg-emerald-50 text-emerald-800',
    },
    closed: {
        label: __('Closed', 'iarf-network'),
        icon: 'lock',
        tone: 'border-gray-200 bg-gray-100 text-gray-500',
    },
});

const dateLabel = (value?: string | null) => {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    return new Intl.DateTimeFormat(displayLocale(), {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(date);
};

// A finalised grade is released at once; written comments follow when staff return them.
const feedbackPending = (item: CourseWorkItem) =>
    item.state === 'completed' && Boolean(item.feedback_pending ?? item.attempt?.feedback_pending);

const itemAction = (item: CourseWorkItem) => {
    if (item.state === 'upcoming') return __('Not open yet', 'iarf-network');
    if (item.state === 'in_progress') return __('Continue', 'iarf-network');
    if (item.state === 'awaiting_feedback') return __('View submission', 'iarf-network');
    if (item.state === 'returned') return __('View feedback', 'iarf-network');
    if (item.state === 'completed')
        return item.can_retry
            ? __('Try again', 'iarf-network')
            : __('Review result', 'iarf-network');
    if (item.state === 'closed') return __('Closed', 'iarf-network');
    return item.assessment_type === 'assignment'
        ? __('Open assignment', 'iarf-network')
        : __('Begin', 'iarf-network');
};

function WorkCard({
    item,
    courseId,
    compact,
}: {
    item: CourseWorkItem;
    courseId: number;
    compact: boolean;
}) {
    const groupMeta = groupMetadata();
    // A new activity in a unit that is still locked waits with it, though its own dates would let it begin.
    const lock = item.state === 'available' ? workLockSentence(item) : null;
    const state = lock ? 'upcoming' : item.state;
    const meta = groupMeta[state as keyof CourseWork['groups']] || groupMeta.available;
    const unavailable = state === 'upcoming' || state === 'closed';
    // An open attempt has its own deadline. An older server names only the activity's.
    const dueAt = item.effective_due_at === undefined ? item.due_at : item.effective_due_at;
    const content = (
        <>
            <div className="flex min-w-0 flex-1 items-start gap-3">
                <span
                    className={`mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border ${meta.tone}`}
                >
                    <Icon
                        name={
                            item.assessment_type === 'assignment' ? 'file-lines' : 'clipboard-list'
                        }
                    />
                </span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        {/* Under the group's h3 on the Course Work tab; under the h2 beside a session. */}
                        <Heading
                            as={compact ? 'h3' : 'h4'}
                            size="body"
                            weight="bold"
                            className="font-semibold text-gray-900"
                        >
                            {item.title}
                        </Heading>
                        {item.required && (
                            <span className="rounded-full bg-red-50 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-red-700">
                                {__('Required', 'iarf-network')}
                            </span>
                        )}
                    </div>
                    {!compact && item.scope?.title && (
                        <p className="mt-0.5 text-xs text-gray-500">{item.scope.title}</p>
                    )}
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500">
                        <span className="inline-flex items-center gap-1 font-semibold text-gray-700">
                            <Icon name={meta.icon} /> {meta.label}
                        </span>
                        {feedbackPending(item) && (
                            <span className="inline-flex items-center gap-1 text-violet-800">
                                <Icon name="hourglass-half" />{' '}
                                {__('Feedback to come', 'iarf-network')}
                            </span>
                        )}
                        {lock && <span>{lock}</span>}
                        {item.state === 'upcoming' && item.available_at && (
                            <span>
                                {sprintf(
                                    /* translators: %s: the date and time the activity opens. */
                                    __('Opens %s', 'iarf-network'),
                                    dateLabel(item.available_at),
                                )}
                            </span>
                        )}
                        {dueAt && (
                            <span>
                                {sprintf(
                                    item.timed
                                        ? /* translators: %s: the date and time the time limit runs out. */
                                          __('Your time ends %s', 'iarf-network')
                                        : /* translators: %s: the date and time the activity is due. */
                                          __('Due %s', 'iarf-network'),
                                    dateLabel(dueAt),
                                )}
                            </span>
                        )}
                        {item.attempt?.points_earned != null && (
                            <span>
                                {sprintf(
                                    /* translators: 1: points earned, 2: points available. */
                                    _n(
                                        '%1$s/%2$s point',
                                        '%1$s/%2$s points',
                                        Number(item.attempt.points_possible),
                                        'iarf-network',
                                    ),
                                    item.attempt.points_earned,
                                    item.attempt.points_possible,
                                )}
                            </span>
                        )}
                        {item.attempt?.evaluation_mode === 'pass_fail' &&
                            item.attempt.passed != null && (
                                <span
                                    className={
                                        item.attempt.passed
                                            ? 'font-bold text-emerald-700'
                                            : 'font-bold text-red-700'
                                    }
                                >
                                    {item.attempt.passed
                                        ? __('Passed', 'iarf-network')
                                        : __('Not passed', 'iarf-network')}
                                </span>
                            )}
                    </div>
                </div>
            </div>
            <span
                className={`shrink-0 rounded-lg px-3 py-2 text-xs font-bold ${unavailable ? 'bg-gray-100 text-gray-600' : 'bg-primary text-white'}`}
            >
                {lock ? __('Not open yet', 'iarf-network') : itemAction(item)}
            </span>
        </>
    );

    const className = `flex w-full items-center gap-3 rounded-xl border border-gray-200 bg-white ${compact ? 'p-3' : 'p-4'} text-left shadow-sm transition hover:border-blue-200 hover:shadow`;
    return unavailable ? (
        <div className={className}>{content}</div>
    ) : (
        <Link
            className={`${className} no-underline`}
            to={`${ROOT}/courses/${courseId}/work/${item.placement_id}`}
        >
            {content}
        </Link>
    );
}

/** The Course Work tab: every activity of the course, by state, with how many are done. */
export default function CourseWorkPanel({
    data,
    courseId,
}: {
    data: CourseWork;
    courseId: number;
}) {
    if (!data.has_course_work) return null;
    const total = Object.values(data.groups).reduce((sum, group) => sum + group.length, 0);
    // Returned work is finished too: only its feedback is new.
    const completed = data.groups.completed.length + data.groups.returned.length;

    return (
        <section aria-labelledby={`course-work-${courseId}`}>
            <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <p className="text-xs font-bold uppercase tracking-[0.16em] text-primary">
                        {__('Learning activities', 'iarf-network')}
                    </p>
                    <Heading
                        as="h2"
                        size="section"
                        weight="bold"
                        id={`course-work-${courseId}`}
                        className="mt-1 font-heading text-2xl font-bold text-gray-900"
                    >
                        {__('Course Work', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 text-sm text-gray-500">
                        {__(
                            'Quizzes and assignments are kept here and beside the session where they belong.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <div className="min-w-40 rounded-xl border border-gray-200 bg-white px-4 py-3 text-right shadow-sm">
                    <div className="text-2xl font-bold text-gray-900">
                        {completed}/{total}
                    </div>
                    <div className="text-xs text-gray-500">
                        {__('activities completed', 'iarf-network')}
                    </div>
                </div>
            </div>
            <CourseWorkGroups data={data} courseId={courseId} />
        </section>
    );
}

/** The activities by state; on a unit's page (`compact`) without the state headings. */
function CourseWorkGroups({
    data,
    courseId,
    compact = false,
}: {
    data: CourseWork;
    courseId: number;
    compact?: boolean;
}) {
    const groupMeta = groupMetadata();
    return (
        <div className="space-y-6">
            {groupOrder.map((groupKey) => {
                const items = data.groups[groupKey];
                if (!items.length) return null;
                return (
                    <div key={groupKey}>
                        {!compact && (
                            <Heading
                                as="h3"
                                size="caption"
                                weight="bold"
                                className="mb-2 text-xs font-bold uppercase tracking-wider text-gray-500"
                            >
                                {groupMeta[groupKey].label} · {items.length}
                            </Heading>
                        )}
                        <div className="space-y-2">
                            {items.map((item) => (
                                <WorkCard
                                    key={item.placement_id}
                                    item={item}
                                    courseId={courseId}
                                    compact={compact}
                                />
                            ))}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}

export function SessionActivities(source: SessionActivitySource) {
    const query = useSessionActivities(source);
    const { courseId } = source;
    // A failed request is not the same as a session without activities: the section says so.
    if (query.isLoadingError)
        return (
            <CourseUnitSection
                id={UNIT_SECTION_ID.activities}
                icon="clipboard-list"
                title={__('Activities', 'iarf-network')}
                lead={__('Quizzes and assignments that go with this session.', 'iarf-network')}
            >
                <LoadFailed
                    query={query}
                    message={__('Activities could not be loaded.', 'iarf-network')}
                />
            </CourseUnitSection>
        );
    if (!query.data?.has_course_work) return null;
    // On a unit's page (P11) the activities are one of its sections, labelled like the others.
    return (
        <CourseUnitSection
            id={UNIT_SECTION_ID.activities}
            icon="clipboard-list"
            title={__('Activities', 'iarf-network')}
            lead={__('Quizzes and assignments that go with this session.', 'iarf-network')}
        >
            <CourseWorkGroups data={query.data} courseId={courseId} compact />
        </CourseUnitSection>
    );
}
