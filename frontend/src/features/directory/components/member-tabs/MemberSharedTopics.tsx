import { useEffect, useRef } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link, useLocation, useOutletContext } from 'react-router';
import { getTopicInvitations } from '@/api';
import Icon from '@/shared/components/Icon';
import { interpolate } from '@/shared/i18n/interpolate';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { settings } from './memberModels';
import { htmlToPlainText } from '@/shared/utils/plainText';
import type { EmbeddedMemberSectionProps, MemberOutletContext } from './memberModels';

/** The sidebar's Shared Topics item lands here (groups/shared-topics redirects to it). */
export const SHARED_TOPICS_SECTION_ID = 'shared-topics';

export function MemberSharedTopics({ embedded = false }: EmbeddedMemberSectionProps) {
    const { isOwnProfile } = useOutletContext<MemberOutletContext>();
    const ROOT = settings.app_root || '/network';
    const location = useLocation();
    const targeted = embedded && location.hash === `#${SHARED_TOPICS_SECTION_ID}`;
    const sectionRef = useRef<HTMLElement>(null);

    const { data: invites, isLoading } = useQuery({
        queryKey: ['topic-invitations'],
        queryFn: () => getTopicInvitations(),
        enabled: isOwnProfile,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    // Arriving from the sidebar: bring the section into view once it has rendered.
    useEffect(() => {
        if (!targeted || isLoading) return;
        const section = sectionRef.current;
        if (!section) return;
        section.scrollIntoView({ block: 'start' });
        section.focus({ preventScroll: true });
    }, [targeted, isLoading]);

    if (!isOwnProfile) {
        return embedded ? null : (
            <div className="p-8 text-center text-muted">
                {__('You can only see your own shared topics.', 'iarf-network')}
            </div>
        );
    }

    if (isLoading) {
        if (embedded) return null;
        return (
            <div className="p-8 text-center text-muted">
                {__('Loading shared topics...', 'iarf-network')}
            </div>
        );
    }

    if (!invites || invites.length === 0) {
        if (embedded && targeted) {
            return (
                <section
                    ref={sectionRef}
                    id={SHARED_TOPICS_SECTION_ID}
                    tabIndex={-1}
                    aria-labelledby={`${SHARED_TOPICS_SECTION_ID}-title`}
                    className="mb-8 scroll-mt-28 rounded-xl border border-gray-100 bg-white p-6 shadow-sm outline-none"
                >
                    <h2
                        id={`${SHARED_TOPICS_SECTION_ID}-title`}
                        className="mb-2 text-2xl font-heading text-primary"
                    >
                        {__('Shared Topics', 'iarf-network')}
                    </h2>
                    <p className="text-gray-500">
                        {__('No shared discussions yet.', 'iarf-network')}
                    </p>
                </section>
            );
        }
        if (embedded) return null;
        return (
            <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                <Icon name="comments" className="text-4xl text-gray-300 mb-3" />
                <p className="text-gray-500 font-medium">
                    {__('No shared discussions yet.', 'iarf-network')}
                </p>
            </div>
        );
    }

    return (
        <section
            ref={sectionRef}
            id={embedded ? SHARED_TOPICS_SECTION_ID : undefined}
            tabIndex={embedded ? -1 : undefined}
            aria-labelledby={embedded ? `${SHARED_TOPICS_SECTION_ID}-title` : undefined}
            className={`bg-white p-6 rounded-xl border border-gray-100 shadow-sm outline-none ${embedded ? 'mb-8 scroll-mt-28' : ''}`}
        >
            <h2
                id={embedded ? `${SHARED_TOPICS_SECTION_ID}-title` : undefined}
                className="text-2xl font-heading text-primary mb-6"
            >
                {__('Shared Topics', 'iarf-network')}
            </h2>
            <div className="space-y-4">
                {invites.map((invite) => {
                    const topicUrl = `${ROOT}/groups/${invite.group_slug}?topic=${encodeURIComponent(invite.topic_title)}${invite.root_id ? `&root=${invite.root_id}` : ''}`;
                    return (
                        <div
                            key={invite.id}
                            className="p-4 rounded-lg flex flex-col sm:flex-row justify-between items-center gap-4 bg-background-alt border border-border"
                        >
                            <div className="flex items-center gap-4 flex-1 min-w-0">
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
                                        {invite.topic_title}
                                    </h4>
                                    <div className="text-sm text-gray-600 truncate">
                                        {interpolate(__('In <group/>', 'iarf-network'), {
                                            group: (
                                                <span className="font-medium">
                                                    {htmlToPlainText(invite.group_name)}
                                                </span>
                                            ),
                                        })}
                                    </div>
                                    <div className="text-xs text-muted mt-0.5 flex flex-wrap gap-2">
                                        <span>
                                            {sprintf(
                                                /* translators: %s: the name of the member who sent the invitation. */
                                                __('Invited by %s', 'iarf-network'),
                                                invite.inviter_name,
                                            )}
                                        </span>
                                        {invite.post_count > 0 && (
                                            <span>
                                                {sprintf(
                                                    /* translators: %d: the number of posts in the discussion. */
                                                    _n(
                                                        '%d post',
                                                        '%d posts',
                                                        invite.post_count,
                                                        'iarf-network',
                                                    ),
                                                    invite.post_count,
                                                )}
                                            </span>
                                        )}
                                        {invite.last_active && (
                                            <span>
                                                {sprintf(
                                                    /* translators: %s: the date the discussion last had activity. */
                                                    __('Active %s', 'iarf-network'),
                                                    new Date(invite.last_active).toLocaleDateString(
                                                        displayLocale(),
                                                    ),
                                                )}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            </div>

                            <Link
                                to={topicUrl}
                                className="bg-primary text-white px-5 py-2 rounded-base hover:opacity-90 font-bold shadow-sm text-xs"
                            >
                                {__('Open Discussion', 'iarf-network')}
                            </Link>
                        </div>
                    );
                })}
            </div>
        </section>
    );
}
