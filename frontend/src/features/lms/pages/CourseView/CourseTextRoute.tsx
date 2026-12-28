import React from 'react';
import { Link } from 'react-router';
import type { Course } from '@/types';
import { RouteLoading } from '@/shared/components/RouteLoading';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { __ } from '@/shared/i18n/wordpress';
import type { CourseUnit } from '../../utils/courseUnits';
import type { NextCourseMeeting } from '../../utils/liveMeetings';
import { coursePath } from '../../utils/permalinks';
import AccessNotice from './AccessNotice';
import { contentAccessNotice, opensUnit } from './courseAccess';
import { useCourseContext } from './courseContextState';
import type { CourseContentLanguagePreference } from './contentLanguagePreference';
import CourseDraftNotice from './CourseDraftNotice';
import { courseItemLabels } from './courseItemLabels';
import { CourseNextSessionLine } from './CourseNextMeeting';
import CourseShareNotice from './CourseShareNotice';
import { findTextEntry } from './texts/textIndex';
import { useContentLanguagePath } from './useContentLanguagePath';

// A text's own page (lessons plan, P3) loads with its own chunk.
const CourseTextPage = React.lazy(() =>
    loadChunkWithRecovery(() => import('./texts/CourseTextPage')),
);

/** A text's own page (lessons plan 6.3): a slim bar instead of the course header and tabs. */
export default function CourseTextRoute({
    course,
    textId,
    selectedSession,
    languagePreference,
    currentContentLanguage,
    previewDraft,
    nextMeeting,
    now,
    displayTz,
    pageOpen,
}: {
    course: Course;
    textId: string;
    selectedSession: CourseUnit | null;
    languagePreference: CourseContentLanguagePreference;
    currentContentLanguage: string;
    previewDraft: boolean;
    nextMeeting: NextCourseMeeting | null;
    now: number;
    displayTz: string;
    pageOpen: boolean;
}) {
    const contentLanguagePath = useContentLanguagePath();
    const context = useCourseContext();
    const { labelContent } = courseItemLabels(course);
    const syllabus = course.syllabus || [];
    const entry = findTextEntry(course, textId);
    const textUnit =
        (entry && syllabus.find((item) => Number(item.id) === Number(entry.syllabus_id))) ||
        (selectedSession && !selectedSession.parent ? selectedSession : null);
    return textUnit ? (
        <React.Suspense
            fallback={
                <RouteLoading
                    label={__('Loading course...', 'iarf-network')}
                    variant="course"
                    className="flex-1"
                />
            }
        >
            <CourseTextPage
                key={`${course.id}:${textUnit.id}`}
                course={course}
                unit={textUnit}
                textId={textId}
                language={
                    // A working-draft preview names its language (the translation
                    // editor's Preview, P5): read the text in it even before the
                    // course offers that language to learners.
                    previewDraft && languagePreference.origin === 'explicit'
                        ? languagePreference.requestedLanguage || currentContentLanguage
                        : currentContentLanguage
                }
                previewDraft={previewDraft}
                canViewContent={opensUnit(course, textUnit, context.hasFullAccess)}
                contentLanguagePath={contentLanguagePath}
                draftNotice={
                    course.is_draft_preview ? (
                        <CourseDraftNotice course={course} />
                    ) : (
                        <CourseShareNotice course={course} unit={textUnit} />
                    )
                }
                accessNotice={(targetPath) => (
                    <AccessNotice
                        {...contentAccessNotice(course, context)}
                        targetPath={targetPath}
                        aboutPath={contentLanguagePath(coursePath(course))}
                    />
                )}
                nextSessionLine={
                    <CourseNextSessionLine
                        next={nextMeeting}
                        now={now}
                        timeZone={displayTz}
                        canViewContent={pageOpen}
                        variant="bar"
                    />
                }
            />
        </React.Suspense>
    ) : (
        <div className="p-12 text-center">
            <p className="mb-4">{__('Nothing was found at this address.', 'iarf-network')}</p>
            <Link to={contentLanguagePath(coursePath(course, 'content'))} className="underline">
                {labelContent}
            </Link>
        </div>
    );
}
