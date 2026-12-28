import type { Course, CourseSyllabusItem } from '@/types';

/**
 * A link that opens content without signing in carries its token after the `#`, which browsers
 * keep to themselves: no server log, referrer or preview robot sees it.
 */
export const shareTokenFromHash = (hash: string): string =>
    new URLSearchParams(hash.replace(/^#/, '')).get('share')?.trim() ?? '';

export const withShareToken = (address: string, token: string): string =>
    `${address.split('#', 1)[0]}#share=${token}`;

export type ShareNetwork = 'whatsapp' | 'facebook' | 'linkedin' | 'x' | 'bluesky' | 'email';

/** Plain links to each network's own share page: nothing of theirs loads on ours. */
export const shareTargets = (
    address: string,
    title: string,
): Array<{ id: ShareNetwork; href: string }> => {
    const url = encodeURIComponent(address);
    const text = encodeURIComponent(title);
    const both = encodeURIComponent(`${title}\n${address}`);
    return [
        { id: 'whatsapp', href: `https://wa.me/?text=${both}` },
        { id: 'facebook', href: `https://www.facebook.com/sharer/sharer.php?u=${url}` },
        { id: 'linkedin', href: `https://www.linkedin.com/sharing/share-offsite/?url=${url}` },
        { id: 'x', href: `https://x.com/intent/post?text=${text}&url=${url}` },
        { id: 'bluesky', href: `https://bsky.app/intent/compose?text=${both}` },
        { id: 'email', href: `mailto:?subject=${text}&body=${both}` },
    ];
};

type SharedCourse = Pick<Course, 'capabilities' | 'share_access'>;
type SharedUnit = Pick<CourseSyllabusItem, 'id' | 'parent_id'>;

/** When the link this visitor holds stops opening a session, or null if it does not open it. */
export const unitSharedUntil = (
    course: Pick<Course, 'share_access'>,
    unit: SharedUnit,
): string | null => {
    const access = course.share_access;
    if (!access) return null;
    if (access.whole) return access.whole;
    // A time slot opens with its session.
    const ids = [Number(unit.id), Number(unit.parent_id ?? 0)];
    return access.units.find((shared) => ids.includes(Number(shared.id)))?.expires_at ?? null;
};

/** Whether this reader may see the whole item's content: a member of it, or by a link to all of it. */
export const opensWholeCourse = (course: SharedCourse): boolean =>
    Boolean(course.capabilities?.can_view_content || course.share_access?.whole);

/** What the visitor's link opens, for the line under the tabs. Null for everyone else. */
export const sharedWithVisitor = (
    course: Pick<Course, 'capabilities' | 'share_access' | 'syllabus'>,
): { whole: boolean; until: string; units: CourseSyllabusItem[] } | null => {
    const access = course.share_access;
    if (!access || course.capabilities?.can_view_content) return null;
    if (access.whole) return { whole: true, until: access.whole, units: [] };
    const ids = new Set(access.units.map((unit) => Number(unit.id)));
    const units = (course.syllabus ?? []).filter((unit) => ids.has(Number(unit.id)));
    const ends = access.units.map((unit) => unit.expires_at).sort();
    return units.length > 0 ? { whole: false, until: ends[0], units } : null;
};
