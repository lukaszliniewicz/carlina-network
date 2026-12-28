import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import './returnToReading.css';

/**
 * "Back to where I was" after a recording time in a course text took the reader to the
 * recording: in place on the session's page, or from the text's own page.
 */
export default function ReturnToReading({ onReturn }: { onReturn: () => void }) {
    return (
        <button type="button" className="course-return-to-reading" onClick={onReturn}>
            <Icon name="arrow-left" />
            <span>{__('Back to where I was', 'iarf-network')}</span>
        </button>
    );
}
