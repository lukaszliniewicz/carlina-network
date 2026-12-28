import { useQuery } from '@tanstack/react-query';
import { getAdminStatsDemographics } from '@/api';
import { Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { numberLabel } from './statsFormat';
import './memberDemographics.css';

interface Answer {
    key: string;
    label: string;
    count: number;
}

/** How often each answer was given, the most frequent first. */
function Breakdown({ title, answers }: { title: string; answers: Answer[] }) {
    const most = Math.max(1, ...answers.map(({ count }) => count));
    return (
        <section className="analytics-panel member-demographics__panel">
            <Heading as="h3" size="card">
                {title}
            </Heading>
            {answers.length ? (
                <ul>
                    {answers.map(({ key, label, count }) => (
                        <li key={key}>
                            <span>{label}</span>
                            <strong>{numberLabel(count)}</strong>
                            <span
                                aria-hidden="true"
                                className="member-demographics__bar"
                                style={{ width: `${(count / most) * 100}%` }}
                            />
                        </li>
                    ))}
                </ul>
            ) : (
                <p>{__('No answers yet.', 'iarf-network')}</p>
            )}
        </section>
    );
}

/** Who the members are, by the filters the directory is set up with. */
export default function MemberDemographics() {
    const { data, isPending, error } = useQuery({
        queryKey: ['admin-stats-demographics'],
        queryFn: getAdminStatsDemographics,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    if (isPending) return <p role="status">{__('Loading demographics…', 'iarf-network')}</p>;
    if (error)
        return (
            <p role="alert">
                {getApiErrorMessage(error, __('Demographics could not be loaded.', 'iarf-network'))}
            </p>
        );
    return (
        <div className="member-demographics animate-fade-in">
            {data.demographics.map(({ field_key, label, values }) => (
                <Breakdown
                    key={field_key}
                    title={label}
                    answers={values.map(({ value, label: answer, count }) => ({
                        key: value,
                        label: answer,
                        count,
                    }))}
                />
            ))}
            <Breakdown
                title={__('Email digest frequency', 'iarf-network')}
                answers={data.digests
                    .map(({ name, value }) => ({ key: name, label: name, count: value }))
                    .sort((a, b) => b.count - a.count)}
            />
        </div>
    );
}
