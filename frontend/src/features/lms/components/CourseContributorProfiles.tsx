import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router';
import type { CourseContributor } from '@/types';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import SafeHtml from '@/shared/components/SafeHtml';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { networkName } from '@/shared/utils/networkIdentity';
import { contributorTabLabel, publicRoleLabel } from '../utils/contributorLabels';
import { nameInitials } from '@/shared/utils/nameInitials';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

const normalizedPhotoUrl = (url = '') => url.replace(/&#0?38;/g, '&');

const ContributorAvatar = ({
    contributor,
    compact,
    editorial = false,
}: {
    contributor: CourseContributor;
    compact: boolean;
    editorial?: boolean;
}) => {
    const [failed, setFailed] = useState(false);
    const photoUrl = normalizedPhotoUrl(contributor.photo_url || '');
    const sizeClasses = editorial ? 'course-person-portrait' : compact ? 'h-14 w-14' : 'h-20 w-20';

    // Without a photo, the person's initials on a tint of the site's colour (lessons plan,
    // P1b), not a grey silhouette.
    if (!photoUrl || failed) {
        const initials = nameInitials(contributor.name || '');
        return (
            <div
                className={`${sizeClasses} course-person-initials flex shrink-0 items-center justify-center ${editorial ? 'is-portrait' : `rounded-full ${compact ? 'text-lg' : 'text-2xl'}`}`}
                aria-hidden="true"
            >
                {initials || <Icon name="user" />}
            </div>
        );
    }

    return (
        <img
            src={photoUrl}
            alt={sprintf(
                /* translators: %s: the contributor's name. */
                __('%s portrait', 'iarf-network'),
                contributor.name,
            )}
            className={`${sizeClasses} block shrink-0 object-cover ${editorial ? '' : 'rounded-full border border-gray-200'}`}
            loading="lazy"
            onError={() => setFailed(true)}
        />
    );
};

const ContributorBio = ({
    contributor,
    compact,
}: {
    contributor: CourseContributor;
    compact: boolean;
}) => {
    const bioRef = useRef<HTMLDivElement>(null);
    const [expanded, setExpanded] = useState(false);
    const [hasOverflow, setHasOverflow] = useState(false);
    const bioId = `course-contributor-bio-${contributor.library_author_id}-${contributor.role}`;

    useEffect(() => {
        const element = bioRef.current;
        if (!element || expanded) return;

        const checkOverflow = () => setHasOverflow(element.scrollHeight > element.clientHeight + 1);
        const frame = window.requestAnimationFrame(checkOverflow);
        const observer =
            typeof ResizeObserver !== 'undefined' ? new ResizeObserver(checkOverflow) : null;
        observer?.observe(element);
        window.addEventListener('resize', checkOverflow);

        return () => {
            window.cancelAnimationFrame(frame);
            observer?.disconnect();
            window.removeEventListener('resize', checkOverflow);
        };
    }, [contributor.bio, compact, expanded]);

    return (
        <div className={compact ? 'mt-4' : 'mt-5'}>
            <SafeHtml
                as="div"
                ref={bioRef}
                id={bioId}
                className={`course-contributor-bio prose max-w-none ${expanded ? '' : compact ? 'line-clamp-3' : 'line-clamp-5'}`}
                html={contributor.bio || ''}
            />
            {(hasOverflow || expanded) && (
                <button
                    type="button"
                    className="mt-2 inline-flex items-center gap-1 text-xs font-bold text-primary hover:underline"
                    aria-expanded={expanded}
                    aria-controls={bioId}
                    onClick={() => setExpanded((value) => !value)}
                >
                    {expanded ? __('Show less', 'iarf-network') : __('Read more', 'iarf-network')}
                    <Icon name={expanded ? 'chevron-up' : 'chevron-down'} />
                </button>
            )}
        </div>
    );
};

interface CourseContributorProfilesProps {
    contributors?: CourseContributor[];
    compact?: boolean;
    sidebar?: boolean;
    showContact?: boolean;
    isLoggedIn?: boolean;
    title?: string;
    headingAs?: 'h2' | 'h3';
    /** A section of a session's column: its small heading style at `headingAs`. */
    sessionSection?: boolean;
    description?: string;
}

export default function CourseContributorProfiles({
    contributors = [],
    compact = false,
    sidebar = false,
    showContact = false,
    isLoggedIn = false,
    title,
    headingAs = 'h2',
    sessionSection = headingAs === 'h3',
    description,
}: CourseContributorProfilesProps) {
    if (contributors.length === 0) return null;

    const currentUserId = Number(settings.user_id || 0);
    const heading = title || contributorTabLabel(contributors);
    // In a session's column, when everyone has one role the heading already names it ("Instructor"):
    // the cards do not say it again (P11).
    const roleLine =
        !sessionSection ||
        new Set(contributors.map((contributor) => contributor.role)).size > 1 ||
        heading !== contributorTabLabel(contributors);

    return (
        <section
            aria-labelledby="course-contributors-heading"
            className={`course-contributors--editorial ${compact ? 'course-contributors--compact' : ''} ${sidebar ? 'course-contributors--sidebar' : ''}`}
        >
            <div className={`${sessionSection ? '' : compact ? 'mb-4' : 'mb-8'} text-gray-900`}>
                <Heading
                    as={headingAs}
                    size={sessionSection ? 'subsection' : compact ? 'card' : 'page'}
                    weight={sessionSection ? 'default' : 'bold'}
                    id="course-contributors-heading"
                    className={`flex items-center gap-2 ${sessionSection ? 'course-session-section-heading' : ''}`}
                >
                    {heading}
                </Heading>
                {description && (
                    <p className="mt-2 max-w-3xl text-sm leading-relaxed text-gray-600">
                        {description}
                    </p>
                )}
            </div>

            <div className="course-people">
                {contributors.map((contributor) => {
                    const canMessage =
                        showContact &&
                        isLoggedIn &&
                        Number(contributor.network_user_id || 0) > 0 &&
                        Number(contributor.network_user_id) !== currentUserId;
                    const preferredProfileUrl =
                        contributor.network_profile_url || contributor.profile_url || '';
                    const shouldLinkName = Boolean(preferredProfileUrl) && (sidebar || compact);
                    const contributorName = shouldLinkName ? (
                        <a
                            href={preferredProfileUrl}
                            className="text-inherit no-underline hover:text-primary hover:underline"
                        >
                            {contributor.name}
                        </a>
                    ) : (
                        contributor.name
                    );

                    return (
                        <article
                            key={`${contributor.library_author_id}-${contributor.role}`}
                            className={`course-contributor-profile ${sidebar ? '' : 'course-person-row'}`}
                        >
                            {!sidebar ? (
                                <>
                                    <ContributorAvatar
                                        contributor={contributor}
                                        compact={compact}
                                        editorial
                                    />
                                    <div className="course-person-body">
                                        {roleLine && (
                                            <p className="course-person-role">
                                                {publicRoleLabel(contributor.role)}
                                            </p>
                                        )}
                                        <Heading
                                            as={headingAs === 'h3' ? 'h4' : 'h3'}
                                            size={sessionSection ? 'card' : 'subsection'}
                                            weight="bold"
                                            className="course-person-name"
                                        >
                                            {contributorName}
                                        </Heading>
                                        {contributor.bio && (
                                            <ContributorBio
                                                key={`${contributor.library_author_id}-${contributor.role}-${compact}-${contributor.bio}`}
                                                contributor={contributor}
                                                compact={compact}
                                            />
                                        )}
                                        {(contributor.profile_url || canMessage) && (
                                            <div className="course-person-links">
                                                {contributor.profile_url && (
                                                    <a href={contributor.profile_url}>
                                                        <Icon name="book-open" />{' '}
                                                        {__('Library profile', 'iarf-network')}
                                                    </a>
                                                )}
                                                {canMessage && (
                                                    <Link
                                                        to={`${ROOT}/messages?new_to=${Number(contributor.network_user_id)}`}
                                                        aria-label={sprintf(
                                                            /* translators: 1: the member's name, 2: name of the network. */
                                                            __(
                                                                'Message %1$s on the %2$s',
                                                                'iarf-network',
                                                            ),
                                                            contributor.name,
                                                            networkName(),
                                                        )}
                                                    >
                                                        <Icon name="comment-dots" />{' '}
                                                        {_x(
                                                            'Message',
                                                            'message action',
                                                            'iarf-network',
                                                        )}
                                                    </Link>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                </>
                            ) : (
                                <div className="flex items-center gap-4 text-gray-900">
                                    <ContributorAvatar
                                        contributor={contributor}
                                        compact={compact}
                                    />
                                    <div className="min-w-0 flex-1 space-y-0.5">
                                        {roleLine && (
                                            <div className="text-[11px] font-bold uppercase tracking-wider text-primary">
                                                {publicRoleLabel(contributor.role)}
                                            </div>
                                        )}
                                        <Heading
                                            as={headingAs === 'h3' ? 'h4' : 'h3'}
                                            size="body"
                                            weight="bold"
                                        >
                                            {contributorName}
                                        </Heading>
                                    </div>
                                </div>
                            )}
                            {contributor.bio && sidebar && (
                                <ContributorBio
                                    key={`${contributor.library_author_id}-${contributor.role}-${compact}-${contributor.bio}`}
                                    contributor={contributor}
                                    compact={compact}
                                />
                            )}
                        </article>
                    );
                })}
            </div>
        </section>
    );
}
