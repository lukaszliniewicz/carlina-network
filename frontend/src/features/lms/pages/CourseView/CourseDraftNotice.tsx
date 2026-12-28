import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';

/** Says that this is a draft, and whether it may be edited from here. */
export default function CourseDraftNotice({ course }: { course: Course }) {
    return (
        <div
            role="status"
            className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950"
        >
            <strong>
                {course.read_only_preview
                    ? __('Read-only draft preview.', 'iarf-network')
                    : __('Working draft preview.', 'iarf-network')}
            </strong>{' '}
            {course.read_only_preview
                ? __(
                      'You can review this unpublished version, but preview access does not allow editing or publishing.',
                      'iarf-network',
                  )
                : __(
                      'Changes here are not visible to learners until you publish the revision.',
                      'iarf-network',
                  )}
        </div>
    );
}
