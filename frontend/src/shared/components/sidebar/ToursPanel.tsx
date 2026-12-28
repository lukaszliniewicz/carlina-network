import { useQuery } from '@tanstack/react-query';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { shellRestGet } from '@/shared/utils/shellRest';
import Icon from '../ShellIcon';
import { sidebarPaths } from './menu';
import { PanelEmpty, PanelFailed, PanelLoading } from './PanelParts';
import type { PanelProps } from './types';

interface CommunityTour {
    id: number | string;
    name: string;
    year?: number | string;
    url: string;
    group_url?: string;
}

export default function ToursPanel({ Link, onNavigate }: PanelProps) {
    const query = useQuery({
        queryKey: ['my-tours'],
        queryFn: ({ signal }) =>
            shellRestGet<CommunityTour[]>('community-tour/v1/users/me/tours', signal),
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const tours = Array.isArray(query.data) ? query.data : [];
    const button =
        'sidebar-preview-action sidebar-preview-action--neutral sidebar-preview-action--center';

    return (
        <div className="flyout-content active sidebar-preview-panel sidebar-preview-panel--muted">
            <div className="sidebar-preview-body">
                {query.isLoading ? (
                    <PanelLoading>{__('Loading your tours…', 'iarf-network')}</PanelLoading>
                ) : query.isLoadingError ? (
                    <PanelFailed query={query}>
                        {__('Your tours could not be loaded', 'iarf-network')}
                    </PanelFailed>
                ) : tours.length === 0 ? (
                    <PanelEmpty icon="map-location-dot" title={__('No tours yet', 'iarf-network')}>
                        {__('Tours you join or manage will appear here.', 'iarf-network')}
                    </PanelEmpty>
                ) : (
                    <ul className="sidebar-preview-list">
                        {tours.map((tour) => (
                            <li key={tour.id} className="sidebar-preview-card">
                                <span className="sidebar-preview-card-title">
                                    {tour.name} {tour.year ? `(${tour.year})` : ''}
                                </span>
                                <span className="mt-3 flex gap-2">
                                    {/* The tour is an application of its own. */}
                                    <a href={tour.url} className={button}>
                                        <Icon
                                            name="map-location-dot"
                                            className="sidebar-preview-action-icon"
                                        />
                                        {__('Tour', 'iarf-network')}
                                    </a>
                                    {tour.group_url && (
                                        <Link
                                            to={tour.group_url}
                                            onClick={onNavigate}
                                            className={button}
                                        >
                                            <Icon
                                                name="users"
                                                className="sidebar-preview-action-icon"
                                            />
                                            {__('Group', 'iarf-network')}
                                        </Link>
                                    )}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            <div className="sidebar-preview-footer">
                <Link to={`${sidebarPaths().me}/tours`} onClick={onNavigate} className={button}>
                    {__('View all tours', 'iarf-network')}
                </Link>
            </div>
        </div>
    );
}
