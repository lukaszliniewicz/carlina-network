import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { getCourseAudience, type AudienceItem, type CourseAudience } from '@/api/lms/audience';
import type { Course } from '@/types';
import ColumnChart from '@/shared/components/charts/ColumnChart';
import ProductState from '@/shared/components/ProductState';
import { Button, Heading } from '@/shared/components/ui';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { Figure, HowCounted, PeriodSelect, RetentionCurve } from './AudienceParts';
import { bothOf, countLabel, trendLabels } from './audienceFormat';

const visitorsDetail = (visitors: number) =>
    visitors > 0
        ? sprintf(
              /* translators: %s: number of times. */
              _n(
                  '%s by someone not signed in',
                  '%s by people not signed in',
                  visitors,
                  'iarf-network',
              ),
              countLabel(visitors),
          )
        : undefined;

/** One course's audience: who came, when, and how far they got (docs/AUDIENCE_STATISTICS.md). */
export default function AudienceModule({ course }: { course: Course }) {
    const courseId = Number(course.id);
    const [period, setPeriod] = useState<string>();
    const { data, isError, isPending, isPlaceholderData, refetch } = useQuery({
        queryKey: ['lms-course-audience', courseId, period ?? 'current'],
        queryFn: () => getCourseAudience(courseId, period),
        placeholderData: keepPreviousData,
        staleTime: 60_000,
    });

    if (isError)
        return (
            <ProductState
                kind="error"
                title={__('The audience could not be loaded', 'iarf-network')}
                message={__('Please try again in a moment.', 'iarf-network')}
                actions={
                    <Button
                        label={__('Try again', 'iarf-network')}
                        // From a month that will not load, back to the current one.
                        onClick={() => (period ? setPeriod(undefined) : void refetch())}
                    />
                }
            />
        );

    return (
        <div className="audience" aria-busy={isPending || isPlaceholderData}>
            <header className="audience__header">
                <div>
                    <Heading as="h2" size="section" weight="bold">
                        {_x('Audience', 'people who came to a course', 'iarf-network')}
                    </Heading>
                    <p>
                        {__(
                            'How many people came, what they opened and how much they watched.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                {data && (
                    <PeriodSelect
                        period={period ?? data.period}
                        periods={data.periods}
                        onChange={setPeriod}
                    />
                )}
            </header>
            {data ? (
                <AudienceReport data={data} />
            ) : (
                <p role="status" className="audience__loading">
                    {__('Loading the audience…', 'iarf-network')}
                </p>
            )}
        </div>
    );
}

function AudienceReport({ data }: { data: CourseAudience }) {
    const { course, trend, items } = data;
    if (!data.measured_since)
        return (
            <ProductState
                kind="empty"
                title={__('Nothing has been counted yet', 'iarf-network')}
                message={__(
                    'The first numbers appear when someone outside the course team opens this course.',
                    'iarf-network',
                )}
            />
        );
    const plays = bothOf(course.video.plays);
    const sessions = items.filter(({ object }) => object === 'session');
    const readings = items.filter(({ object }) => object !== 'session');
    const byDay = (trend[0]?.date.length ?? 0) > 7;

    return (
        <>
            <dl className="audience__figures">
                {course.people !== null && (
                    <Figure value={course.people}>
                        {__('Members who opened it', 'iarf-network')}
                    </Figure>
                )}
                <Figure value={bothOf(course.opens)} detail={visitorsDetail(course.opens.visitor)}>
                    {__('Times opened', 'iarf-network')}
                </Figure>
                {course.people_watched !== null && (
                    <Figure value={course.people_watched}>
                        {__('Members who watched', 'iarf-network')}
                    </Figure>
                )}
                <Figure
                    value={plays}
                    detail={
                        plays > 0
                            ? sprintf(
                                  /* translators: %s: number of plays. */
                                  __('%s to the end', 'iarf-network'),
                                  countLabel(course.video.reached.finished),
                              )
                            : undefined
                    }
                >
                    {__('Recordings played', 'iarf-network')}
                </Figure>
            </dl>

            <section>
                <Heading as="h3" size="card" weight="bold">
                    {byDay
                        ? __('Opened each day', 'iarf-network')
                        : __('Opened each month', 'iarf-network')}
                </Heading>
                <ColumnChart
                    rowHeading={byDay ? __('Day', 'iarf-network') : __('Month', 'iarf-network')}
                    series={[__('Members', 'iarf-network'), __('Not signed in', 'iarf-network')]}
                    rows={trend.map(({ date, member, visitor }) => ({
                        key: date,
                        ...trendLabels(date),
                        values: [member, visitor],
                    }))}
                />
            </section>

            {sessions.length > 0 && (
                <section>
                    <Heading as="h3" size="card" weight="bold">
                        {__('Sessions', 'iarf-network')}
                    </Heading>
                    <AudienceTable
                        items={sessions}
                        label={__('Session', 'iarf-network')}
                        people={course.people !== null}
                        video
                    />
                </section>
            )}
            {readings.length > 0 && (
                <section>
                    <Heading as="h3" size="card" weight="bold">
                        {__('Texts and files', 'iarf-network')}
                    </Heading>
                    <AudienceTable
                        items={readings}
                        label={__('Text or file', 'iarf-network')}
                        people={course.people !== null}
                    />
                </section>
            )}
            <HowCounted since={data.measured_since} />
        </>
    );
}

const itemTitle = ({ title, object, id }: AudienceItem) =>
    title ||
    sprintf(
        object === 'session'
            ? /* translators: %d: number that identifies a session. */
              __('Session %d', 'iarf-network')
            : object === 'text'
              ? /* translators: %d: number that identifies a text. */
                __('Text %d', 'iarf-network')
              : /* translators: %d: number that identifies a file. */
                __('File %d', 'iarf-network'),
        id,
    );

function AudienceTable({
    items,
    label,
    people,
    video = false,
}: {
    items: AudienceItem[];
    label: string;
    people: boolean;
    video?: boolean;
}) {
    return (
        <div className="audience-table" role="region" aria-label={label} tabIndex={0}>
            <table>
                <thead>
                    <tr>
                        <th scope="col">{label}</th>
                        <th scope="col">{__('Opened', 'iarf-network')}</th>
                        {people && <th scope="col">{__('Members', 'iarf-network')}</th>}
                        {video && (
                            <>
                                <th scope="col">{__('Played', 'iarf-network')}</th>
                                {people && (
                                    <th scope="col">{__('Members who watched', 'iarf-network')}</th>
                                )}
                                <th scope="col">{__('How far plays got', 'iarf-network')}</th>
                            </>
                        )}
                    </tr>
                </thead>
                <tbody>
                    {items.map((item) => (
                        <tr key={`${item.object}-${item.id}`}>
                            <th scope="row" data-part={item.parent_id ? true : undefined}>
                                {itemTitle(item)}
                                {item.removed && (
                                    <small>{__('No longer in the course', 'iarf-network')}</small>
                                )}
                            </th>
                            <td>{countLabel(bothOf(item.opens))}</td>
                            {people && <td>{countLabel(item.people ?? 0)}</td>}
                            {video &&
                                (item.video ? (
                                    <>
                                        <td>{countLabel(bothOf(item.video.plays))}</td>
                                        {people && (
                                            <td>{countLabel(item.video.people?.started ?? 0)}</td>
                                        )}
                                        <td>
                                            <RetentionCurve video={item.video} />
                                        </td>
                                    </>
                                ) : (
                                    <td colSpan={people ? 3 : 2} className="audience-none">
                                        {__('No recording', 'iarf-network')}
                                    </td>
                                ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
