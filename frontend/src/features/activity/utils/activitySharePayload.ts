import type { Course } from '@/types';
import { __ } from '../../../shared/i18n/wordpress.ts';

export interface ActivitySharePayload {
    type: 'activity_share';
    secondary_item_id: number;
    content: string;
    component: 'activity' | 'groups';
    item_id: number;
    tags?: string;
    hide_sitewide?: boolean;
}

type ShareableCourse = Pick<Course, 'id' | 'title' | 'capabilities'>;

/** Keep the server's discussion capability authoritative, including managed drafts. */
export function getShareableCourses<T extends ShareableCourse>(courses: T[]): T[] {
    const unique = new Map<number, T>();
    for (const course of courses) {
        const id = Number(course.id);
        if (
            Number.isSafeInteger(id) &&
            id > 0 &&
            course.capabilities?.can_join_discussion === true
        ) {
            unique.set(id, course);
        }
    }
    return [...unique.values()].sort((a, b) => a.title.localeCompare(b.title));
}

/** Namespaced destinations prevent a group ID from being mistaken for a course ID. */
export function buildActivitySharePayload(
    originalId: number,
    content: string,
    destination: string,
): ActivitySharePayload {
    if (!Number.isSafeInteger(originalId) || originalId <= 0) {
        throw new Error(__('The original post is invalid.', 'iarf-network'));
    }
    const payload: ActivitySharePayload = {
        type: 'activity_share',
        secondary_item_id: originalId,
        content,
        component: 'activity',
        item_id: 0,
    };
    if (destination === 'profile') return payload;

    const match = /^(group|course):([1-9]\d*)$/.exec(destination);
    const id = match ? Number(match[2]) : 0;
    if (!match || !Number.isSafeInteger(id) || id <= 0) {
        throw new Error(__('Please select a valid sharing destination.', 'iarf-network'));
    }
    if (match[1] === 'group') {
        return { ...payload, component: 'groups', item_id: id };
    }
    return {
        ...payload,
        tags: `course-${id},type:discussion`,
        hide_sitewide: true,
    };
}
