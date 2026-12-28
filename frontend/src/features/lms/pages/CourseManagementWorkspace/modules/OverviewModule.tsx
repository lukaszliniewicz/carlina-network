import type { Course } from '@/types';
import type { LearningSummary } from '@/api';
import ColumnChart from '@/shared/components/charts/ColumnChart';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { formatPercent } from '@/shared/i18n/locale';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { trendLabels } from '../../../audience/audienceFormat';
import { MetricCard, Notice, SectionHeading } from '../components/WorkspacePrimitives';
import { formatDateTime, formatDuration } from '../components/workspaceFormatters';

const moduleNames = (): Record<string, string> => ({
    progress: __('Progress', 'iarf-network'),
    assessments: __('Assessments', 'iarf-network'),
    assignments: _x('Assignments', 'course work that learners hand in', 'iarf-network'),
    grading: __('Grading', 'iarf-network'),
    completion: __('Completion', 'iarf-network'),
    certificates: __('Certificates', 'iarf-network'),
});

/** Of all participants, as a percentage; none enrolled is none of them. */
const rate = (count: number, enrolled: number) =>
    formatPercent(enrolled ? Math.round((count / enrolled) * 100) : 0);

/** Every day of the period, with zero for a day on which nobody was active. */
const everyDay = (trends: LearningSummary['trends'], days: number) => {
    const active = new Map(
        trends.map((row) => [String(row.rollup_date), Number(row.active_learners || 0)]),
    );
    return Array.from({ length: days }, (_, index) => {
        const date = new Date(Date.now() - (days - 1 - index) * 86_400_000)
            .toISOString()
            .slice(0, 10);
        return { date, value: active.get(date) ?? 0 };
    });
};

/** How the people enrolled in a course are getting on. */
export default function OverviewModule({
    course,
    summary,
    loading,
}: {
    course: Course;
    summary?: LearningSummary;
    loading: boolean;
}) {
    if (loading)
        return (
            <div className="grid animate-pulse gap-4 sm:grid-cols-2 xl:grid-cols-4">
                {Array.from({ length: 8 }, (_, index) => (
                    <div key={index} className="h-32 rounded-2xl bg-gray-100" />
                ))}
            </div>
        );
    if (!summary)
        return (
            <Notice
                tone="amber"
                title={__('Learning records are not switched on for this course.', 'iarf-network')}
            >
                {__('Everything else in this workspace works as usual.', 'iarf-network')}
            </Notice>
        );
    const { metrics, trends } = summary;
    const days = everyDay(trends, summary.period_days ?? 30);
    const names = moduleNames();
    // The media time of every participant together, not of one learner.
    const together = __('All participants together', 'iarf-network');

    return (
        <div>
            <SectionHeading
                title={__('Learning overview', 'iarf-network')}
                description={sprintf(
                    /* translators: %s: title of a course. */
                    __(
                        'How the participants of %s are getting on. Playing time shows that a recording ran, not that somebody was watching.',
                        'iarf-network',
                    ),
                    course.title,
                )}
            />
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <MetricCard
                    label={__('Participants', 'iarf-network')}
                    value={metrics.enrolled}
                    detail={sprintf(
                        /* translators: %d: number of participants. */
                        _n(
                            '%d active recently',
                            '%d active recently',
                            metrics.active_learners,
                            'iarf-network',
                        ),
                        metrics.active_learners,
                    )}
                    icon="users"
                />
                <MetricCard
                    label={__('Average progress', 'iarf-network')}
                    value={formatPercent(metrics.average_progress)}
                    detail={sprintf(
                        /* translators: %s: percentage of participants, such as "40%". */
                        __('%s of participants active recently', 'iarf-network'),
                        rate(metrics.active_learners, metrics.enrolled),
                    )}
                    icon="chart-line"
                    tone="violet"
                />
                <MetricCard
                    label={__('Completed', 'iarf-network')}
                    value={metrics.completed}
                    detail={sprintf(
                        /* translators: %s: percentage of participants, such as "40%". */
                        __('%s of participants', 'iarf-network'),
                        rate(metrics.completed, metrics.enrolled),
                    )}
                    icon="check-circle"
                    tone="green"
                />
                <MetricCard
                    label={__('Awaiting grading', 'iarf-network')}
                    value={metrics.awaiting_grading}
                    detail={__('Submitted work somebody has to read', 'iarf-network')}
                    icon="clipboard-list"
                    tone={metrics.awaiting_grading ? 'amber' : 'gray'}
                />
                <MetricCard
                    label={__('Recordings played', 'iarf-network')}
                    value={formatDuration(metrics.video_active_seconds)}
                    detail={together}
                    icon="play-circle"
                />
                <MetricCard
                    label={__('Without repeats', 'iarf-network')}
                    value={formatDuration(metrics.video_unique_seconds)}
                    detail={together}
                    icon="film"
                    tone="violet"
                />
                <MetricCard
                    label={__('Ready for a certificate', 'iarf-network')}
                    value={metrics.credential_ready}
                    detail={__('Eligible, or already issued', 'iarf-network')}
                    icon="graduation-cap"
                    tone="green"
                />
                <MetricCard
                    label={__('Last updated', 'iarf-network')}
                    value={
                        summary.data_fresh_at
                            ? formatDateTime(summary.data_fresh_at)
                            : __('No data', 'iarf-network')
                    }
                    detail={__('The newest change to the learning records', 'iarf-network')}
                    icon="arrows-rotate"
                    tone="gray"
                />
            </div>

            <div className="mt-6 grid gap-6 xl:grid-cols-[minmax(0,1.5fr)_minmax(280px,0.7fr)]">
                <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                    <Heading as="h3" size="card" weight="bold" className="mb-5 text-gray-900">
                        {__('Active participants each day', 'iarf-network')}
                    </Heading>
                    {days.some((day) => day.value > 0) ? (
                        <ColumnChart
                            rowHeading={__('Day', 'iarf-network')}
                            series={[__('Active participants', 'iarf-network')]}
                            rows={days.map((day) => ({
                                key: day.date,
                                ...trendLabels(day.date),
                                values: [day.value],
                            }))}
                        />
                    ) : (
                        <p className="flex h-48 items-center justify-center rounded-xl bg-gray-50 text-sm text-gray-500">
                            {__('Nobody has been active yet.', 'iarf-network')}
                        </p>
                    )}
                </section>

                <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                    <Heading as="h3" size="card" weight="bold" className="text-gray-900">
                        {__('What this course uses', 'iarf-network')}
                    </Heading>
                    <ul className="m-0 mt-4 list-none space-y-3 p-0">
                        {Object.entries(summary.modules).map(([name, enabled]) => (
                            <li
                                key={name}
                                className="m-0 flex items-center justify-between gap-3 rounded-lg bg-gray-50 px-3 py-2"
                            >
                                <span className="text-sm font-medium text-gray-700">
                                    {names[name] ?? name.replaceAll('_', ' ')}
                                </span>
                                <span
                                    className={`inline-flex items-center gap-1 text-xs font-bold ${enabled ? 'text-green-700' : 'text-gray-500'}`}
                                >
                                    <Icon name={enabled ? 'check-circle' : 'circle'} />{' '}
                                    {enabled
                                        ? __('In use', 'iarf-network')
                                        : __('Hidden', 'iarf-network')}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-4 text-xs leading-5 text-gray-500">
                        {__(
                            'What is hidden appears neither here nor to participants, unless earlier records still need it.',
                            'iarf-network',
                        )}
                    </p>
                </section>
            </div>
        </div>
    );
}
