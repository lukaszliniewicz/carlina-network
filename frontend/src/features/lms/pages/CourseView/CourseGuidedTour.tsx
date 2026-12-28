import { useNavigate } from 'react-router';
import type { Course } from '@/types';
import { coursePath } from '../../utils/permalinks';
import { useCourseContext } from './courseContextState';
import CourseTour from './CourseTour';
import { courseTourSteps } from './courseTourSteps';
import { useContentLanguagePath } from './useContentLanguagePath';

/** The guided tour while it runs; a step on another tab opens that tab first. */
export default function CourseGuidedTour({
    course,
    activeTab,
    wideOutline,
}: {
    course: Course;
    activeTab: string;
    wideOutline: boolean;
}) {
    const navigate = useNavigate();
    const contentLanguagePath = useContentLanguagePath();
    const { hasFullAccess, setRunTour, tourStepIndex, setTourStepIndex } = useCourseContext();
    const tourSteps = courseTourSteps({ course, activeTab, hasFullAccess, wideOutline });
    const changeTourStep = (nextStepIndex: number) => {
        const nextStep = tourSteps[nextStepIndex];
        if (!nextStep) return;
        if (nextStep.tab !== activeTab) {
            navigate(contentLanguagePath(coursePath(course, nextStep.tab)));
            window.setTimeout(() => setTourStepIndex(nextStepIndex), 400);
        } else setTourStepIndex(nextStepIndex);
    };
    return (
        <CourseTour
            steps={tourSteps}
            stepIndex={tourStepIndex}
            onFinish={() => {
                setRunTour(false);
                setTourStepIndex(0);
            }}
            onStepChange={changeTourStep}
        />
    );
}
