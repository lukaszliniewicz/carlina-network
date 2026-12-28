import { Link } from 'react-router';
import type { MemberProfile } from '@/api';
import Avatar from '@/shared/components/Avatar';

/** Whose section this is, in one row. The full header stands above the profile and activity. */
export default function ProfileRow({ member, href }: { member: MemberProfile; href: string }) {
    return (
        <header className="profile-header profile-column profile-row">
            <Avatar url={member.avatar} alt={member.name} userId={member.id} size="sm" />
            <h1>
                <Link to={href}>{member.name}</Link>
            </h1>
        </header>
    );
}
