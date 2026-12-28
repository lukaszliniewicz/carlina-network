import type { ReactNode } from 'react';
import type { MemberProfile, XProfileField } from '@/api';
import { XProfileFieldDisplay } from '@/features/directory/components/XProfileRenderer';
import ProfileAppAvailability from '@/features/directory/components/ProfileAppAvailability';
import { getSelectedProfileApps } from '@/features/directory/components/profileContactApps';
import Button from '@/shared/components/ui/Button';
import { languageName } from '@/shared/i18n/languageNames';
import { __ } from '@/shared/i18n/wordpress';
import LinkIcon from './LinkIcon';
import { isLinkRole } from './linkServices';
import {
    answerAddress,
    answerHtml,
    answerText,
    fieldWithRole,
    isAnswered,
    profileFields,
} from './memberFields';
import { HEADER_ROLES } from './memberSummary';
import RecommendedBooks from './books/RecommendedBooks';
import './profileAbout.css';

const SIDE_ROLES = ['bio', 'profile_email', 'phone', 'apps', 'languages'];

interface ProfileAboutProps {
    member: MemberProfile;
    isOwnProfile: boolean;
    isSiteAdmin: boolean;
    onEdit: () => void;
}

function Detail({ term, note, children }: { term: string; note?: string; children: ReactNode }) {
    return (
        <div>
            <dt>{term}</dt>
            <dd>{children}</dd>
            {note && <dd className="profile-about__note">{note}</dd>}
        </div>
    );
}

function Contact({ member, privileged }: { member: MemberProfile; privileged: boolean }) {
    const shared = member.profile_email || answerText(fieldWithRole(member, 'profile_email'));
    const account = privileged ? member.account_email || member.email : undefined;
    const phone = answerText(fieldWithRole(member, 'phone'));
    const appsField = fieldWithRole(member, 'apps');
    const apps = appsField ? getSelectedProfileApps(appsField) : [];

    return (
        <section>
            <h2>{__('Contact', 'iarf-network')}</h2>
            <dl>
                {shared && (
                    <Detail term={__('Email', 'iarf-network')}>
                        <a href={`mailto:${shared}`}>{shared}</a>
                    </Detail>
                )}
                {!shared && account && (
                    <Detail
                        term={__('Sign-in email', 'iarf-network')}
                        note={__('Other members cannot see this address.', 'iarf-network')}
                    >
                        <a href={`mailto:${account}`}>{account}</a>
                    </Detail>
                )}
                {phone && (
                    <Detail term={__('Phone', 'iarf-network')}>
                        <a href={`tel:${phone.replace(/[^\d+]/g, '')}`}>{phone}</a>
                    </Detail>
                )}
                {apps.length > 0 && (
                    <Detail term={__('Also on', 'iarf-network')}>
                        <ProfileAppAvailability apps={apps} />
                    </Detail>
                )}
                <Detail term={__('Username', 'iarf-network')}>@{member.slug}</Detail>
            </dl>
        </section>
    );
}

function Links({ fields }: { fields: XProfileField[] }) {
    const links = fields.flatMap((field) => {
        const address = answerAddress(field);
        return address ? [{ field, address }] : [];
    });
    if (links.length === 0) return null;

    return (
        <section>
            <h2>{__('Links', 'iarf-network')}</h2>
            <ul>
                {links.map(({ field, address }) => (
                    <li key={field.id}>
                        <LinkIcon role={field.semantic_role!} />
                        <a href={address.href} target="_blank" rel="nofollow ugc noopener">
                            {field.semantic_role === 'link.website'
                                ? address.host.replace(/^www\./, '')
                                : field.name}
                        </a>
                    </li>
                ))}
            </ul>
        </section>
    );
}

export default function ProfileAbout({
    member,
    isOwnProfile,
    isSiteAdmin,
    onEdit,
}: ProfileAboutProps) {
    const fields = profileFields(member).filter(isAnswered);
    const bio = fields.find((field) => field.semantic_role === 'bio');
    const links = fields.filter((field) => isLinkRole(field.semantic_role));
    const languages = answerText(fields.find((field) => field.semantic_role === 'languages'));
    const placed = new Set([...HEADER_ROLES, ...SIDE_ROLES]);
    const otherGroups = (member.xprofile_groups ?? [])
        .map((group) => ({
            ...group,
            fields: group.fields.filter(
                (field) =>
                    isAnswered(field) &&
                    !links.includes(field) &&
                    !placed.has(field.semantic_role ?? ''),
            ),
        }))
        .filter((group) => group.fields.length > 0);
    const nothingWritten = !bio || answerHtml(bio).trim() === '';
    const books = member.recommended_books;
    const hasMain =
        !nothingWritten || isOwnProfile || otherGroups.length > 0 || Boolean(books?.items.length);

    return (
        <div className={`profile-about ${hasMain ? '' : 'profile-about--details'}`}>
            {hasMain && (
                <div className="profile-about__main">
                    {!nothingWritten && (
                        <section>
                            <h2>{__('About', 'iarf-network')}</h2>
                            <div className="profile-about__bio">
                                <XProfileFieldDisplay field={bio} />
                            </div>
                        </section>
                    )}
                    {nothingWritten && isOwnProfile && (
                        <div className="profile-about__nudge">
                            <p>
                                {__(
                                    'Your profile says little about you yet. A few lines, and a photo, help other members recognise you.',
                                    'iarf-network',
                                )}
                            </p>
                            <Button onClick={onEdit}>
                                {__('Write about yourself', 'iarf-network')}
                            </Button>
                        </div>
                    )}
                    {otherGroups.map((group) => (
                        <section key={group.id}>
                            <h2>{group.name}</h2>
                            <dl>
                                {group.fields.map((field) => (
                                    <Detail key={field.id} term={field.name}>
                                        <XProfileFieldDisplay field={field} />
                                    </Detail>
                                ))}
                            </dl>
                        </section>
                    ))}
                    {books && (
                        <RecommendedBooks
                            member={member}
                            recommended={books}
                            isOwnProfile={isOwnProfile}
                        />
                    )}
                </div>
            )}
            <div className="profile-about__side">
                <Contact member={member} privileged={isOwnProfile || isSiteAdmin} />
                <Links fields={links} />
                {languages && (
                    <section>
                        <h2>{__('Languages', 'iarf-network')}</h2>
                        <p>
                            {languages
                                .split(', ')
                                .map((language) => languageName(language))
                                .join(', ')}
                        </p>
                    </section>
                )}
            </div>
        </div>
    );
}
