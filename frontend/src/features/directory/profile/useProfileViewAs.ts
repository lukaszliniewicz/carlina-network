import { useQuery } from '@tanstack/react-query';
import { useLocation, useSearchParams } from 'react-router';
import { getMember, type MemberProfile, type ProfileViewer } from '@/api';

/** Friendships can be switched off for the whole site; the levels offered for a field say so. */
const hasFriendships = (member: MemberProfile) =>
    (member.xprofile_groups ?? []).some((group) =>
        group.fields.some((field) => field.visibility?.choices.includes('friends')),
    );

/**
 * Lets members see their own page as somebody else gets it. The other view is asked
 * from the server and never worked out here, so it cannot promise more than it keeps.
 */
export function useProfileViewAs(slug: string, member: MemberProfile | undefined, own: boolean) {
    const [params, setParams] = useSearchParams();
    const onProfile = useLocation().pathname.replace(/\/+$/, '').endsWith(`/members/${slug}`);
    const available = own && onProfile && params.get('edit') !== '1';
    const asked = params.get('view_as');
    const viewer: ProfileViewer | null =
        available && (asked === 'member' || asked === 'friend') ? asked : null;

    const other = useQuery({
        queryKey: ['member', slug, 'view-as', viewer],
        queryFn: () => getMember(slug, viewer ?? undefined),
        enabled: viewer !== null,
        retry: false,
        staleTime: 0,
        gcTime: 0,
    });

    return {
        available,
        viewer,
        shown: viewer ? other.data : member,
        failed: viewer !== null && other.isError,
        withFriends: member ? hasFriendships(member) : false,
        view: (next: ProfileViewer | null) =>
            setParams(
                (previous) => {
                    const changed = new URLSearchParams(previous);
                    if (next) changed.set('view_as', next);
                    else changed.delete('view_as');
                    return changed;
                },
                { replace: true, preventScrollReset: true },
            ),
    };
}
