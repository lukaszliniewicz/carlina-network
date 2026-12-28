import type { CourseWizardPageProps } from './courseWizardTypes';
import type { useCourseWizardState } from './useCourseWizardState';
import type { useCourseWizardCourse } from './useCourseWizardCourse';
import type { useCourseWizardSaving } from './useCourseWizardSaving';
import type { useCourseWizardMedia } from './useCourseWizardMedia';

export type CourseWizardView = CourseWizardPageProps &
    ReturnType<typeof useCourseWizardState> &
    ReturnType<typeof useCourseWizardCourse> &
    ReturnType<typeof useCourseWizardSaving> &
    ReturnType<typeof useCourseWizardMedia>;
