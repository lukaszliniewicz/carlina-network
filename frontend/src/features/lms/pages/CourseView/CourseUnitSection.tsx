import { useId, type ReactNode, type Ref } from 'react';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';

interface UnitSectionProps {
    /** The anchor the page's contents link to. */
    id: string;
    icon: string;
    title: string;
    /** One line under the heading saying what the section is for. */
    lead?: ReactNode;
    className?: string;
    children: ReactNode;
    ref?: Ref<HTMLElement>;
}

/**
 * A section of a unit's page (P11): an icon, the `h2` and one line saying what it holds, so the
 * page explains itself. Focusable, so the contents can move the focus to it.
 */
export default function CourseUnitSection({
    id,
    icon,
    title,
    lead,
    className,
    children,
    ref,
}: UnitSectionProps) {
    const headingId = useId();
    return (
        <section
            ref={ref}
            id={id}
            tabIndex={-1}
            aria-labelledby={headingId}
            className={`course-session-section course-unit-section${className ? ` ${className}` : ''}`}
        >
            <header className="course-unit-section-header">
                <span className="course-unit-section-icon" aria-hidden="true">
                    <Icon name={icon} />
                </span>
                <Heading
                    as="h2"
                    size="subsection"
                    id={headingId}
                    className="course-session-section-heading"
                >
                    {title}
                </Heading>
                {lead && <p className="course-unit-section-lead">{lead}</p>}
            </header>
            {children}
        </section>
    );
}
