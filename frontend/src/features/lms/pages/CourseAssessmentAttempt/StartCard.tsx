import type { CourseWorkItem } from '@/api';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { formatDateTime } from '@/shared/i18n';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { Link } from 'react-router';
import { workLockSentence } from '../../utils/workLock';
import { assessmentTypeLabel } from './labels';

type StartCardProps = {
    item: CourseWorkItem;
    backHref: string;
    starting: boolean;
    onBegin: () => void;
};

const resultLabel = (kind: NonNullable<CourseWorkItem['result_kind']>) =>
    kind === 'pass_fail'
        ? __('Pass/fail', 'iarf-network')
        : kind === 'completion'
          ? __('Completion', 'iarf-network')
          : __('Graded', 'iarf-network');

/** Why the activity cannot be begun now, in the learner's words; null when it can be begun. */
function blockedSentence(item: CourseWorkItem): string | null {
    if (item.state === 'closed')
        return item.due_at
            ? sprintf(
                  /* translators: %s: the date and time the activity closed. */
                  __('This activity closed on %s.', 'iarf-network'),
                  formatDateTime(item.due_at),
              )
            : __('This activity is closed.', 'iarf-network');
    const lock = workLockSentence(item);
    if (lock) return lock;
    if (item.state === 'upcoming')
        return item.available_at
            ? sprintf(
                  /* translators: %s: the date and time the activity opens. */
                  __('This activity opens on %s.', 'iarf-network'),
                  formatDateTime(item.available_at),
              )
            : __('This activity is not open yet.', 'iarf-network');
    return null;
}

/** One fact about the activity: its label and its value. */
function Fact({ label, value }: { label: string; value: string }) {
    return (
        <div className="rounded-xl bg-gray-50 p-4">
            <dt className="text-xs font-bold uppercase tracking-wide text-gray-500">{label}</dt>
            <dd className="mt-1 text-sm font-semibold text-gray-900">{value}</dd>
        </div>
    );
}

/** The page before an attempt: what the activity is, how it is timed and counted, and the button that begins it. */
export function StartCard({ item, backHref, starting, onBegin }: StartCardProps) {
    const used = item.attempts_used ?? 0;
    const blocked = blockedSentence(item);
    return (
        <main className="mx-auto max-w-3xl p-5 sm:p-10">
            <Link
                className="inline-flex items-center gap-1.5 text-sm font-bold text-gray-500 hover:text-primary"
                to={backHref}
            >
                <Icon name="arrow-left" /> {__('Back to Course Work', 'iarf-network')}
            </Link>
            <section className="mt-6 rounded-3xl border border-gray-200 bg-white p-8 shadow-sm sm:p-10">
                <span className="inline-flex rounded-full bg-blue-50 px-3 py-1 text-xs font-bold uppercase tracking-wide text-primary">
                    {assessmentTypeLabel(item.assessment_type)}
                </span>
                <Heading
                    as="h1"
                    size="page"
                    weight="bold"
                    className="mt-4 text-3xl font-heading font-bold text-gray-900"
                >
                    {item.title}
                </Heading>
                {item.scope?.title && (
                    <p className="mt-2 text-gray-500">
                        {sprintf(
                            /* translators: %s: the title of the session or course the activity belongs to. */
                            __('Part of %s', 'iarf-network'),
                            item.scope.title,
                        )}
                    </p>
                )}
                <dl className="mt-8 grid gap-3 sm:grid-cols-2">
                    {item.time_limit_minutes !== undefined && (
                        <Fact
                            label={__('Time limit', 'iarf-network')}
                            value={
                                item.time_limit_minutes
                                    ? sprintf(
                                          /* translators: %d: the time limit, in minutes. */
                                          _n(
                                              '%d minute',
                                              '%d minutes',
                                              item.time_limit_minutes,
                                              'iarf-network',
                                          ),
                                          item.time_limit_minutes,
                                      )
                                    : __('No time limit', 'iarf-network')
                            }
                        />
                    )}
                    {item.max_attempts !== undefined && (
                        <Fact
                            label={__('Attempts', 'iarf-network')}
                            value={
                                item.max_attempts
                                    ? sprintf(
                                          /* translators: 1: the attempts used so far, 2: the attempts allowed. */
                                          __('%1$d of %2$d used', 'iarf-network'),
                                          used,
                                          item.max_attempts,
                                      )
                                    : sprintf(
                                          /* translators: %d: the attempts used so far. */
                                          __('%d used', 'iarf-network'),
                                          used,
                                      )
                            }
                        />
                    )}
                    {item.result_kind !== undefined && (
                        <Fact
                            label={__('Result', 'iarf-network')}
                            value={resultLabel(item.result_kind)}
                        />
                    )}
                    {item.due_at && (
                        <Fact
                            label={__('Due', 'iarf-network')}
                            value={formatDateTime(item.due_at)}
                        />
                    )}
                </dl>
                {blocked ? (
                    <p className="mt-8 rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm font-semibold leading-6 text-amber-950">
                        {blocked}
                    </p>
                ) : (
                    <>
                        <div className="mt-8 rounded-2xl border border-blue-100 bg-blue-50 p-5 text-sm leading-6 text-blue-950">
                            <strong>{__('Before you begin', 'iarf-network')}</strong>
                            <p className="mt-1">
                                {__(
                                    'Your work is saved as you go. Timed activities begin only after you select the button below. Do not open the same attempt in several tabs.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                        <button
                            disabled={starting}
                            onClick={onBegin}
                            className="mt-8 inline-flex items-center gap-2 rounded-xl bg-primary px-6 py-3 font-bold text-white shadow hover:opacity-90 disabled:opacity-50"
                        >
                            <Icon name="play" />{' '}
                            {starting
                                ? __('Starting…', 'iarf-network')
                                : __('Begin activity', 'iarf-network')}
                        </button>
                    </>
                )}
            </section>
        </main>
    );
}
