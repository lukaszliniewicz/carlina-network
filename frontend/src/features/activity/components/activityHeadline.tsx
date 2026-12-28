import type { ReactNode } from 'react';
import { Link } from 'react-router';
import SafeHtml from '@/shared/components/SafeHtml';
import { interpolate } from '@/shared/i18n/interpolate';
import { __ } from '@/shared/i18n/wordpress';
import type { Activity } from '@/types';
import { activityHeadlineMessage } from './activityHeadlineMessage';
import { rewriteLinks } from './activityUtils';

const linkClass = 'hover:text-primary hover:underline';

const memberLink = (root: string, name: string, nicename?: string) =>
    nicename ? (
        <Link to={`${root}/members/${encodeURIComponent(nicename)}`} className={linkClass}>
            {name}
        </Link>
    ) : (
        <span>{name}</span>
    );

/** The member who acted, linked to their profile when the payload names them. */
export function activityActor(item: Activity, root: string): ReactNode {
    const name = item.user_name || item.name || item.author_name || __('A member', 'iarf-network');
    return memberLink(root, name, item.user_nicename);
}

const serverHeadlineHtml = (item: Activity): string => {
    if (item.title && typeof item.title === 'object') return item.title.rendered || '';
    if (typeof item.title === 'string') return item.title;
    return item.action || '';
};

/**
 * The headline above an activity in the reader's language. Network's own types are built from
 * structured fields; anything else keeps the server's headline, and an empty one names the actor.
 */
export function activityHeadline(item: Activity, showGroupInfo: boolean, root: string): ReactNode {
    const message = activityHeadlineMessage(item, showGroupInfo);
    if (message === null) {
        const html = serverHeadlineHtml(item);
        return html ? (
            <SafeHtml html={rewriteLinks(html)} policy="inline" />
        ) : (
            activityActor(item, root)
        );
    }

    const shared = Array.isArray(item.shared_activity)
        ? item.shared_activity[0]
        : item.shared_activity;
    return interpolate(message, {
        actor: <>{activityActor(item, root)}</>,
        group: (
            <Link to={`${root}/groups/${item.group_slug || ''}`} className={linkClass}>
                {item.group_name}
            </Link>
        ),
        author: memberLink(
            root,
            shared?.user_name || __('A member', 'iarf-network'),
            shared?.user_nicename,
        ),
    });
}
