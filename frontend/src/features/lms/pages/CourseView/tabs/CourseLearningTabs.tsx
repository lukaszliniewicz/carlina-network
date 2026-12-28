import { Link } from 'react-router';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import CourseWorkPanel from '../../../learning/CourseWorkPanel';
import LearningRecordPanel from '../../../learning/LearningRecordPanel';
import { coursePath } from '../../../utils/permalinks';
import { courseItemLabels } from '../courseItemLabels';
import CourseTabFailure from '../CourseTabFailure';
import { useContentLanguagePath } from '../useContentLanguagePath';
import type { CourseLearning } from '../useCourseLearning';

/** The course's quizzes and assignments. */
export function CourseWorkTab({ course, work }: { course: Course; work: CourseLearning['work'] }) {
    const courseWork = work.data;
    return (
        <>
            {courseWork?.has_course_work && (
                <div className="course-tab-body">
                    <CourseWorkPanel data={courseWork} courseId={Number(course.id)} />
                </div>
            )}
            {work.isLoading && (
                <div className="course-tab-body">
                    <div className="h-72 animate-pulse rounded-2xl bg-gray-100" />
                </div>
            )}
            {work.failed && (
                <div className="course-tab-body">
                    <CourseTabFailure
                        title={__('Your course work could not be loaded.', 'iarf-network')}
                        onRetry={() => void work.refetch()}
                        busy={work.isFetching}
                    />
                </div>
            )}
        </>
    );
}

/** The learner's own record: progress and certificates. */
export function CourseProgressTab({
    course,
    record,
}: {
    course: Course;
    record: CourseLearning['record'];
}) {
    const contentLanguagePath = useContentLanguagePath();
    const { itemTypeSentence } = courseItemLabels(course);
    const learningRecord = record.data;
    return (
        <>
            {learningRecord && (
                <div className="course-tab-body">
                    <LearningRecordPanel
                        course={course}
                        courseId={Number(course.id)}
                        record={learningRecord}
                    />
                </div>
            )}
            {record.failed && (
                <div className="course-tab-body">
                    <CourseTabFailure
                        title={__('Your learning record could not be loaded.', 'iarf-network')}
                        onRetry={() => void record.refetch()}
                        busy={record.isFetching}
                    />
                </div>
            )}
            {record.isLoading && (
                <div className="course-tab-body">
                    <div className="h-72 animate-pulse rounded-2xl bg-gray-100" />
                </div>
            )}
            {!record.isLoading && !learningRecord && !record.failed && (
                <div className="course-tab-body">
                    <div className="max-w-2xl rounded-2xl border border-gray-200 p-8 text-center">
                        <Icon name="chart-line" className="text-3xl text-gray-300" />
                        <h2 className="mt-4 text-xl font-bold text-gray-900">
                            {__('No learning record is available', 'iarf-network')}
                        </h2>
                        <p className="mt-2 text-sm leading-6 text-gray-500">
                            {itemTypeSentence(
                                __(
                                    'Progress and credentials appear here when they are enabled for this webinar and you have an active enrolment.',
                                    'iarf-network',
                                ),
                                __(
                                    'Progress and credentials appear here when they are enabled for this series and you have an active enrolment.',
                                    'iarf-network',
                                ),
                                __(
                                    'Progress and credentials appear here when they are enabled for this event and you have an active enrolment.',
                                    'iarf-network',
                                ),
                                __(
                                    'Progress and credentials appear here when they are enabled for this course and you have an active enrolment.',
                                    'iarf-network',
                                ),
                            )}
                        </p>
                        <Link
                            to={contentLanguagePath(coursePath(course, 'about'))}
                            className="course-plain-link mt-4"
                        >
                            {__('Back to course', 'iarf-network')}
                        </Link>
                    </div>
                </div>
            )}
        </>
    );
}
