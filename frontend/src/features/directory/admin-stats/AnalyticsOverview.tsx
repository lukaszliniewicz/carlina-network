import { useState } from 'react';
import type { AdminStatsOverview, AdminStatsPeriod } from '@/api';
import ColumnChart from '@/shared/components/charts/ColumnChart';
import { Button, Heading } from '@/shared/components/ui';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { dayLabel, numberLabel } from './statsFormat';

type PeriodMetric = Exclude<keyof AdminStatsPeriod, 'start' | 'end'>;

const metricLabels = (): Record<PeriodMetric, string> => ({
    active_users: __('Active members', 'iarf-network'),
    items_viewed: __('Feed posts seen', 'iarf-network'),
    post_global: __('Network posts', 'iarf-network'),
    post_group: __('Group posts', 'iarf-network'),
    comment: __('Comments', 'iarf-network'),
});

const METRICS: PeriodMetric[] = [
    'active_users',
    'items_viewed',
    'post_global',
    'post_group',
    'comment',
];

const rangeLabel = ({ start, end }: AdminStatsPeriod) => `${dayLabel(start)} – ${dayLabel(end)}`;

export default function AnalyticsOverview({
    stats,
    days,
    onDaysChange,
}: {
    stats: AdminStatsOverview;
    days: number;
    onDaysChange: (days: number) => void;
}) {
    const [period, setPeriod] = useState<'week' | 'month'>('week');
    const rows = stats.periods?.[period] ?? [];
    const { totals } = stats;
    const labels = metricLabels();
    const figures = [
        [
            __('Registered members', 'iarf-network'),
            totals.total_registered,
            __('All current members', 'iarf-network'),
        ],
        [
            labels.active_users,
            totals.active_users,
            __('Came at least once in this range', 'iarf-network'),
        ],
        [
            __('Posts', 'iarf-network'),
            totals.post_global + totals.post_group,
            __('Network and group posts', 'iarf-network'),
        ],
        [labels.comment, totals.comment, __('Replies in this range', 'iarf-network')],
        [
            labels.items_viewed,
            totals.items_viewed,
            __('Once for each member, post and day', 'iarf-network'),
        ],
    ] as const;
    const charts: Array<{ title: string; metrics: PeriodMetric[] }> = [
        { title: labels.active_users, metrics: ['active_users'] },
        {
            title: __('Posts and discussion', 'iarf-network'),
            metrics: ['post_global', 'post_group', 'comment'],
        },
        { title: labels.items_viewed, metrics: ['items_viewed'] },
    ];
    const columns = (metrics: PeriodMetric[]) =>
        rows.map((row) => ({
            key: row.start,
            label: rangeLabel(row),
            shortLabel: dayLabel(
                row.start,
                period === 'week'
                    ? { day: 'numeric', month: 'short' }
                    : { month: 'short', year: '2-digit' },
            ),
            values: metrics.map((metric) => row[metric]),
        }));

    return (
        <div className="space-y-6 animate-fade-in">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div
                    className="flex flex-wrap gap-1"
                    role="group"
                    aria-label={__('Date range', 'iarf-network')}
                >
                    {[7, 30, 90, 180, 365].map((value) => (
                        <Button
                            key={value}
                            onClick={() => onDaysChange(value)}
                            variant={days === value ? 'selected' : 'ghost'}
                            aria-pressed={days === value}
                            size="sm"
                            label={sprintf(
                                /* translators: %d: number of days. */
                                _n('Last %d day', 'Last %d days', value, 'iarf-network'),
                                value,
                            )}
                        />
                    ))}
                </div>
                <div
                    className="flex gap-1"
                    role="group"
                    aria-label={__('Summary period', 'iarf-network')}
                >
                    <Button
                        onClick={() => setPeriod('week')}
                        variant={period === 'week' ? 'selected' : 'ghost'}
                        aria-pressed={period === 'week'}
                        size="sm"
                        label={__('Weekly', 'iarf-network')}
                    />
                    <Button
                        onClick={() => setPeriod('month')}
                        variant={period === 'month' ? 'selected' : 'ghost'}
                        aria-pressed={period === 'month'}
                        size="sm"
                        label={__('Monthly', 'iarf-network')}
                    />
                </div>
            </div>
            <dl className="analytics-panel analytics-figures">
                {figures.map(([title, value, detail]) => (
                    <div key={title}>
                        <dt>{title}</dt>
                        <dd>
                            <strong>{numberLabel(value)}</strong>
                            <span>{detail}</span>
                        </dd>
                    </div>
                ))}
            </dl>
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                {charts.map(({ title, metrics }) => (
                    <section key={title} className="analytics-panel p-4 sm:p-6">
                        <Heading as="h2" size="card" className="analytics-chart-title">
                            {title}
                        </Heading>
                        <ColumnChart
                            rowHeading={__('Period', 'iarf-network')}
                            series={metrics.map((metric) => labels[metric])}
                            rows={columns(metrics)}
                        />
                    </section>
                ))}
                <section
                    className="analytics-panel p-4 sm:p-6"
                    aria-labelledby="analytics-search-title"
                >
                    <Heading
                        as="h2"
                        size="card"
                        id="analytics-search-title"
                        className="analytics-chart-title"
                    >
                        {__('Top search terms', 'iarf-network')}
                    </Heading>
                    {stats.top_searches.length ? (
                        <table className="analytics-table w-full text-sm text-left">
                            <thead>
                                <tr>
                                    <th scope="col">{__('Term', 'iarf-network')}</th>
                                    <th scope="col">{__('Searches', 'iarf-network')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {stats.top_searches.map((search) => (
                                    <tr key={search.term}>
                                        <th scope="row">{search.term}</th>
                                        <td>{numberLabel(search.count)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    ) : (
                        <p className="py-4 text-sm text-gray-500">
                            {__('No search data in this range.', 'iarf-network')}
                        </p>
                    )}
                </section>
            </div>
            <section
                className="analytics-panel p-4 sm:p-6"
                aria-labelledby="analytics-summary-title"
            >
                <Heading as="h2" size="card" id="analytics-summary-title">
                    {__('Activity by period', 'iarf-network')}
                </Heading>
                <p className="mt-2 mb-4 text-sm text-gray-500">
                    {__(
                        'Active members are counted once per period. First and last periods may be partial.',
                        'iarf-network',
                    )}
                </p>
                <div
                    className="max-h-[28rem] overflow-auto rounded-lg border border-gray-200"
                    tabIndex={0}
                    role="region"
                    aria-label={__('Activity summary table', 'iarf-network')}
                >
                    <table className="analytics-table w-full text-sm">
                        <thead>
                            <tr>
                                <th scope="col">{__('Period', 'iarf-network')}</th>
                                {METRICS.map((metric) => (
                                    <th key={metric} scope="col">
                                        {labels[metric]}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {[...rows].reverse().map((row) => (
                                <tr key={row.start}>
                                    <th scope="row">{rangeLabel(row)}</th>
                                    {METRICS.map((metric) => (
                                        <td key={metric}>{numberLabel(row[metric])}</td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {rows.length === 0 && (
                        <p className="p-6 text-sm text-gray-500">
                            {__('No period data available.', 'iarf-network')}
                        </p>
                    )}
                </div>
            </section>
        </div>
    );
}
