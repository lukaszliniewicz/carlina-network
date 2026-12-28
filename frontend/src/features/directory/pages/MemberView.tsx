import { useQuery } from '@tanstack/react-query';
import type { MouseEvent } from 'react';
import { Outlet, useLocation, useNavigate, useParams, useSearchParams } from 'react-router';
import { getGroupInvites, getMember } from '@/api';
import ResponsiveNavigationMenu, {
    type ResponsiveNavigationItem,
} from '@/shared/components/ResponsiveNavigationMenu';
import { RouteLoading } from '@/shared/components/RouteLoading';
import { isMemberSection } from '@/shared/components/routeLoadingContract';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { shouldUseDocumentNavigation } from '@/shared/navigation/networkNavPolicy';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { useFriendRequests } from '../friends/friendships';
import ProfileActions from '../profile/ProfileActions';
import ProfileHeader from '../profile/ProfileHeader';
import ProfileRow from '../profile/ProfileRow';
import ProfileViewAs from '../profile/ProfileViewAs';
import { useProfileViewAs } from '../profile/useProfileViewAs';
import TabCount from '../profile/TabCount';
import { activeMemberTab, memberTabs } from '../profile/memberTabs';
import '../profile/profileCover.css';
import '../profile/profilePage.css';
import { usePageTitle } from '@/shared/navigation/usePageTitle';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

export default function MemberView() {
    const { slug } = useParams();
    const navigate = useNavigate();
    const location = useLocation();
    const [searchParams, setSearchParams] = useSearchParams();

    const {
        data: loaded,
        isLoading,
        isError,
    } = useQuery({
        queryKey: ['member', slug],
        queryFn: () => {
            if (!slug) throw new Error('A member slug is required.');
            return getMember(slug);
        },
        enabled: Boolean(slug),
        retry: 1,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });

    const isOwnPage = loaded ? String(loaded.id) === String(settings.user_id) : false;
    const viewAs = useProfileViewAs(slug || '', loaded, isOwnPage);
    const member = viewAs.shown;
    // Looking through somebody else's eyes, the owner has none of their own rights.
    const isOwnProfile = isOwnPage && !viewAs.viewer;
    const isSiteAdmin = Boolean(settings.is_site_admin) && !viewAs.viewer;
    const canEditProfile = isOwnProfile || isSiteAdmin;
    const isEditing = searchParams.get('edit') === '1';
    const isSection = isMemberSection(location.pathname) && !viewAs.viewer;

    const { data: groupInvites = [] } = useQuery({
        queryKey: ['group-invites'],
        queryFn: () => getGroupInvites(),
        enabled: isOwnProfile,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: friendRequests = [] } = useFriendRequests(isOwnProfile);

    const tabs = memberTabs({
        memberRoot: `${ROOT}/members/${slug || ''}`,
        isOwnProfile,
        groupsBadge:
            isOwnProfile && groupInvites.length > 0 ? (
                <TabCount
                    count={groupInvites.length}
                    label={sprintf(
                        /* translators: %d: how many group invitations wait for an answer. */
                        _n('%d invitation', '%d invitations', groupInvites.length, 'iarf-network'),
                        groupInvites.length,
                    )}
                />
            ) : undefined,
        friendsBadge:
            isOwnProfile && friendRequests.length > 0 ? (
                <TabCount
                    count={friendRequests.length}
                    label={sprintf(
                        /* translators: %d: how many friend requests wait for an answer. */
                        _n('%d request', '%d requests', friendRequests.length, 'iarf-network'),
                        friendRequests.length,
                    )}
                />
            ) : undefined,
    });
    const activeTab = activeMemberTab(tabs, location.pathname);
    usePageTitle(
        member && activeTab !== 'profile' && tabs.find((tab) => tab.id === activeTab)?.label,
        member?.name,
    );

    if (isLoading)
        return (
            <RouteLoading
                label={__('Loading profile...', 'iarf-network')}
                variant="profile"
                suppressRecent={false}
            />
        );
    if (isError || !loaded)
        return (
            <div className="p-8 text-center text-red-500">
                {__('Could not load member profile.', 'iarf-network')}
            </div>
        );

    if (!member) return <ProfileViewAs {...viewAs} />;

    const openTab = (event: MouseEvent<HTMLAnchorElement>, item: ResponsiveNavigationItem) => {
        if (!item.href || shouldUseDocumentNavigation(item.href, location.pathname)) return;
        event.preventDefault();
        navigate(item.href);
    };

    const setIsEditing = (editing: boolean) => {
        setSearchParams(
            (previous) => {
                const next = new URLSearchParams(previous);
                if (editing) next.set('edit', '1');
                else next.delete('edit');
                return next;
            },
            { replace: true },
        );
    };

    return (
        <div className="profile-page">
            {isSection ? (
                <ProfileRow member={member} href={`${ROOT}/members/${member.slug || slug}`} />
            ) : (
                <ProfileHeader
                    member={member}
                    canChangeCover={isOwnProfile}
                    canResetCover={isSiteAdmin}
                    canChangePhoto={canEditProfile}
                    actions={
                        !viewAs.viewer && (
                            <ProfileActions
                                member={member}
                                isOwnProfile={isOwnProfile}
                                canEditProfile={canEditProfile && !isEditing}
                                onPreview={
                                    viewAs.available ? () => viewAs.view('member') : undefined
                                }
                            />
                        )
                    }
                />
            )}
            {viewAs.viewer ? (
                <ProfileViewAs {...viewAs} />
            ) : (
                <div className="profile-tabs">
                    <div className="profile-column">
                        <ResponsiveNavigationMenu
                            items={tabs}
                            activeId={activeTab}
                            ariaLabel={__('Profile sections', 'iarf-network')}
                            moreLabel={__('More', 'iarf-network')}
                            routeKey={location.pathname}
                            onNavigate={openTab}
                        />
                    </div>
                </div>
            )}
            <div className="profile-column profile-body">
                <Outlet
                    context={{
                        member,
                        isOwnProfile,
                        isSiteAdmin,
                        canEditProfile,
                        isEditing,
                        setIsEditing,
                    }}
                />
            </div>
        </div>
    );
}
