import { useRef } from 'react';
import { useInfiniteQuery } from '@tanstack/react-query';
import { Link, useOutletContext } from 'react-router';
import api from '@/api';
import type { User } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { MemberOutletContext } from './memberModels';
import { Button, LoadFailed } from '@/shared/components/ui';
import FriendRequests from '../../friends/FriendRequests';

const PER_PAGE = 50;

export function MemberFriends() {
    const { member, isOwnProfile } = useOutletContext<MemberOutletContext>();
    const settings = window.IARF_Settings || {};
    const ROOT = settings.app_root || '/network';

    const sectionRef = useRef<HTMLDivElement>(null);

    const query = useInfiniteQuery({
        queryKey: ['member-friends', member.id],
        queryFn: ({ pageParam }) =>
            api
                .get<User[]>(`buddypress/v1/members`, {
                    params: {
                        user_id: member.id,
                        per_page: PER_PAGE,
                        page: pageParam,
                        // The default list leaves out people who have never been active.
                        type: 'alphabetical',
                    },
                })
                .then((res) => res.data),
        initialPageParam: 1,
        getNextPageParam: (last, pages) =>
            last.length === PER_PAGE ? pages.length + 1 : undefined,
        enabled: !!isOwnProfile,
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    if (!isOwnProfile)
        return (
            <div className="p-8 text-center text-muted">
                {__('This list is private.', 'iarf-network')}
            </div>
        );

    const friends = query.data?.pages.flat() ?? [];

    return (
        <div ref={sectionRef} tabIndex={-1} className="outline-none">
            <FriendRequests onAnswered={() => sectionRef.current?.focus()} />
            {query.isLoading && (
                <div className="p-8 text-center text-muted">
                    {__('Loading friends...', 'iarf-network')}
                </div>
            )}
            {query.isLoadingError && <LoadFailed query={query} />}
            {query.isSuccess && friends.length === 0 && (
                <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                    <Icon name="users" className="text-4xl text-gray-300 mb-3" />
                    <p className="text-gray-500 font-medium">
                        {__('No friends yet.', 'iarf-network')}
                    </p>
                </div>
            )}
            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                {friends.map((friend) => (
                    <div
                        key={friend.id}
                        className="bg-white border border-border rounded-xl p-6 shadow-sm hover:shadow-md transition-all flex items-center gap-4"
                    >
                        {friend.avatar_urls?.full ? (
                            <img
                                loading="lazy"
                                decoding="async"
                                src={friend.avatar_urls.full}
                                alt={friend.name}
                                className="w-16 h-16 rounded-full border border-gray-100 object-cover bg-gray-50"
                            />
                        ) : (
                            <div className="w-16 h-16 rounded-full bg-primary-subtle text-primary flex items-center justify-center text-2xl border border-border">
                                <Icon name="user" />
                            </div>
                        )}
                        <div className="flex-1 min-w-0">
                            <Link
                                to={`${ROOT}/members/${friend.slug || friend.mention_name}`}
                                className="block"
                            >
                                <h3 className="font-heading font-bold text-lg text-primary truncate hover:opacity-80 transition-opacity">
                                    {friend.name}
                                </h3>
                            </Link>
                            <div className="text-xs text-muted mt-1">@{friend.mention_name}</div>
                        </div>
                    </div>
                ))}
            </div>
            {query.hasNextPage && (
                <div className="mt-8 text-center">
                    <Button
                        label={
                            query.isFetchingNextPage
                                ? __('Loading...', 'iarf-network')
                                : __('Load More', 'iarf-network')
                        }
                        disabled={query.isFetchingNextPage}
                        onClick={() => void query.fetchNextPage()}
                    />
                </div>
            )}
        </div>
    );
}
