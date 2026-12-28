import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import CourseContributorProfiles from '../../../components/CourseContributorProfiles';
import { courseItemLabels } from '../courseItemLabels';

/** Beside the description: who teaches or speaks, and who organises. */
export default function AboutPeople({ course }: { course: Course }) {
    const { labelContributors } = courseItemLabels(course);
    return (
        <div className="course-about-people space-y-8">
            {!!course.contributors?.length && (
                <div className="course-about-speakers">
                    <CourseContributorProfiles
                        contributors={course.contributors}
                        compact
                        sidebar
                        title={labelContributors}
                    />
                </div>
            )}
            {!!course.organisers?.length && (
                <div className="course-about-organisers">
                    <h4 className="text-sm font-bold text-gray-500 uppercase mb-3">
                        {__('Organised by', 'iarf-network')}
                    </h4>
                    <div className="space-y-2">
                        {course.organisers.map((organiser) => (
                            <a
                                key={organiser.library_author_id}
                                href={organiser.profile_url || '#'}
                                className="flex items-center gap-3 font-bold text-gray-900 hover:text-primary"
                            >
                                <span className="course-organiser-avatar">
                                    {organiser.photo_url ? (
                                        <img
                                            src={organiser.photo_url}
                                            alt=""
                                            loading="lazy"
                                            decoding="async"
                                        />
                                    ) : (
                                        <Icon name="building" />
                                    )}
                                </span>
                                {organiser.name}
                            </a>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}
