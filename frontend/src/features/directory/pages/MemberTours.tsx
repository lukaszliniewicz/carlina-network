import { useQuery } from '@tanstack/react-query';
import { Navigate, useOutletContext } from 'react-router';
import client from '@/api/client';
import Icon from '@/shared/components/Icon';
import ProductState from '@/shared/components/ProductState';
import { Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { htmlToPlainText } from '@/shared/utils/plainText';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

type Tour = {
    id: number;
    name: string;
    slug: string;
    year?: number | string;
    description?: string;
    url: string;
    group_url?: string;
};

type MemberOutletContext = {
    isOwnProfile: boolean;
};

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

export default function MemberTours() {
    const { isOwnProfile } = useOutletContext<MemberOutletContext>();
    const hasTours = Boolean(settings.has_community_tours);
    const ownToursUrl = `${ROOT}/members/${settings.user_slug || ''}/tours`;
    const query = useQuery({
        queryKey: ['my-tours'],
        queryFn: () =>
            client
                .get<Tour[]>('community-tour/v1/users/me/tours')
                .then((response) => response.data),
        enabled: isOwnProfile && hasTours,
        retry: 1,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchOnWindowFocus: true,
    });

    if (!isOwnProfile) return <Navigate to={ownToursUrl} replace />;

    if (!hasTours) {
        return (
            <ProductState
                kind="empty"
                title={__('Tours are not available', 'iarf-network')}
                message={__(
                    'The Community Tours module is not active on this site.',
                    'iarf-network',
                )}
            />
        );
    }

    if (query.isError) {
        return (
            <ProductState
                kind="error"
                title={__('Your tours could not be loaded', 'iarf-network')}
                message={__(
                    'Please try again. No tour information has been changed.',
                    'iarf-network',
                )}
                actions={
                    <button
                        type="button"
                        onClick={() => query.refetch()}
                        className="rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white"
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                }
            />
        );
    }

    const tours = Array.isArray(query.data) ? query.data : [];

    return (
        <section className="mx-auto max-w-6xl px-4 pb-12" aria-labelledby="member-tours-title">
            <header className="mb-6 border-b border-gray-200 pb-5">
                <Heading
                    as="h1"
                    size="page"
                    weight="bold"
                    id="member-tours-title"
                    className="text-gray-900"
                >
                    {__('Tours', 'iarf-network')}
                </Heading>
                <p className="mt-2 max-w-3xl text-sm text-gray-600">
                    {__(
                        'Tours you participate in or manage, with quick access to both the tour experience and its Network group.',
                        'iarf-network',
                    )}
                </p>
            </header>

            {query.isLoading ? (
                <div
                    className="rounded-xl border border-gray-200 bg-white py-24 text-center text-gray-500"
                    role="status"
                >
                    <Icon name="spinner" className="mr-2 animate-spin text-primary" />{' '}
                    {__('Loading your tours…', 'iarf-network')}
                </div>
            ) : tours.length === 0 ? (
                <ProductState
                    kind="empty"
                    title={__('No tours yet', 'iarf-network')}
                    message={__('Tours you join or manage will appear here.', 'iarf-network')}
                />
            ) : (
                <div className="grid gap-5 md:grid-cols-2">
                    {tours.map((tour) => (
                        <article
                            key={tour.id}
                            className="flex min-w-0 flex-col rounded-2xl border border-gray-200 bg-white p-5 shadow-sm transition-shadow hover:shadow-md"
                        >
                            <div className="flex items-start gap-4">
                                <span className="flex h-12 w-12 flex-none items-center justify-center rounded-xl bg-indigo-50 text-xl text-indigo-700">
                                    <Icon name="map-location-dot" />
                                </span>
                                <div className="min-w-0">
                                    <Heading
                                        as="h2"
                                        size="card"
                                        weight="bold"
                                        className="leading-snug text-gray-900"
                                    >
                                        {tour.name}
                                    </Heading>
                                    {tour.year && (
                                        <p className="mt-1 text-xs font-bold uppercase tracking-wider text-gray-500">
                                            {tour.year}
                                        </p>
                                    )}
                                </div>
                            </div>

                            {tour.description && (
                                <p className="mt-4 line-clamp-4 text-sm leading-6 text-gray-600">
                                    {htmlToPlainText(tour.description)}
                                </p>
                            )}

                            <div className="mt-auto flex flex-wrap gap-3 pt-5">
                                <a
                                    href={tour.url}
                                    className="inline-flex min-h-10 flex-1 items-center justify-center rounded-lg bg-indigo-700 px-4 py-2 text-sm font-bold text-white hover:bg-indigo-800"
                                >
                                    <Icon name="map-location-dot" className="mr-2" />{' '}
                                    {__('Open tour', 'iarf-network')}
                                </a>
                                {tour.group_url && (
                                    <a
                                        href={tour.group_url}
                                        className="inline-flex min-h-10 flex-1 items-center justify-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50"
                                    >
                                        <Icon name="users" className="mr-2" />{' '}
                                        {__('Tour group', 'iarf-network')}
                                    </a>
                                )}
                            </div>
                        </article>
                    ))}
                </div>
            )}
        </section>
    );
}
