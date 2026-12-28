import type { Dispatch, SetStateAction } from 'react';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { interfaceLocale } from '@/shared/i18n';
import { __ } from '@/shared/i18n/wordpress';
import { courseTextLanguage } from '../../../utils/courseTextLanguage';

/** The course's description, folded when it is long. */
export default function AboutDescription({
    course,
    descriptionExpanded,
    setDescriptionExpanded,
}: {
    course: Course;
    descriptionExpanded: boolean;
    setDescriptionExpanded: Dispatch<SetStateAction<boolean>>;
}) {
    const descriptionIsLong =
        (course.description || '')
            .replace(/<[^>]*>/g, ' ')
            .replace(/\s+/g, ' ')
            .trim().length > 520;
    return (
        <section>
            <div className="mb-6 flex items-center gap-2">
                <h3 className="text-2xl font-bold text-gray-900 font-heading">
                    {__('Description', 'iarf-network')}
                </h3>
            </div>
            <div className="relative">
                <div
                    className={
                        descriptionIsLong && !descriptionExpanded ? 'max-h-64 overflow-hidden' : ''
                    }
                >
                    <SafeHtml
                        className="prose prose-lg text-gray-600 max-w-none leading-relaxed"
                        html={course.description}
                        lang={courseTextLanguage(course, interfaceLocale)}
                    />
                </div>
                {descriptionIsLong && !descriptionExpanded && (
                    <span
                        aria-hidden="true"
                        className="course-description-fade pointer-events-none absolute inset-x-0 bottom-0 h-24 bg-gradient-to-t from-white to-transparent"
                    />
                )}
            </div>
            {descriptionIsLong && (
                <button
                    type="button"
                    onClick={() => setDescriptionExpanded((value) => !value)}
                    aria-expanded={descriptionExpanded}
                    className="mt-4 inline-flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-bold text-primary shadow-sm hover:bg-blue-50"
                >
                    {descriptionExpanded
                        ? __('Show less', 'iarf-network')
                        : __('Read more', 'iarf-network')}
                    <Icon
                        name="chevron-down"
                        className={`transition-transform ${descriptionExpanded ? 'rotate-180' : ''}`}
                    />
                </button>
            )}
        </section>
    );
}
