import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useOutletContext } from 'react-router';
import api, { acceptGroupInvite, getGroupInvites, rejectGroupInvite } from '@/api';
import type { Group } from '@/types';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { toast } from '@/shared/feedback';
import { interpolate } from '@/shared/i18n/interpolate';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { settings } from './memberModels';
import { htmlToPlainText } from '@/shared/utils/plainText';
import type { EmbeddedMemberSectionProps, MemberOutletContext } from './memberModels';
import { MemberSharedTopics } from './MemberSharedTopics';

// The profile barrel still exports the section from here.
export { MemberSharedTopics };

const groupVisibilityLabel = (status: string) => {
    switch (status) {
        case 'public':
            return _x('public', 'group visibility', 'iarf-network');
        case 'private':
            return _x('private', 'group visibility', 'iarf-network');
        case 'hidden':
            return _x('hidden', 'group visibility', 'iarf-network');
        default:
            return status;
    }
};

export function MemberGroupInvites({ embedded = false }: EmbeddedMemberSectionProps) {
    const { isOwnProfile } = useOutletContext<MemberOutletContext>();
    const queryClient = useQueryClient();

    const { data: invites, isLoading } = useQuery({
        queryKey: ['group-invites'],
        queryFn: () => getGroupInvites(),
        enabled: isOwnProfile,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const acceptMutation = useMutation({
        mutationFn: (inviteId: number) => acceptGroupInvite(inviteId),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-invites'] });
            queryClient.invalidateQueries({
                queryKey: ['member-groups', Number(settings.user_id)],
            });
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to accept invite', 'iarf-network'))),
    });

    const rejectMutation = useMutation({
        mutationFn: (inviteId: number) => rejectGroupInvite(inviteId),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-invites'] });
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to reject invite', 'iarf-network'))),
    });

    if (!isOwnProfile) {
        return (
            <div className="p-8 text-center text-muted">
                {__('You can only see your own group invites.', 'iarf-network')}
            </div>
        );
    }

    if (isLoading) {
        if (embedded) return null;
        return (
            <div className="p-8 text-center text-muted">
                {__('Loading invites...', 'iarf-network')}
            </div>
        );
    }

    if (!invites || invites.length === 0) {
        if (embedded) return null;
        return (
            <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                <Icon name="envelope-open" className="text-4xl text-gray-300 mb-3" />
                <p className="text-gray-500 font-medium">
                    {__('No pending group invitations.', 'iarf-network')}
                </p>
            </div>
        );
    }

    return (
        <div
            className={`bg-white p-6 rounded-xl border border-gray-100 shadow-sm ${embedded ? 'mb-8' : ''}`}
        >
            <h2 className="text-2xl font-heading text-primary mb-6">
                {__('Group Invitations', 'iarf-network')}
            </h2>
            <div className="space-y-4">
                {invites.map((invite) => (
                    <div
                        key={invite.id}
                        className="p-4 rounded-lg flex flex-col sm:flex-row justify-between items-center gap-4 bg-background-alt border border-border"
                    >
                        <div className="flex items-center gap-4 flex-1">
                            {invite.group_avatar ? (
                                <img
                                    loading="lazy"
                                    decoding="async"
                                    src={invite.group_avatar}
                                    className="w-12 h-12 rounded-full border border-white shadow-sm object-cover"
                                    alt=""
                                />
                            ) : (
                                <div className="w-12 h-12 rounded-full bg-gray-200 flex items-center justify-center text-gray-600">
                                    <Icon name="users" />
                                </div>
                            )}
                            <div className="min-w-0">
                                <h4 className="font-bold text-gray-900 truncate">
                                    {htmlToPlainText(invite.group_name)}
                                </h4>
                                <div className="text-sm text-gray-600 truncate">
                                    {interpolate(__('Invited by <name/>', 'iarf-network'), {
                                        name: (
                                            <span className="font-medium">
                                                {invite.inviter_name}
                                            </span>
                                        ),
                                    })}
                                </div>
                                <span className="text-xs text-muted mt-0.5 block">
                                    {invite.date_modified
                                        ? new Date(invite.date_modified).toLocaleDateString(
                                              displayLocale(),
                                          )
                                        : __('Recently', 'iarf-network')}
                                </span>
                            </div>
                        </div>

                        <div className="flex gap-3 flex-shrink-0">
                            <button
                                onClick={() => rejectMutation.mutate(invite.id)}
                                disabled={rejectMutation.isPending}
                                className="text-xs font-bold text-red-500 hover:text-red-700 px-3 py-2"
                            >
                                {__('Reject', 'iarf-network')}
                            </button>
                            <button
                                onClick={() => acceptMutation.mutate(invite.id)}
                                disabled={acceptMutation.isPending}
                                className="bg-primary text-white px-5 py-2 rounded-base hover:opacity-90 font-bold shadow-sm text-xs"
                            >
                                {__('Accept', 'iarf-network')}
                            </button>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}

export function MemberGroups() {
    const { member, isOwnProfile } = useOutletContext<MemberOutletContext>();
    const settings = window.IARF_Settings || {};
    const ROOT = settings.app_root || '/network';

    const { data, fetchNextPage, hasNextPage, isFetchingNextPage, isLoading, isError } =
        useInfiniteQuery({
            queryKey: ['member-groups', member.id, isOwnProfile],
            queryFn: ({ pageParam = 1 }) =>
                api
                    .get<Group[]>('buddypress/v1/groups', {
                        params: {
                            user_id: member.id,
                            per_page: 20,
                            page: pageParam,
                            populate_extras: true,
                            status: isOwnProfile ? 'public,private,hidden' : 'public',
                        },
                    })
                    .then((res) => res.data),
            initialPageParam: 1,
            getNextPageParam: (lastPage, allPages) => {
                return lastPage.length === 20 ? allPages.length + 1 : undefined;
            },
            staleTime: NETWORK_QUERY_STALE_TIME.directory,
            gcTime: NETWORK_QUERY_GC_TIME.route,
        });

    if (isLoading)
        return (
            <div className="p-8 text-center text-muted">
                <Icon name="spinner" className="animate-spin" />{' '}
                {__('Loading groups...', 'iarf-network')}
            </div>
        );
    if (isError)
        return (
            <div className="p-8 text-center text-red-500">
                {__('Error loading groups.', 'iarf-network')}
            </div>
        );

    const groups = data?.pages?.flatMap((page) => page) || [];

    return (
        <div>
            {isOwnProfile && <MemberGroupInvites embedded={true} />}
            {isOwnProfile && <MemberSharedTopics embedded={true} />}

            {groups.length === 0 && (
                <div className="p-8 text-center text-muted">
                    {__('No groups found.', 'iarf-network')}
                </div>
            )}

            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                {groups.map((group) => (
                    <div
                        key={group.id}
                        className="bg-white border border-border rounded-xl p-6 shadow-sm hover:shadow-md transition-all flex items-center gap-4"
                    >
                        {group.avatar_urls?.full ? (
                            <img
                                loading="lazy"
                                decoding="async"
                                src={group.avatar_urls.full}
                                alt={group.name}
                                className="w-16 h-16 rounded-full border border-gray-100 object-cover bg-gray-50"
                            />
                        ) : (
                            <div className="w-16 h-16 rounded-full bg-primary-subtle text-primary flex items-center justify-center text-2xl border border-border">
                                <Icon name="users" />
                            </div>
                        )}
                        <div className="flex-1 min-w-0">
                            <Link to={`${ROOT}/groups/${group.slug}`} className="block">
                                <SafeHtml
                                    as="h3"
                                    className="font-heading font-bold text-lg text-primary truncate hover:opacity-80 transition-opacity"
                                    html={group.name}
                                    policy="inline"
                                />
                            </Link>
                            <div className="text-xs text-muted mt-1 flex items-center gap-2">
                                <span className="bg-gray-100 px-2 py-0.5 rounded text-gray-600 uppercase text-[11px] font-bold tracking-wider">
                                    {groupVisibilityLabel(group.status)}
                                </span>
                                <span>
                                    {sprintf(
                                        /* translators: %d: the number of members in the group. */
                                        _n(
                                            '%d Member',
                                            '%d Members',
                                            group.total_member_count ?? 0,
                                            'iarf-network',
                                        ),
                                        group.total_member_count,
                                    )}
                                </span>
                            </div>
                        </div>
                    </div>
                ))}
            </div>
            {hasNextPage && (
                <div className="mt-8 text-center">
                    <button
                        onClick={() => fetchNextPage()}
                        disabled={isFetchingNextPage}
                        className="bg-primary text-white px-6 py-2 rounded hover:opacity-90 transition-opacity"
                    >
                        {isFetchingNextPage
                            ? __('Loading...', 'iarf-network')
                            : __('Load More', 'iarf-network')}
                    </button>
                </div>
            )}
        </div>
    );
}
