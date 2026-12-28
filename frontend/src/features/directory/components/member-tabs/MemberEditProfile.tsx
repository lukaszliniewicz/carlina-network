import type { MemberEditProfileProps } from './memberModels';
import ManagedMemberEditor from './ManagedMemberEditor';

export function MemberEditProfile({ member, isOwnProfile, onCancel }: MemberEditProfileProps) {
    return <ManagedMemberEditor member={member} isOwnProfile={isOwnProfile} onCancel={onCancel} />;
}
