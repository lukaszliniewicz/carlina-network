import type { ReactNode } from 'react';
import type { MemberProfile } from '@/api';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import ProfileCover from './ProfileCover';
import ProfilePhoto from './ProfilePhoto';
import { summariseMember, type MemberPlace } from './memberSummary';

function Place({ place }: { place: MemberPlace }) {
    return (
        <li>
            <Icon name={place.kind === 'chapter' ? 'users' : 'building'} />
            {place.href ? (
                <SafeHtml
                    as="a"
                    href={place.href}
                    target="_blank"
                    rel="noopener noreferrer"
                    html={place.html}
                    policy="inline"
                />
            ) : (
                <SafeHtml html={place.html} policy="inline" />
            )}
        </li>
    );
}

interface ProfileHeaderProps {
    member: MemberProfile;
    canChangeCover?: boolean;
    canResetCover?: boolean;
    canChangePhoto?: boolean;
    actions?: ReactNode;
}

export default function ProfileHeader({
    member,
    canChangeCover = false,
    canResetCover = false,
    canChangePhoto = false,
    actions,
}: ProfileHeaderProps) {
    const { role, pronouns, country, badges, places } = summariseMember(member);

    return (
        <header className="profile-header">
            {/* The keys keep an open dialog or a running upload with the person it was begun for. */}
            <ProfileCover
                key={`cover-${member.id}`}
                member={member}
                canChange={canChangeCover}
                canReset={canResetCover}
            />
            <div className="profile-column profile-identity">
                <ProfilePhoto
                    key={`photo-${member.id}`}
                    member={member}
                    canChange={canChangePhoto}
                />
                <div className="profile-identity__text">
                    <div className="profile-identity__name">
                        <h1 className="iarf-identity-header-title">{member.name}</h1>
                        {pronouns && <span className="profile-pronouns">{pronouns}</span>}
                        {member.member_types_display?.map((type) => (
                            <span key={type} className="profile-badge">
                                {type}
                            </span>
                        ))}
                    </div>
                    {role && <p className="profile-role">{role}</p>}
                    {(country || badges.length > 0 || places.length > 0) && (
                        <ul className="profile-facts">
                            {country && (
                                <li>
                                    <Icon name="location-dot" />
                                    {country}
                                </li>
                            )}
                            {badges.map((badge) => (
                                <li key={badge.id}>
                                    <Icon name={badge.icon} />
                                    {badge.label}
                                </li>
                            ))}
                            {places.map((place) => (
                                <Place key={place.kind} place={place} />
                            ))}
                        </ul>
                    )}
                </div>
                {actions}
            </div>
        </header>
    );
}
