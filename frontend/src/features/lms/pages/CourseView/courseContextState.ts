import { createContext, use, type Dispatch, type SetStateAction } from 'react';
import type { Course, CourseRefusal } from '@/types';
import type { ShareLinkStatus } from '../../share/useOpenedShareLink';

export interface CourseContextValue {
    course: Course | undefined;
    isLoading: boolean;
    /** Another language of the same course is loading; the previous one stays shown. */
    isLanguageChanging: boolean;
    /** The course read failed for a reason other than the course not existing. */
    courseLoadFailed: boolean;
    /** That failure followed a change of language: the course loaded here in another one. */
    languageLoadFailed: boolean;
    /** A failed read is being tried again. */
    courseRetrying: boolean;
    reloadCourse: () => void;
    courseId: string | number | undefined;
    isLoggedIn: boolean;
    isEnrolled: boolean | undefined;
    isInstructor: boolean | undefined;
    canManageCourse: boolean;
    /** Reads the whole item: as a member of it, or by a link that opens all of it. */
    hasFullAccess: boolean | undefined;
    /** How the share link this page was reached by turned out. */
    shareLink: ShareLinkStatus;
    retryShareLink: () => void;
    canReadDiscussion: boolean;
    canJoinDiscussion: boolean;
    canViewParticipants: boolean;
    canManageNotifications: boolean;
    canEnroll: boolean;
    /** The site's reason why this reader may not enrol, shown where the button would stand. */
    enrolRefusal: CourseRefusal | null;
    enrollMutation: {
        mutate: () => void;
        isPending: boolean;
    };
    progressMutation: {
        mutate: (variables: { sessionId: number; completed: boolean }) => void;
        isPending: boolean;
    };
    runTour: boolean;
    setRunTour: Dispatch<SetStateAction<boolean>>;
    tourStepIndex: number;
    setTourStepIndex: Dispatch<SetStateAction<number>>;
    showWelcomePrompt: boolean;
    setShowWelcomePrompt: Dispatch<SetStateAction<boolean>>;
}

export const CourseContext = createContext<CourseContextValue | null>(null);

export const useCourseContext = () => {
    const context = use(CourseContext);
    if (!context) {
        throw new Error('useCourseContext must be used within a CourseProvider');
    }
    return context;
};
