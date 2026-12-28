import type { ReactNode } from 'react';
import { Link } from 'react-router';
import type { Course } from '@/types';
import { ROUTE_PREFIX, courseListHref } from '@/shared/navigation/routePrefix';

type CourseRouteLinkProps = {
    course: Pick<Course, 'id' | 'slug' | 'equivalents'>;
    /** Basename-relative app path to the course. */
    to: string;
    className?: string;
    children?: ReactNode;
};

/**
 * A link to one course's page from a list.
 *
 * On a bare page it is an ordinary router link. On a language-prefixed page
 * it is a document link, so the browser opens the course at once instead of
 * loading the course view first, in the reader's language even where the
 * course itself is not translated. A list is never on the course's own
 * learner pages, the only moves that route in the app under a prefix.
 */
export default function CourseRouteLink({ course, to, className, children }: CourseRouteLinkProps) {
    if (ROUTE_PREFIX) {
        return (
            <a href={courseListHref(to, course)} className={className}>
                {children}
            </a>
        );
    }
    return (
        <Link to={to} className={className}>
            {children}
        </Link>
    );
}
