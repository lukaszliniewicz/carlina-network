import type { ReportReason } from '@/api/reports';
import { __ } from '@/shared/i18n/wordpress';

/** The order in which they are offered: what cannot wait comes first. */
export const REASONS: ReportReason[] = ['danger', 'abuse', 'privacy', 'spam', 'other'];

export const reasonLabel = (reason: ReportReason): string => {
    switch (reason) {
        case 'danger':
            return __('Somebody may be in danger', 'iarf-network');
        case 'abuse':
            return __('Harassment or abuse', 'iarf-network');
        case 'privacy':
            return __('It gives away private details', 'iarf-network');
        case 'spam':
            return __('Advertising or spam', 'iarf-network');
        default:
            return __('Something else', 'iarf-network');
    }
};
