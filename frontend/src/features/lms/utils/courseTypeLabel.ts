import type { Course } from '@/types';
import { __, _x } from '@/shared/i18n/wordpress';

/** The reader-facing name of a course type, as catalogue cards show it. */
export const courseTypeLabel = (type: Course['type']): string => {
    if (type === 'webinar') return __('Webinar', 'iarf-network');
    if (type === 'series') return _x('Series', 'course type badge', 'iarf-network');
    if (type === 'event') return __('Event', 'iarf-network');
    if (type === 'live') return __('Live Course', 'iarf-network');
    if (type === 'cohort') return __('Cohort Course', 'iarf-network');
    if (type === 'self-paced') return __('Self-paced Course', 'iarf-network');
    return __('Course', 'iarf-network');
};
