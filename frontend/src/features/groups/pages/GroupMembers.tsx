import { Link, useOutletContext, useSearchParams } from 'react-router';
import { useMutation, useQueryClient, useInfiniteQuery } from '@tanstack/react-query';
import api, { removeGroupMember, promoteGroupMember } from '@/api';
import { confirmDialog, toast } from '@/shared/feedback';
import Avatar from '@/shared/components/Avatar';
import { RouteLoading } from '@/shared/components/RouteLoading';
import SafeHtml from '@/shared/components/SafeHtml';
import { getApiErrorMessage } from '@/shared/utils/errors';
import {
    NETWORK_QUERY_STALE_TIME,
    NETWORK_QUERY_GC_TIME,
    keepPreviousRouteData,
} from '@/shared/query/networkQueryPolicy';
import { useAddressText } from '@/shared/hooks/useAddressText';
import Icon from '@/shared/components/Icon';
import { TextField } from '@/shared/components/ui';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import type { GroupOutletContext } from './groupOutletContext';
import { Menu, type MenuItem } from '../contacts/contactUi';

const settings = window.IARF_Settings || { user_id: 0 };
const CURRENT_USER_ID = Number(settings.user_id);
const ROOT = settings.app_root || '/network';
const PER_PAGE = 20;

type GroupRole = 'admin' | 'mod' | 'member';
const ROLES: GroupRole[] = ['admin', 'mod', 'member'];
const roleLabels = (): Record<GroupRole, string> => ({
    admin: __('Make Admin', 'iarf-network'),
    mod: __('Make Moderator', 'iarf-network'),
    member: __('Demote', 'iarf-network'),
});

interface GroupMemberExtended {
    bio?: string;
}

interface GroupMember {
    id: number;
    name: string;
    slug?: string;
    mention_name?: string;
    avatar_urls?: { full?: string; thumb?: string };
    is_admin?: boolean;
    is_mod?: boolean;
    iarf_extended?: GroupMemberExtended;
    iarf_card?: MemberDetail[];
    xprofile?: { bio?: string };
    membership_source?: {
        inherited_only?: boolean;
        inherited?: boolean;
        inherited_from?: Array<{ id?: number; name: string }>;
    };
}

interface MemberDetail {
    label: string;
    icon: string;
}

export default function GroupMembers() {
    const { group } = useOutletContext<GroupOutletContext>();
    const id = group.id;
    const isGroupAdmin = group.user_status?.is_admin;
    const queryClient = useQueryClient();

    // The search stays in the address, so the way back from a profile leads to the people that were found.
    const [searchParams, setSearchParams] = useSearchParams();
    const inAddress = searchParams.get('search') || '';
    const settledSearch = inAddress.trim();
    const [searchTerm, search] = useAddressText(inAddress, (term) =>
        setSearchParams(
            (previous) => {
                const next = new URLSearchParams(previous);
                if (term) next.set('search', term);
                else next.delete('search');
                return next;
            },
            { replace: true },
        ),
    );

    const {
        data,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
        isFetching,
        isLoading,
        isError,
        error,
    } = useInfiniteQuery({
        queryKey: ['group-members', id, settledSearch],
        queryFn: ({ pageParam }) =>
            api
                .get<GroupMember[]>(`buddypress/v1/groups/${id}/members`, {
                    params: {
                        page: pageParam,
                        per_page: PER_PAGE,
                        search: settledSearch || undefined,
                        // Explicitly request all roles so Admins/Mods appear
                        roles: ['admin', 'mod', 'member'],
                    },
                })
                .then((res) => ({
                    members: res.data,
                    total: Number(res.headers['x-wp-total']) || 0,
                })),
        initialPageParam: 1,
        getNextPageParam: (lastPage, allPages) =>
            lastPage.members.length === PER_PAGE ? allPages.length + 1 : undefined,
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        // The people on screen stay there while the next search loads.
        placeholderData: keepPreviousRouteData,
    });

    const promoteMutation = useMutation<unknown, unknown, { userId: number; role: GroupRole }>({
        mutationFn: ({ userId, role }) => promoteGroupMember(id, userId, role),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['group-members', id] }),
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Failed to update member role', 'iarf-network')),
            ),
    });

    const removeMutation = useMutation<unknown, unknown, number>({
        mutationFn: (userId) => removeGroupMember(id, userId),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['group-members', id] }),
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to remove member', 'iarf-network'))),
    });

    // A role change or a removal waits for the person's confirmation, which names them.
    const changeRole = async (member: GroupMember, role: GroupRole) => {
        const question = {
            /* translators: %s: the name of the member being made an admin. */
            admin: __('Make %s an admin?', 'iarf-network'),
            /* translators: %s: the name of the member being made a moderator. */
            mod: __('Make %s a moderator?', 'iarf-network'),
            member: member.is_admin
                ? /* translators: %s: the name of the admin being demoted. */
                  __('Remove %s as an admin?', 'iarf-network')
                : /* translators: %s: the name of the moderator being demoted. */
                  __('Remove %s as a moderator?', 'iarf-network'),
        }[role];
        if (
            await confirmDialog({
                title: sprintf(question, member.name),
                message: __('You can change this again later.', 'iarf-network'),
                confirmLabel: roleLabels()[role],
            })
        )
            promoteMutation.mutate({ userId: member.id, role });
    };

    const removeMember = async (member: GroupMember) => {
        if (
            await confirmDialog({
                title: sprintf(
                    /* translators: %s: the name of the member being removed from the group. */
                    __('Remove %s?', 'iarf-network'),
                    member.name,
                ),
                message: member.membership_source?.inherited
                    ? __(
                          'Remove direct membership? The member will remain through the parent group.',
                          'iarf-network',
                      )
                    : __('They will leave this group.', 'iarf-network'),
                confirmLabel: __('Remove', 'iarf-network'),
                tone: 'danger',
            })
        )
            removeMutation.mutate(member.id);
    };

    if (isLoading) return <RouteLoading label={__('Loading members...', 'iarf-network')} compact />;

    if (isError) {
        return (
            <div className="p-8 text-center text-red-500 bg-red-50 rounded-lg border border-red-100">
                <Icon name="exclamation-circle" className="mb-2 text-xl" />
                <p>{__('Unable to load members.', 'iarf-network')}</p>
                <p className="text-xs mt-2 text-red-400">
                    {getApiErrorMessage(
                        error,
                        __('You might not have permission to view this list.', 'iarf-network'),
                    )}
                </p>
            </div>
        );
    }

    const members = data?.pages.flatMap((page) => page.members) ?? [];
    const total = data?.pages[0]?.total ?? 0;
    const searching = searchTerm.trim() !== '';

    return (
        <div>
            {/* A group that fits on one page needs no search. BuddyPress's own count can leave people out. */}
            {(searching || Math.max(Number(group.total_member_count) || 0, total) > PER_PAGE) && (
                <div className="mb-6 flex flex-wrap items-center gap-x-4 gap-y-2">
                    <TextField
                        type="search"
                        icon="search"
                        shellClassName="w-full sm:w-80"
                        aria-label={__("Search this group's members", 'iarf-network')}
                        placeholder={__('Search by name or username...', 'iarf-network')}
                        value={searchTerm}
                        onChange={(event) => search(event.target.value)}
                        maxLength={200}
                    />
                    <p className="text-sm text-gray-500" role="status">
                        {searching &&
                            (isFetching || searchTerm.trim() !== settledSearch
                                ? __('Finding members…', 'iarf-network')
                                : sprintf(
                                      /* translators: %d: the number of members the search found. */
                                      _n(
                                          '%d member found',
                                          '%d members found',
                                          total,
                                          'iarf-network',
                                      ),
                                      total,
                                  ))}
                    </p>
                </div>
            )}
            {members.length === 0 && !searching && (
                <div className="p-8 text-center text-muted">
                    {__('No members found.', 'iarf-network')}
                </div>
            )}
            <div className="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-4 gap-6 items-stretch">
                {members.map((member) => {
                    const extended = member.iarf_extended || {};
                    const details = member.iarf_card ?? [];
                    const bio = extended.bio || member.xprofile?.bio || '';
                    const cleanBio = bio.replace(/<[^>]*>?/gm, '');
                    const truncatedBio =
                        cleanBio.length > 80 ? cleanBio.substring(0, 80) + '...' : cleanBio;
                    const isMe = Number(member.id) === CURRENT_USER_ID;
                    const isCreator = Number(member.id) === Number(group.creator_id);
                    const isInheritedOnly = !!member.membership_source?.inherited_only;
                    const isAlsoInherited = !!member.membership_source?.inherited;
                    const inheritedParents = member.membership_source?.inherited_from || [];
                    const inheritedParentNames = inheritedParents
                        .map((parent) => parent.name)
                        .join(', ');
                    const actionsLabel = sprintf(
                        /* translators: %s: the name of the member whose actions the menu holds. */
                        __('Actions for %s', 'iarf-network'),
                        member.name,
                    );
                    const current = member.is_admin ? 'admin' : member.is_mod ? 'mod' : 'member';
                    const labels = roleLabels();
                    const roleActions: MenuItem[] = ROLES.filter((role) => role !== current).map(
                        (role) => ({
                            key: role,
                            label: labels[role],
                            onSelect: () => void changeRole(member, role),
                        }),
                    );
                    const removal: MenuItem = {
                        key: 'remove',
                        label: isAlsoInherited
                            ? __('Remove Direct', 'iarf-network')
                            : __('Remove', 'iarf-network'),
                        tone: 'danger',
                        onSelect: () => void removeMember(member),
                    };
                    const actions = isInheritedOnly ? roleActions : [...roleActions, removal];

                    return (
                        <div
                            key={member.id}
                            className="group/card bg-white border border-border rounded-base hover:shadow-xl transition-all duration-300 relative overflow-hidden flex flex-col h-full"
                        >
                            {/* Admin Controls */}
                            {isGroupAdmin && !isMe && !isCreator && (
                                <div className="absolute top-2 right-2 z-20">
                                    <Menu
                                        label={actionsLabel}
                                        items={actions}
                                        trigger={(props) => (
                                            <button
                                                {...props}
                                                type="button"
                                                aria-label={actionsLabel}
                                                className="flex h-11 w-11 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-600 shadow-sm transition-colors hover:text-primary"
                                            >
                                                <Icon name="ellipsis-vertical" />
                                            </button>
                                        )}
                                    />
                                </div>
                            )}

                            <Link
                                to={`${ROOT}/members/${member.slug || member.mention_name}`}
                                className="p-6 flex flex-col items-center flex-grow"
                            >
                                <div className="mb-4 relative transform group-hover/card:scale-105 transition-transform duration-300">
                                    <Avatar
                                        userId={member.id}
                                        url={member.avatar_urls?.thumb || member.avatar_urls?.full}
                                        srcSet={
                                            member.avatar_urls?.thumb && member.avatar_urls?.full
                                                ? `${member.avatar_urls.thumb} 1x, ${member.avatar_urls.full} 2x`
                                                : undefined
                                        }
                                        alt={member.name}
                                        size="2xl"
                                        imageClassName="border-4 border-white shadow-md bg-gray-50"
                                    />
                                    {member.is_admin && (
                                        <div
                                            className="absolute -bottom-1 -right-1 bg-yellow-400 text-yellow-900 w-8 h-8 flex items-center justify-center rounded-full border-2 border-white shadow-sm text-xs font-bold z-30"
                                            title={__('Admin', 'iarf-network')}
                                        >
                                            <Icon name="star" />
                                        </div>
                                    )}
                                    {member.is_mod && !member.is_admin && (
                                        <div
                                            className="absolute -bottom-1 -right-1 bg-blue-400 text-white w-8 h-8 flex items-center justify-center rounded-full border-2 border-white shadow-sm text-xs font-bold z-30"
                                            title={__('Moderator', 'iarf-network')}
                                        >
                                            <Icon name="shield" />
                                        </div>
                                    )}
                                </div>

                                <h3 className="font-heading font-bold text-lg text-primary group-hover/card:text-primary-dark transition-colors mb-1 text-center leading-tight">
                                    {member.name}
                                </h3>

                                {group.is_subgroup &&
                                    (isInheritedOnly ? (
                                        <span
                                            className="mb-3 inline-flex items-center gap-1 text-xs font-medium text-gray-500"
                                            title={
                                                inheritedParentNames
                                                    ? sprintf(
                                                          /* translators: %s: names of the parent groups, separated by commas. */
                                                          __('Inherited from %s', 'iarf-network'),
                                                          inheritedParentNames,
                                                      )
                                                    : __(
                                                          'Inherited from parent group',
                                                          'iarf-network',
                                                      )
                                            }
                                        >
                                            <Icon
                                                name="sitemap"
                                                className="text-[9px] text-gray-300"
                                            />{' '}
                                            {inheritedParentNames
                                                ? sprintf(
                                                      /* translators: %s: names of the parent groups, separated by commas. */
                                                      __('Inherited from %s', 'iarf-network'),
                                                      inheritedParentNames,
                                                  )
                                                : __('Inherited', 'iarf-network')}
                                        </span>
                                    ) : (
                                        <span className="mb-3 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-gray-50 text-gray-600 border border-gray-200 text-[11px] font-bold uppercase tracking-wide">
                                            <Icon name="user-check" />{' '}
                                            {__('Direct member', 'iarf-network')}
                                        </span>
                                    ))}

                                <div className="flex flex-col gap-1.5 items-start w-full mb-4 px-2">
                                    {details.map((d) => (
                                        <span
                                            key={`${d.icon}:${d.label}`}
                                            className="flex items-start text-left gap-2 text-xs text-gray-500 font-medium leading-snug"
                                        >
                                            <Icon
                                                name={d.icon}
                                                className="text-primary/80 mt-0.5 flex-shrink-0"
                                            />{' '}
                                            <SafeHtml html={d.label} policy="inline" />
                                        </span>
                                    ))}
                                </div>

                                {truncatedBio && (
                                    <p className="text-sm text-gray-500 text-center line-clamp-3 mt-1 px-4 italic opacity-80">
                                        "{truncatedBio}"
                                    </p>
                                )}
                            </Link>

                            <div className="p-4 bg-gray-50/50 border-t border-border mt-auto flex items-center justify-center gap-3">
                                <Link
                                    to={`${ROOT}/members/${member.slug || member.mention_name}`}
                                    className="text-xs font-bold text-gray-500 hover:text-primary uppercase tracking-wide transition-colors"
                                >
                                    {__('View Profile', 'iarf-network')}
                                </Link>
                                {!isMe && (
                                    <Link
                                        to={`${ROOT}/messages?new_to=${member.id}`}
                                        className="px-5 py-2 text-xs font-bold text-white bg-primary hover:opacity-90 rounded-full transition-all shadow-sm hover:shadow flex items-center gap-2"
                                    >
                                        <Icon name="envelope" /> {__('Message', 'iarf-network')}
                                    </Link>
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>
            {hasNextPage && (
                <div className="mt-8 text-center">
                    <button
                        onClick={() => fetchNextPage()}
                        disabled={isFetchingNextPage}
                        className="bg-primary text-white px-6 py-2 rounded hover:opacity-90"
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
