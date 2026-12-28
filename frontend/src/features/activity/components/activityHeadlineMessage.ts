import { __, _x, sprintf } from '../../../shared/i18n/wordpress.ts';
import { networkShortName } from '../../../shared/utils/networkIdentity.ts';
import type { Activity } from '../../../types/index.ts';

/**
 * The headline above an activity, as a translated sentence for interpolate().
 *
 * The server's headline is HTML built in the site's language, so Network's own types are built
 * here from structured fields. Tags: <actor/> is the member who acted, <group/> the group and
 * <author/> the author of a shared post. Types not listed return null and keep the server's
 * headline.
 */

/** A member's post, including the post types of plugins the site used before. */
const POST_TYPES = new Set([
    'activity_update',
    'activity_status',
    'activity_photo',
    'activity_video',
    'activity_file',
    'activity_quote',
    'activity_poll',
]);

/** Shown in a group's own feed, where "posted in the group" would repeat the page. */
export const ACTOR_ONLY = '<actor/>';

type SharedOriginal = { user_id?: number | string } | null | undefined;

const sharedOriginal = (item: Activity): SharedOriginal => {
    const shared = item.shared_activity;
    return Array.isArray(shared) ? shared[0] : shared;
};

const isCourseShare = (item: Activity) =>
    (item.iarf_activity_tags || []).some((tag) => /^course-\d+$/.test(String(tag).trim()));

/** Whether the headline should name the group the activity belongs to. */
export const headlineNamesGroup = (item: Activity, showGroupInfo: boolean): boolean =>
    showGroupInfo && item.component === 'groups' && !!item.group_name && !!item.group_slug;

export function activityHeadlineMessage(item: Activity, showGroupInfo: boolean): string | null {
    const inGroup = headlineNamesGroup(item, showGroupInfo);

    if (POST_TYPES.has(item.type)) {
        if (!showGroupInfo) return ACTOR_ONLY;
        if (inGroup) {
            /* translators: <actor/> is a member's name and <group/> a group's name. */
            return __('<actor/> posted in the group <group/>', 'iarf-network');
        }
        /* translators: <actor/> is a member's name. */
        return __('<actor/> posted', 'iarf-network');
    }

    switch (item.type) {
        case 'activity_comment':
            /* translators: <actor/> is a member's name. */
            return __('<actor/> posted a comment', 'iarf-network');

        case 'activity_share': {
            if (isCourseShare(item)) {
                /* translators: <actor/> is a member's name. */
                return __('<actor/> shared a post to a course', 'iarf-network');
            }
            const original = sharedOriginal(item);
            if (!original) {
                /* translators: <actor/> is a member's name. */
                return __('<actor/> shared a post', 'iarf-network');
            }
            const ownPost = Number(original.user_id) === Number(item.user_id);
            if (ownPost && inGroup) {
                /* translators: <actor/> is a member's name and <group/> a group's name. */
                return __('<actor/> shared their post in the group <group/>', 'iarf-network');
            }
            if (ownPost) {
                /* translators: <actor/> is a member's name. */
                return __('<actor/> shared their post', 'iarf-network');
            }
            if (inGroup) {
                /* translators: <actor/> and <author/> are members' names, <group/> a group's name. */
                return __(
                    '<actor/> shared a post by <author/> in the group <group/>',
                    'iarf-network',
                );
            }
            /* translators: <actor/> and <author/> are members' names. */
            return __('<actor/> shared a post by <author/>', 'iarf-network');
        }

        case 'iarf_poll':
            if (inGroup) {
                /* translators: <actor/> is a member's name and <group/> a group's name. */
                return __('<actor/> posted a poll in the group <group/>', 'iarf-network');
            }
            /* translators: <actor/> is a member's name. */
            return __('<actor/> posted a poll', 'iarf-network');

        case 'new_scheduling_poll':
            if (inGroup) {
                /* translators: <actor/> is a member's name and <group/> a group's name. */
                return __(
                    '<actor/> created a scheduling poll in the group <group/>',
                    'iarf-network',
                );
            }
            /* translators: <actor/> is a member's name. */
            return __('<actor/> created a scheduling poll', 'iarf-network');

        case 'new_group_meeting':
            if (inGroup) {
                /* translators: <actor/> is a member's name and <group/> a group's name. */
                return __('<actor/> created a meeting in the group <group/>', 'iarf-network');
            }
            /* translators: <actor/> is a member's name. */
            return __('<actor/> created a meeting', 'iarf-network');

        case 'iarf_cal_new_event':
        case 'iarf_cal_new_event_sitewide':
            if (inGroup) {
                /* translators: <actor/> is a member's name and <group/> a group's name. */
                return __('<actor/> posted an event in the group <group/>', 'iarf-network');
            }
            /* translators: <actor/> is a member's name. */
            return __('<actor/> posted an event', 'iarf-network');

        case 'new_course':
            if (!Number(item.user_id)) {
                return sprintf(
                    /* translators: %s: short name of the organisation. */
                    _x('%s published a course', 'by the organisation', 'iarf-network'),
                    networkShortName(),
                );
            }
            /* translators: <actor/> is a member's name. */
            return __('<actor/> published a course', 'iarf-network');

        case 'course_recording_added':
            /* translators: <actor/> is a member's name. */
            return __('<actor/> added a course recording', 'iarf-network');

        case 'new_session':
            /* translators: <actor/> is a member's name. */
            return __('<actor/> added a course session', 'iarf-network');

        case 'new_recommendation':
            /* translators: <actor/> is a member's name. */
            return __('<actor/> recommended a resource', 'iarf-network');

        default:
            return null;
    }
}
