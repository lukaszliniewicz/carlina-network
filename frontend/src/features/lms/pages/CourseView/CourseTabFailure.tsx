import Heading from '@/shared/components/ui/Heading';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

/**
 * A tab's own read failed (other than "not allowed" or "not found"): the tab stays where it is,
 * says so and offers to try again, instead of sending the learner back to About.
 */
export default function CourseTabFailure({
    title,
    onRetry,
    busy,
}: {
    title: string;
    onRetry: () => void;
    /** The read is being tried again. */
    busy: boolean;
}) {
    return (
        <div role="alert" className="course-load-failure course-tab-failure">
            <Heading as="h2" size="card">
                {title}
            </Heading>
            <p>{__('Please check your connection and try again.', 'iarf-network')}</p>
            <button
                type="button"
                onClick={onRetry}
                disabled={busy}
                aria-busy={busy || undefined}
                className="course-load-failure-retry"
            >
                <Icon name="rotate-right" className={busy ? 'animate-spin' : undefined} />
                <span>{__('Try again', 'iarf-network')}</span>
            </button>
        </div>
    );
}
