import type {
    CourseNotificationFrequency,
    NetworkDigestFrequency,
    NotificationEmailFrequency,
} from '@/api';
import { __, _x } from '@/shared/i18n/wordpress';

export interface ChoiceOption<T extends string> {
    value: T;
    label: string;
}

export const emailFrequencyOptions = (): ChoiceOption<NotificationEmailFrequency>[] => [
    { value: 'immediate', label: _x('Right away', 'email frequency', 'iarf-network') },
    { value: 'daily', label: _x('Daily summary', 'email frequency', 'iarf-network') },
    { value: 'threedays', label: _x('Summary every 3 days', 'email frequency', 'iarf-network') },
    { value: 'weekly', label: _x('Weekly summary', 'email frequency', 'iarf-network') },
    { value: 'none', label: _x('Off', 'email frequency', 'iarf-network') },
];

export const courseFrequencyOptions = (): ChoiceOption<CourseNotificationFrequency>[] => [
    { value: 'all_posts', label: _x('Every post, right away', 'course email', 'iarf-network') },
    {
        value: 'announcements',
        label: _x('Announcements only, right away', 'course email', 'iarf-network'),
    },
    { value: 'daily', label: _x('Daily summary', 'email frequency', 'iarf-network') },
    { value: 'threedays', label: _x('Summary every 3 days', 'email frequency', 'iarf-network') },
    { value: 'weekly', label: _x('Weekly summary', 'email frequency', 'iarf-network') },
    { value: 'none', label: _x('Off', 'email frequency', 'iarf-network') },
];

export const networkDigestOptions = (): ChoiceOption<NetworkDigestFrequency>[] => [
    { value: 'daily', label: _x('Daily', 'digest frequency', 'iarf-network') },
    { value: 'threedays', label: _x('Every 3 days', 'digest frequency', 'iarf-network') },
    { value: 'weekly', label: _x('Weekly', 'digest frequency', 'iarf-network') },
    { value: 'never', label: _x('Not included', 'digest frequency', 'iarf-network') },
];

/**
 * Why delivery is paused, for the codes the server reports on suppressions,
 * the Digest envelope and the Calendar stream. A manual pause needs no note:
 * the switch already shows it.
 */
export const deliveryPauseNote = (reason: string | undefined): string => {
    switch (reason) {
        case 'unsubscribe':
        case 'unsubscribed':
            return __('Paused from the unsubscribe link in an email.', 'iarf-network');
        case 'hard_bounce':
        case 'bounced':
        case 'provider':
        case 'suppressed':
            return __(
                'Paused because email to your address could not be delivered.',
                'iarf-network',
            );
        case 'complaint':
        case 'complained':
            return __('Paused because one of these emails was reported as spam.', 'iarf-network');
        case 'suppression_repository_unavailable':
            return __(
                'Delivery status is unavailable just now. Please try again later.',
                'iarf-network',
            );
        default:
            return '';
    }
};
