import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { getMyCourseWork, type OpenWorkItem, type WaitingToGrade } from '@/api';
import Heading from '@/shared/components/ui/Heading';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { formatDateTime } from '@/shared/i18n';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import './myCourseWork.css';

const settings = window.IARF_Settings || {};
const ROOT = (settings.app_root || '/network').replace(/\/+$/, '') || '/network';

/** A longer list opens on request; the first rows are the most urgent. */
const ROWS_AT_FIRST = 5;
const TWO_DAYS_MS = 48 * 60 * 60 * 1000;

const actionOf = (item: OpenWorkItem) => {
    if (item.kind === 'in_progress') return __('Continue', 'iarf-network');
    if (item.kind === 'retry') return __('Try again', 'iarf-network');
    if (item.kind === 'returned') return __('Read the feedback', 'iarf-network');
    return __('Begin', 'iarf-network');
};

const dueOf = (item: OpenWorkItem) => {
    if (item.kind === 'returned') return __('Feedback returned', 'iarf-network');
    if (!item.effective_due_at) return __('No due date', 'iarf-network');
    const when = formatDateTime(item.effective_due_at);
    return item.timed
        ? /* translators: %s: the date and time the time limit runs out. */
          sprintf(__('Your time ends %s', 'iarf-network'), when)
        : /* translators: %s: the date and time the activity is due. */
          sprintf(__('Due %s', 'iarf-network'), when);
};

function WorkRow({ item, now }: { item: OpenWorkItem; now: number }) {
    const soon =
        item.kind !== 'returned' &&
        item.effective_due_at !== null &&
        Date.parse(item.effective_due_at) - now < TWO_DAYS_MS;
    return (
        <li>
            <Link
                className="my-course-work-row"
                to={`${ROOT}/courses/${item.course.id}/work/${item.placement_id}`}
            >
                <span className="my-course-work-what">
                    <span className="my-course-work-title">{item.title}</span>
                    <span className="my-course-work-course">{item.course.title}</span>
                </span>
                <span className={soon ? 'my-course-work-due is-soon' : 'my-course-work-due'}>
                    {dueOf(item)}
                </span>
                <span className="my-course-work-action">{actionOf(item)}</span>
            </Link>
        </li>
    );
}

function GradingRow({ row }: { row: WaitingToGrade }) {
    return (
        <li>
            <Link
                className="my-course-work-row"
                to={`${ROOT}/courses/${row.course.id}/manage/grading`}
            >
                <span className="my-course-work-what">
                    <span className="my-course-work-title">{row.course.title}</span>
                    <span className="my-course-work-course">
                        {sprintf(
                            /* translators: %d: the number of submissions nobody has marked yet. */
                            _n(
                                '%d submission waiting',
                                '%d submissions waiting',
                                row.waiting,
                                'iarf-network',
                            ),
                            row.waiting,
                        )}
                    </span>
                </span>
                <span className="my-course-work-due">
                    {sprintf(
                        /* translators: %s: the date and time the submission that has waited longest was handed in. */
                        __('Oldest from %s', 'iarf-network'),
                        formatDateTime(row.oldest_submitted_at),
                    )}
                </span>
                <span className="my-course-work-action">{__('Grade', 'iarf-network')}</span>
            </Link>
        </li>
    );
}

/**
 * What the person can do now in their courses, most urgent first, and what waits for them to grade. Nothing is shown
 * where there is nothing to do.
 */
export default function MyCourseWork() {
    const [showAll, setShowAll] = useState(false);
    const query = useQuery({
        queryKey: ['lms-my-course-work'],
        queryFn: getMyCourseWork,
        // Read again on every visit: handing work in or grading it changes the list.
        staleTime: 0,
        retry: false,
    });
    if (query.isLoadingError)
        return (
            <div className="mb-10">
                <LoadFailed
                    query={query}
                    message={__('We could not load what is due.', 'iarf-network')}
                />
            </div>
        );
    if (!query.data) return null;
    const { items, grading, incomplete, server_now } = query.data;
    const now = Date.parse(server_now);
    const shown = showAll ? items : items.slice(0, ROWS_AT_FIRST);
    return (
        <>
            {incomplete && (
                <p role="status" className="mb-6 text-sm leading-6 text-gray-600">
                    {__(
                        'One of your courses could not be read just now, so something may be missing here.',
                        'iarf-network',
                    )}
                </p>
            )}
            {items.length > 0 && (
                <section aria-labelledby="my-course-work-heading" className="mb-12">
                    <Heading
                        as="h2"
                        size="catalogue"
                        weight="light"
                        id="my-course-work-heading"
                        className="text-gray-900"
                    >
                        {__('To do', 'iarf-network')}
                    </Heading>
                    <ul className="my-course-work-list">
                        {shown.map((item) => (
                            <WorkRow
                                key={`${item.course.id}:${item.placement_id}`}
                                item={item}
                                now={now}
                            />
                        ))}
                    </ul>
                    {items.length > ROWS_AT_FIRST && (
                        <button
                            type="button"
                            className="mt-2 inline-flex min-h-11 items-center text-sm font-bold text-primary hover:underline"
                            aria-expanded={showAll}
                            onClick={() => setShowAll((open) => !open)}
                        >
                            {showAll
                                ? __('Show fewer', 'iarf-network')
                                : sprintf(
                                      /* translators: %d: the number of all activities. */
                                      __('Show all %d', 'iarf-network'),
                                      items.length,
                                  )}
                        </button>
                    )}
                </section>
            )}
            {grading.length > 0 && (
                <section aria-labelledby="my-grading-heading" className="mb-12">
                    <Heading
                        as="h2"
                        size="catalogue"
                        weight="light"
                        id="my-grading-heading"
                        className="text-gray-900"
                    >
                        {__('To grade', 'iarf-network')}
                    </Heading>
                    <ul className="my-course-work-list">
                        {grading.map((row) => (
                            <GradingRow key={row.course.id} row={row} />
                        ))}
                    </ul>
                </section>
            )}
        </>
    );
}
