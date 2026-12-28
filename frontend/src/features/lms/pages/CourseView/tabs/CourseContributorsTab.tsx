import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import CourseContributorProfiles from '../../../components/CourseContributorProfiles';
import { useCourseContext } from '../courseContextState';
import { courseItemLabels } from '../courseItemLabels';

/** The people who teach or speak, with their biographies. */
export default function CourseContributorsTab({ course }: { course: Course }) {
    const { isLoggedIn } = useCourseContext();
    const { labelContributors, itemTypeSentence } = courseItemLabels(course);
    return (
        <div className="course-contributors-page course-tab-body">
            <div className="animate-fade-in">
                <CourseContributorProfiles
                    contributors={course.contributors}
                    showContact
                    isLoggedIn={isLoggedIn}
                    title={labelContributors}
                    description={itemTypeSentence(
                        __('Meet the people taking part in this webinar.', 'iarf-network'),
                        __(
                            'Meet the people taking part in this discussion series.',
                            'iarf-network',
                        ),
                        __('Meet the people taking part in this event.', 'iarf-network'),
                        __('Meet the people taking part in this course.', 'iarf-network'),
                    )}
                />
            </div>
        </div>
    );
}
