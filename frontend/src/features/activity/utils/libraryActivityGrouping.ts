import type { Activity } from '@/types';

export interface ActivityFeedGroup {
    key: string;
    activities: Activity[];
    isLibraryGroup: boolean;
}

export const isLibraryAdditionActivity = (activity: Activity): boolean =>
    activity.type.startsWith('new_library_');

const activityDate = (activity: Activity): Date | null => {
    const value = activity.iarf_created_at || activity.date || activity.date_recorded;
    if (!value) return null;

    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? null : date;
};

const localCalendarDayKey = (date: Date): string =>
    [
        date.getFullYear(),
        String(date.getMonth() + 1).padStart(2, '0'),
        String(date.getDate()).padStart(2, '0'),
    ].join('-');

const libraryGroupIdentity = (activity: Activity): string | null => {
    if (!isLibraryAdditionActivity(activity)) return null;

    const date = activityDate(activity);
    const userIdentity =
        Number(activity.user_id) > 0 ? String(activity.user_id) : activity.user_nicename || '';

    if (!date || !userIdentity) return null;
    return `${userIdentity}:${localCalendarDayKey(date)}`;
};

/**
 * Consolidates loaded library-addition activities by author and the viewer's
 * local calendar day. The first (newest) occurrence keeps the group's position,
 * preserving the surrounding feed order while later loaded pages extend it.
 */
export const groupDailyLibraryActivities = (activities: Activity[]): ActivityFeedGroup[] => {
    const groups: ActivityFeedGroup[] = [];
    const libraryGroupIndexes = new Map<string, number>();

    activities.forEach((activity) => {
        const identity = libraryGroupIdentity(activity);

        if (!identity) {
            groups.push({
                key: `activity:${activity.id}`,
                activities: [activity],
                isLibraryGroup: false,
            });
            return;
        }

        const existingIndex = libraryGroupIndexes.get(identity);
        if (existingIndex !== undefined) {
            groups[existingIndex].activities.push(activity);
            groups[existingIndex].isLibraryGroup = true;
            return;
        }

        libraryGroupIndexes.set(identity, groups.length);
        groups.push({
            key: `library:${identity}`,
            activities: [activity],
            isLibraryGroup: false,
        });
    });

    groups.forEach((group) => {
        if (!group.isLibraryGroup) return;
        group.activities.sort(
            (left, right) =>
                (activityDate(right)?.getTime() || 0) - (activityDate(left)?.getTime() || 0),
        );
    });

    return groups;
};
