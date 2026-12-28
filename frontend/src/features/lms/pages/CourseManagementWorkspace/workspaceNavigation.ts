import type { LearningProfile, LearningSummary } from '@/api';
import { __, _x } from '@/shared/i18n/wordpress';
import type { Course } from '@/types';

export type ModuleKey =
    | 'overview'
    | 'content'
    | 'plan'
    | 'settings'
    | 'translations'
    | 'learning'
    | 'assessments'
    | 'grading'
    | 'participants'
    | 'attendance'
    | 'audience'
    | 'completion'
    | 'certificates'
    | 'team';

export type NavigationGroup = 'build' | 'operate' | 'govern';

export interface NavigationItem {
    key: ModuleKey;
    label: string;
    icon: string;
    group: NavigationGroup;
    badge?: number;
}

export type WorkspaceCapabilities = Record<string, boolean | string[]>;

export const truthy = (value: boolean | string[] | undefined) => value === true;

export const anyWorkspaceCapability = (course?: Course) => {
    const capabilities = course?.capabilities;
    if (!capabilities) return false;
    return Boolean(
        capabilities.can_manage_course ||
        capabilities.can_approve_translations ||
        capabilities.can_edit_source_subtitles ||
        capabilities.can_translate ||
        capabilities.can_manage_assessments ||
        capabilities.can_view_learning_analytics ||
        capabilities.can_grade_assessments ||
        capabilities.can_take_register ||
        capabilities.can_manage_completion_rules ||
        capabilities.can_manage_certificates ||
        capabilities.can_manage_course_staff,
    );
};

/** The modules this person may open in this course, in the order they are listed. */
export function workspaceNavigation({
    course,
    capabilities,
    profile,
    summary,
}: {
    course?: Course;
    capabilities: WorkspaceCapabilities;
    profile?: LearningProfile;
    summary?: LearningSummary;
}): NavigationItem[] {
    if (!course) return [];
    const modules = summary?.modules || {};
    const seesAnalytics = truthy(capabilities.can_view_learning_analytics);
    const managesCourse = truthy(capabilities.can_manage_course);
    const items: Array<NavigationItem | false | undefined> = [
        course.feature_flags?.learning_rollups &&
            seesAnalytics && {
                key: 'overview',
                label: __('Overview', 'iarf-network'),
                icon: 'chart-line',
                group: 'operate',
            },
        managesCourse && {
            key: 'content',
            label: __('Course details', 'iarf-network'),
            icon: 'edit',
            group: 'build',
        },
        managesCourse && {
            key: 'plan',
            label: __('Plan & sessions', 'iarf-network'),
            icon: 'list',
            group: 'build',
        },
        managesCourse && {
            key: 'settings',
            label: __('Settings', 'iarf-network'),
            icon: 'cog',
            group: 'govern',
        },
        (truthy(capabilities.can_translate) ||
            truthy(capabilities.can_approve_translations) ||
            truthy(capabilities.can_edit_source_subtitles) ||
            managesCourse) && {
            key: 'translations',
            label: __('Translations', 'iarf-network'),
            icon: 'language',
            group: 'build',
        },
        course.feature_flags?.learning_profiles &&
            (truthy(capabilities.can_manage_assessments) ||
                truthy(capabilities.can_manage_completion_rules) ||
                truthy(capabilities.can_manage_certificates)) && {
                key: 'learning',
                label: __('Learning design', 'iarf-network'),
                icon: 'sliders',
                group: 'build',
            },
        course.feature_flags?.assessments &&
            truthy(capabilities.can_manage_assessments) &&
            Boolean(
                profile?.quizzes_enabled || profile?.assignments_enabled || modules.assessments,
            ) && {
                key: 'assessments',
                label: __('Assessments', 'iarf-network'),
                icon: 'clipboard-list',
                group: 'build',
            },
        course.feature_flags?.assessments &&
            truthy(capabilities.can_grade_assessments) &&
            // Whoever grades without seeing the course's figures gets neither profile nor
            // summary, so nothing here can say whether there is work: the list itself does.
            Boolean(
                !seesAnalytics ||
                profile?.quizzes_enabled ||
                profile?.assignments_enabled ||
                modules.grading ||
                modules.assessments,
            ) && {
                key: 'grading',
                label: __('Grading', 'iarf-network'),
                icon: 'check-double',
                group: 'operate',
                badge: Number(summary?.metrics.awaiting_grading || 0),
            },
        course.feature_flags?.learning_rollups &&
            seesAnalytics && {
                key: 'participants',
                label: __('Participants', 'iarf-network'),
                icon: 'users',
                group: 'operate',
            },
        course.feature_flags?.learning_rollups &&
            truthy(capabilities.can_take_register) && {
                key: 'attendance',
                label: __('Attendance', 'iarf-network'),
                icon: 'user-check',
                group: 'operate',
            },
        course.feature_flags?.audience &&
            seesAnalytics && {
                key: 'audience',
                label: _x('Audience', 'people who came to a course', 'iarf-network'),
                icon: 'eye',
                group: 'operate',
            },
        course.feature_flags?.completion_engine &&
            truthy(capabilities.can_manage_completion_rules) &&
            Boolean(profile?.progress_mode === 'pass_fail' || modules.completion) && {
                key: 'completion',
                label: __('Completion', 'iarf-network'),
                icon: 'sitemap',
                group: 'govern',
            },
        course.feature_flags?.certificates &&
            truthy(capabilities.can_manage_certificates) &&
            Boolean(profile?.credential_mode !== 'none' || modules.certificates) && {
                key: 'certificates',
                label: __('Certificates', 'iarf-network'),
                icon: 'graduation-cap',
                group: 'govern',
            },
        course.feature_flags?.course_staff &&
            truthy(capabilities.can_manage_course_staff) && {
                key: 'team',
                label: __('Course team', 'iarf-network'),
                icon: 'users-cog',
                group: 'govern',
            },
    ];
    return items.filter((item): item is NavigationItem => Boolean(item));
}
