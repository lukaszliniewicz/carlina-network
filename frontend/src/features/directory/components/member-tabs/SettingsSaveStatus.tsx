import { __ } from '@/shared/i18n/wordpress';
import type { NotificationSaveStatus } from './useNotificationPreferencesCommand';

/** The "saved as you go" line that Notifications and Preferences share. */
export function SettingsSaveStatus({ status }: { status: NotificationSaveStatus }) {
    const text = {
        idle: '',
        saving: __('Saving…', 'iarf-network'),
        saved: __('All changes saved', 'iarf-network'),
        error: __('Your last change was not saved.', 'iarf-network'),
    }[status];
    return (
        <p className="iarf-notify-status" data-status={status} role="status" aria-live="polite">
            {text}
        </p>
    );
}

/** Intro line of a tab, with its save state beside it. */
export function SettingsTabIntro({
    text,
    status,
}: {
    text: string;
    status?: NotificationSaveStatus;
}) {
    return (
        <div className="iarf-settings-intro">
            <p className="iarf-notify-intro">{text}</p>
            {status && <SettingsSaveStatus status={status} />}
        </div>
    );
}
