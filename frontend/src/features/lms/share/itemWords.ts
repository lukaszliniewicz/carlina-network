import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';

/** "The whole webinar" and so on: each kept as one phrase, for the articles of other languages. */
export const wholeItemWords = (type: Course['type'] | undefined): string => {
    switch (type) {
        case 'webinar':
            return __('The whole webinar', 'iarf-network');
        case 'series':
            return __('The whole discussion series', 'iarf-network');
        case 'event':
            return __('The whole event', 'iarf-network');
        default:
            return __('The whole course', 'iarf-network');
    }
};
