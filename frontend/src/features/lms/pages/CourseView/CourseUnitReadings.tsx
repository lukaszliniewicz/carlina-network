import { Link } from 'react-router';
import type { Course, CourseSyllabusItem, CourseTextEntry } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { courseTextPath } from '../../utils/permalinks';
import CourseUnitSection from './CourseUnitSection';
import { findTextPlace } from './learnerPlace';
import { readingTimeLabel } from './texts/courseTexts';
import { UNIT_SECTION_ID } from './unitPageModel';

/** Where the learner stopped in a text, in words: a list has no room for a percentage. */
const stoppedLabel = (progress: number): string =>
    progress <= 0
        ? __('You have started reading', 'iarf-network')
        : progress < 0.34
          ? __('You stopped near the start', 'iarf-network')
          : progress < 0.67
            ? __('You stopped about halfway', 'iarf-network')
            : __('You stopped near the end', 'iarf-network');

/**
 * Readings on a unit's page (P11): a row for each of the session's texts with its reading time
 * and, when this device kept a place, how far the learner got. Read opens the reader at the top;
 * Continue opens it at the place. Texts are no longer read in place: the reader is made for them.
 */
export default function CourseUnitReadings({
    course,
    unit,
    texts,
    onTimeSlot,
    language,
    contentLanguagePath,
}: {
    course: Course;
    /** The unit the texts belong to (on a time slot's page, its session). */
    unit: CourseSyllabusItem;
    texts: CourseTextEntry[];
    onTimeSlot: boolean;
    /** The course's language choice: a place is kept for the language the text was read in. */
    language: string;
    contentLanguagePath: (path: string) => string;
}) {
    if (!texts.length) return null;
    return (
        <CourseUnitSection
            id={UNIT_SECTION_ID.readings}
            icon="book-open"
            title={__('Readings', 'iarf-network')}
            lead={
                onTimeSlot
                    ? __('From the session: the same at every time.', 'iarf-network')
                    : __('Each opens in the reader, which keeps your place.', 'iarf-network')
            }
        >
            <ul className="course-reading-rows">
                {texts.map((entry) => {
                    // A text without its translation is read in the original.
                    const place = findTextPlace(course.id, entry.id, [
                        language,
                        course.source_language,
                    ]);
                    const started = place !== null;
                    return (
                        <li key={entry.id}>
                            <Link
                                to={contentLanguagePath(courseTextPath(course, unit, entry.id))}
                                state={
                                    place
                                        ? { resumePlace: true, placeLanguage: place.language }
                                        : undefined
                                }
                                className="course-reading-row"
                            >
                                <Icon name="book-open" className="course-reading-icon" />
                                <span className="course-reading-text">
                                    <span className="course-reading-title">{entry.title}</span>
                                    {(entry.reading_minutes > 0 || started) && (
                                        <span className="course-dot-list course-reading-meta">
                                            {entry.reading_minutes > 0 && (
                                                <span className="course-dot-item">
                                                    {readingTimeLabel(entry.reading_minutes)}
                                                </span>
                                            )}
                                            {place && (
                                                <span className="course-dot-item course-reading-place">
                                                    {stoppedLabel(place.progress)}
                                                </span>
                                            )}
                                        </span>
                                    )}
                                </span>
                                <span className="course-reading-action">
                                    {started
                                        ? __('Continue', 'iarf-network')
                                        : __('Read', 'iarf-network')}
                                </span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </CourseUnitSection>
    );
}
