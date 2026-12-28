import { Button } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import type { NotificationFilter } from './notificationPages';

const OPTIONS: NotificationFilter[] = ['all', 'unread'];

/** Shows every notification, or only the unread ones. */
export default function NotificationFilterSwitch({
    value,
    onChange,
}: {
    value: NotificationFilter;
    onChange: (value: NotificationFilter) => void;
}) {
    return (
        <div
            role="group"
            aria-label={__('Show notifications', 'iarf-network')}
            className="flex gap-1"
        >
            {OPTIONS.map((option) => (
                <Button
                    key={option}
                    variant={value === option ? 'selected' : 'ghost'}
                    aria-pressed={value === option}
                    onClick={() => onChange(option)}
                >
                    {option === 'all' ? __('All', 'iarf-network') : __('Unread', 'iarf-network')}
                </Button>
            ))}
        </div>
    );
}
