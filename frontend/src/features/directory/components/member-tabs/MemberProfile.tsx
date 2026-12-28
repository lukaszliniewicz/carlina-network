import { lazy, Suspense, useEffect } from 'react';
import { useOutletContext } from 'react-router';
import { __ } from '@/shared/i18n/wordpress';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import ProfileAbout from '../../profile/ProfileAbout';
import type { MemberOutletContext } from './memberModels';

const MemberEditProfile = lazy(() =>
    loadChunkWithRecovery(async () => {
        const editor = await import('./MemberEditProfile');
        return { default: editor.MemberEditProfile };
    }),
);

/** The profile tab: what the member says about themselves, or the form that changes it. */
export function MemberProfile() {
    const { member, isEditing, setIsEditing, canEditProfile, isOwnProfile, isSiteAdmin } =
        useOutletContext<MemberOutletContext>();

    useEffect(() => {
        if (isEditing && !canEditProfile) setIsEditing(false);
    }, [isEditing, canEditProfile, setIsEditing]);

    if (!isEditing || !canEditProfile)
        return (
            <ProfileAbout
                member={member}
                isOwnProfile={isOwnProfile}
                isSiteAdmin={isSiteAdmin}
                onEdit={() => setIsEditing(true)}
            />
        );

    return (
        <Suspense
            fallback={
                <div className="py-8 text-center">
                    <p role="status">{__('Loading profile editor…', 'iarf-network')}</p>
                    <button
                        type="button"
                        onClick={() => setIsEditing(false)}
                        className="mt-4 text-primary underline"
                    >
                        {__('Cancel', 'iarf-network')}
                    </button>
                </div>
            }
        >
            <MemberEditProfile
                key={member.id}
                member={member}
                isOwnProfile={isOwnProfile}
                onCancel={() => setIsEditing(false)}
            />
        </Suspense>
    );
}
