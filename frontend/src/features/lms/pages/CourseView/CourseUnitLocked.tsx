import { Link } from 'react-router';
import type { CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props {
    title: string;
    /** What opens it: a date, or the lesson to finish first. */
    sentence: string;
    /** In a course whose lessons open in order, the first one still to finish. */
    before?: CourseSyllabusItem;
    href: (unit: CourseSyllabusItem) => string;
}

/** A lesson the learner cannot open yet (lessons plan P10). The server sends no content for it. */
export default function CourseUnitLocked({ title, sentence, before, href }: Props) {
    return (
        <section className="course-unit-locked">
            <span className="course-unit-locked-icon" aria-hidden="true">
                <Icon name="lock" />
            </span>
            <Heading as="h2" size="section" className="course-unit-locked-title">
                {title}
            </Heading>
            <p className="course-unit-locked-text">{sentence}</p>
            {before && (
                <Link
                    to={href(before)}
                    className="iarf-ui-button iarf-ui-button--primary iarf-ui-button--md"
                >
                    {sprintf(
                        /* translators: %s: the title of the lesson to finish first. */
                        __('Go to “%s”', 'iarf-network'),
                        before.title,
                    )}
                </Link>
            )}
        </section>
    );
}
