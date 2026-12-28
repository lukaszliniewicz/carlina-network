import { Link } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { progressStep, progressTarget, unitLockShort } from '../../utils/unitProgression';

interface Props {
    course: Course;
    href: (unit: CourseSyllabusItem) => string;
    formatDate: (date: string) => string;
}

/**
 * The learner's place in a self-paced course, on About (lessons plan P10): Start, Continue
 * with the next lesson, or "Go through it again" once every lesson is complete.
 */
export default function CourseProgressStrip({ course, href, formatDate }: Props) {
    if (course.type !== 'self-paced') return null;
    const progression = course.progression;
    const step = progressStep(progression);
    const target = progressTarget(course);
    if (!progression || !target) return null;
    // Between releases of a dated course: the next lesson and when it opens, no button.
    const waiting = !step && target.lock ? unitLockShort(target.lock, formatDate) : null;
    if (!step && !waiting) return null;

    const done = progression.completed_units;
    const total = progression.total_units;
    const label =
        step === 'start'
            ? _x('Start', 'a button: begin working through a self-paced course', 'iarf-network')
            : step === 'continue'
              ? __('Continue', 'iarf-network')
              : __('Go through it again', 'iarf-network');
    const line =
        step === 'again'
            ? __('You have finished every lesson.', 'iarf-network')
            : waiting
              ? `${sprintf(
                    /* translators: %s: the title of the lesson a learner goes to next. */
                    __('Next: “%s”', 'iarf-network'),
                    target.title,
                )} · ${waiting}`
              : sprintf(
                    /* translators: %s: the title of the lesson a learner goes to next. */
                    step === 'start'
                        ? __('Begin with “%s”', 'iarf-network')
                        : __('Next: “%s”', 'iarf-network'),
                    target.title,
                );

    return (
        <section className="course-progress-strip" aria-label={__('Your place', 'iarf-network')}>
            <div className="course-progress-strip-text">
                <span className="course-progress-strip-count">
                    {sprintf(
                        /* translators: 1: lessons a learner has completed, 2: lessons in the course. */
                        _n(
                            '%1$d of %2$d lesson complete',
                            '%1$d of %2$d lessons complete',
                            total,
                            'iarf-network',
                        ),
                        done,
                        total,
                    )}
                </span>
                <span className="course-progress-strip-line">{line}</span>
            </div>
            {step && (
                <Link
                    to={href(target)}
                    className="iarf-ui-button iarf-ui-button--primary iarf-ui-button--md course-progress-strip-action"
                >
                    {label}
                    <Icon name="arrow-right" className="iarf-ui-button__icon" />
                </Link>
            )}
        </section>
    );
}
