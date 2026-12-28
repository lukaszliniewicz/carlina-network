import { useState } from 'react';
import { Link } from 'react-router';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { getCoursesAudience } from '@/api';
import { HowCounted, PeriodSelect } from '@/features/lms/audience/AudienceParts';
import { bothOf, countLabel } from '@/features/lms/audience/audienceFormat';
import { courseManagementPath } from '@/features/lms/utils/permalinks';
import { Button } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

/** Every course's audience side by side; each name leads to the course's own page. */
export default function CoursesTab() {
    const [period, setPeriod] = useState<string>();
    const { data, error, isPlaceholderData, refetch } = useQuery({
        queryKey: ['admin-stats-courses', period ?? 'current'],
        queryFn: () => getCoursesAudience(period),
        placeholderData: keepPreviousData,
        staleTime: 60_000,
    });

    if (!data)
        return error ? (
            <div role="alert" className="py-12 text-center">
                <p className="mb-4">
                    {getApiErrorMessage(
                        error,
                        __('The audience of the courses could not be loaded.', 'iarf-network'),
                    )}
                </p>
                <Button
                    label={__('Try again', 'iarf-network')}
                    // From a month that will not load, back to the current one.
                    onClick={() => (period ? setPeriod(undefined) : void refetch())}
                />
            </div>
        ) : (
            <p role="status" className="py-12 text-center text-gray-500">
                {__('Loading the audience…', 'iarf-network')}
            </p>
        );

    const courses = data.courses.toSorted(
        (a, b) => bothOf(b.opens) - bothOf(a.opens) || a.title.localeCompare(b.title),
    );
    const people = courses.some((course) => course.people !== null);

    return (
        <div className="space-y-6 animate-fade-in" aria-busy={isPlaceholderData}>
            <header className="audience__header">
                <p>
                    {__(
                        'How many people opened each course and watched its recordings.',
                        'iarf-network',
                    )}
                </p>
                <PeriodSelect
                    period={period ?? data.period}
                    periods={data.periods}
                    onChange={setPeriod}
                />
            </header>
            {courses.length ? (
                <div
                    className="analytics-panel analytics-courses overflow-x-auto"
                    role="region"
                    aria-label={__('Courses', 'iarf-network')}
                    tabIndex={0}
                >
                    <table className="analytics-table w-full text-sm">
                        <thead>
                            <tr>
                                <th scope="col">{__('Course', 'iarf-network')}</th>
                                <th scope="col">{__('Opened', 'iarf-network')}</th>
                                {people && <th scope="col">{__('Members', 'iarf-network')}</th>}
                                <th scope="col">{__('Recordings played', 'iarf-network')}</th>
                                {people && (
                                    <th scope="col">{__('Members who watched', 'iarf-network')}</th>
                                )}
                                <th scope="col">{__('Played to the end', 'iarf-network')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {courses.map((course) => (
                                <tr key={course.id}>
                                    <th scope="row">
                                        <Link to={courseManagementPath(course, 'audience')}>
                                            {course.title}
                                        </Link>
                                        {course.status !== 'published' && (
                                            <small>{__('Not published', 'iarf-network')}</small>
                                        )}
                                    </th>
                                    <td>{countLabel(bothOf(course.opens))}</td>
                                    {people && <td>{countLabel(course.people ?? 0)}</td>}
                                    <td>{countLabel(bothOf(course.plays))}</td>
                                    {people && <td>{countLabel(course.people_watched ?? 0)}</td>}
                                    <td>{countLabel(course.finished)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <p>{__('Nothing has been counted yet.', 'iarf-network')}</p>
            )}
            <HowCounted since={data.measured_since} />
        </div>
    );
}
