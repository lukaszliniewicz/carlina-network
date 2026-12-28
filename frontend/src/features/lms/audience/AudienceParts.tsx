import type { ReactNode } from 'react';
import { AUDIENCE_ALL, type AudiencePeriod, type AudienceVideo } from '@/api/lms/audience';
import { SelectField } from '@/shared/components/ui';
import { formatPercent } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { bothOf, countLabel, dayLabel, periodLabel, retention } from './audienceFormat';
import './audience.css';

export function PeriodSelect({
    period,
    periods,
    onChange,
}: {
    period: AudiencePeriod;
    periods: AudiencePeriod[];
    onChange: (period: AudiencePeriod) => void;
}) {
    return (
        <label className="audience-period">
            <span className="sr-only">{__('Period', 'iarf-network')}</span>
            <SelectField value={period} onChange={(event) => onChange(event.target.value)}>
                {[...periods, AUDIENCE_ALL].map((value) => (
                    <option key={value} value={value}>
                        {periodLabel(value)}
                    </option>
                ))}
            </SelectField>
        </label>
    );
}

/** One of the few numbers that answer the question on their own. */
export function Figure({
    value,
    children,
    detail,
}: {
    value: number;
    children: ReactNode;
    detail?: string;
}) {
    return (
        <div>
            <dt>{children}</dt>
            <dd>
                <strong>{countLabel(value)}</strong>
                {detail && <span>{detail}</span>}
            </dd>
        </div>
    );
}

/**
 * How far plays got, drawn along the recording: the height at each point is the share of plays
 * that reached it.
 */
export function RetentionCurve({ video }: { video: AudienceVideo }) {
    if (bothOf(video.plays) === 0)
        return <span className="audience-none">{__('Not played', 'iarf-network')}</span>;
    const points = retention(video);
    const [, quarter, half, threeQuarters, end] = points;
    const line = points.map(({ at, share }) => `${at * 100},${26 - share * 24}`).join(' ');
    const description = sprintf(
        /* translators: 1 to 4: percentages of plays, such as "80%". */
        __(
            '%1$s got a quarter of the way, %2$s half, %3$s three quarters and %4$s to the end.',
            'iarf-network',
        ),
        formatPercent(quarter.share * 100),
        formatPercent(half.share * 100),
        formatPercent(threeQuarters.share * 100),
        formatPercent(end.share * 100),
    );
    return (
        <span className="audience-curve iarf-chart-colours" title={description}>
            <svg viewBox="0 0 90 26" preserveAspectRatio="none" aria-hidden="true">
                <polygon points={`0,26 ${line} 90,26`} />
                <polyline points={line} />
            </svg>
            <span className="sr-only">{description}</span>
            <span aria-hidden="true">
                {sprintf(
                    /* translators: %s: percentage of plays, such as "44%". */
                    __('%s to the end', 'iarf-network'),
                    formatPercent(end.share * 100),
                )}
            </span>
        </span>
    );
}

/** What the numbers mean, where they are read. */
export function HowCounted({ since }: { since: string | null }) {
    return (
        <div className="audience-how">
            <p>
                {__(
                    'Course staff and administrators are left out. Members are counted once a month, without keeping who they were. People who are not signed in are only counted as opens and plays.',
                    'iarf-network',
                )}
            </p>
            <p>
                {__(
                    'A play counts after a few seconds, and reaches the end at nine tenths of the recording.',
                    'iarf-network',
                )}{' '}
                {since &&
                    sprintf(
                        /* translators: %s: date. */
                        __('Counting began on %s.', 'iarf-network'),
                        dayLabel(since),
                    )}
            </p>
        </div>
    );
}
