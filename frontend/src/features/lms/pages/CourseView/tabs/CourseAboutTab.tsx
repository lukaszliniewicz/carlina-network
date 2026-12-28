import type { Dispatch, SetStateAction } from 'react';
import type { Course } from '@/types';
import { courseSessionPath } from '../../../utils/permalinks';
import { useCourseContext } from '../courseContextState';
import CourseProgressStrip from '../CourseProgressStrip';
import { CourseRecordingSummary } from '../CourseRecordingInfo';
import { formatInTimezone, type ProcessedCourseSession } from '../courseSessionTimes';
import { useContentLanguagePath } from '../useContentLanguagePath';
import AboutAccessNotices from './AboutAccessNotices';
import AboutDescription from './AboutDescription';
import AboutPeople from './AboutPeople';
import AboutSyllabus from './AboutSyllabus';

/** The item's overview, open to everyone. */
export default function CourseAboutTab({
    course,
    processedSyllabus,
    displayTz,
    descriptionExpanded,
    setDescriptionExpanded,
    aboutSyllabusTab,
    setAboutSyllabusTab,
}: {
    course: Course;
    processedSyllabus: ProcessedCourseSession[];
    displayTz: string;
    descriptionExpanded: boolean;
    setDescriptionExpanded: Dispatch<SetStateAction<boolean>>;
    aboutSyllabusTab: string;
    setAboutSyllabusTab: Dispatch<SetStateAction<string>>;
}) {
    const contentLanguagePath = useContentLanguagePath();
    const { hasFullAccess, isEnrolled } = useCourseContext();
    return (
        <div className="course-overview course-tab-body animate-fade-in">
            <CourseRecordingSummary
                course={course}
                href={(item) => contentLanguagePath(courseSessionPath(course, item))}
            />
            {hasFullAccess && isEnrolled && (
                <CourseProgressStrip
                    course={course}
                    formatDate={(date) => formatInTimezone(date, displayTz, 'short') ?? date}
                    href={(item) => contentLanguagePath(courseSessionPath(course, item))}
                />
            )}
            <AboutAccessNotices course={course} />
            <div className="course-about-grid">
                <div className="course-about-main space-y-10">
                    <AboutDescription
                        course={course}
                        descriptionExpanded={descriptionExpanded}
                        setDescriptionExpanded={setDescriptionExpanded}
                    />
                    <AboutSyllabus
                        course={course}
                        processedSyllabus={processedSyllabus}
                        displayTz={displayTz}
                        aboutSyllabusTab={aboutSyllabusTab}
                        setAboutSyllabusTab={setAboutSyllabusTab}
                    />
                </div>
                <AboutPeople course={course} />
            </div>
        </div>
    );
}
