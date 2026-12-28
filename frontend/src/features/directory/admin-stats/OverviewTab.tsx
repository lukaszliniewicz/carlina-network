import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { getAdminStatsOverview } from '@/api';
import { Button } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import AnalyticsOverview from './AnalyticsOverview';

export default function OverviewTab({
    days,
    onDaysChange,
}: {
    days: number;
    onDaysChange: (days: number) => void;
}) {
    const { data, error, refetch } = useQuery({
        queryKey: ['admin-stats', days],
        queryFn: () => getAdminStatsOverview(days),
        placeholderData: keepPreviousData,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
        refetchInterval: 300_000,
    });

    if (data) return <AnalyticsOverview stats={data} days={days} onDaysChange={onDaysChange} />;
    if (error)
        return (
            <div role="alert" className="py-12 text-center">
                <p className="mb-4">
                    {getApiErrorMessage(
                        error,
                        __('The statistics could not be loaded.', 'iarf-network'),
                    )}
                </p>
                <Button label={__('Try again', 'iarf-network')} onClick={() => void refetch()} />
            </div>
        );
    return (
        <p role="status" className="py-12 text-center text-gray-500">
            {__('Loading the statistics…', 'iarf-network')}
        </p>
    );
}
