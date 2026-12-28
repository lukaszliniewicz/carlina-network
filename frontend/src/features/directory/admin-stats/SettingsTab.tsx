import ExcludedUsers from './ExcludedUsers';
import NotificationDefaults from './NotificationDefaults';
import PurgeAnalytics from './PurgeAnalytics';
import RetentionForm from './RetentionForm';

export default function SettingsTab() {
    return (
        <div className="analytics-settings animate-fade-in">
            <RetentionForm />
            <ExcludedUsers />
            <NotificationDefaults />
            <PurgeAnalytics />
        </div>
    );
}
