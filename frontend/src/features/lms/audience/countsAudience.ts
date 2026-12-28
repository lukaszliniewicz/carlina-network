import type { Course } from '@/types';

/**
 * Whether this person's visit to a course is worth reporting. The server leaves out staff,
 * drafts and accounts awaiting approval by itself; not asking saves the request.
 */
export const countsAudience = (course: Course, search = ''): boolean => {
    const settings = window.IARF_Settings || {};
    return Boolean(
        course.feature_flags?.audience &&
        !course.read_only_preview &&
        !course.is_instructor &&
        !course.capabilities?.can_manage_course &&
        String(settings.approval_status || 'approved') === 'approved' &&
        new URLSearchParams(search).get('view') !== 'working_draft',
    );
};
