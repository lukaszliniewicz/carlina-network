import { lazy, Suspense, type ComponentType } from 'react';
import { Navigate, useLocation, useNavigate, useOutletContext, useParams } from 'react-router';
import ResponsiveSelectionBar from '@/shared/components/ResponsiveSelectionBar';
import Heading from '@/shared/components/ui/Heading';
import { __ } from '@/shared/i18n/wordpress';
import { settings, type MemberOutletContext } from './memberModels';
import { PrivacyDataSection } from './PrivacyDataSection';
import { settingsTabFromPath, settingsTabPath, type SettingsTab } from './settingsSections';
import './settings.css';

// Each tab is its own chunk and loads its data only when opened.
const tabModule = () => import('./MemberSettingsTabs');
const tabPanels: Record<SettingsTab, ComponentType> = {
    account: lazy(() => tabModule().then((module) => ({ default: module.AccountSettings }))),
    notifications: lazy(() =>
        import('./MemberNotificationSettings').then((module) => ({
            default: module.NotificationSettings,
        })),
    ),
    preferences: lazy(() => tabModule().then((module) => ({ default: module.PreferenceSettings }))),
    privacy: lazy(() => tabModule().then((module) => ({ default: module.PrivacySettings }))),
};

export function PrivacySelfService() {
    return (
        <div className="iarf-notify iarf-settings py-4">
            <div className="iarf-settings-header">
                <Heading as="h1" size="section" weight="bold">
                    {__('Privacy and personal data', 'iarf-network')}
                </Heading>
                <p className="iarf-notify-intro">
                    {__(
                        'You can use these even while your account is awaiting approval or restricted.',
                        'iarf-network',
                    )}
                </p>
            </div>
            <PrivacyDataSection />
        </div>
    );
}

const tabLabels = (): Record<SettingsTab, string> => ({
    account: __('Account', 'iarf-network'),
    notifications: __('Notifications', 'iarf-network'),
    preferences: __('Preferences', 'iarf-network'),
    privacy: __('Privacy and data', 'iarf-network'),
});

/**
 * Settings: one page width and heading scale, four tabs with their own addresses
 * (Account keeps the bare /settings address that emails already carry). Only the
 * member's own profile has Settings.
 */
export function MemberSettings() {
    const context = useOutletContext<MemberOutletContext>();
    const { slug } = useParams();
    const location = useLocation();
    const navigate = useNavigate();
    if (!context.isOwnProfile) return null;

    const memberRoot = `${settings.app_root || '/network'}/members/${slug || ''}`;
    const active = settingsTabFromPath(location.pathname);
    // An unknown settings address opens Account rather than an empty page.
    if (location.pathname.replace(/\/+$/, '') !== settingsTabPath(memberRoot, active))
        return (
            <Navigate
                to={`${settingsTabPath(memberRoot, active)}${location.search}${location.hash}`}
                replace
            />
        );

    const labels = tabLabels();
    const items = (Object.keys(labels) as SettingsTab[]).map((tab) => ({
        id: tab,
        label: labels[tab],
        onSelect: () => navigate(settingsTabPath(memberRoot, tab)),
    }));
    const Panel = tabPanels[active];

    return (
        <div className="iarf-notify iarf-settings animate-fade-in">
            <div className="iarf-settings-header">
                <Heading as="h2" size="section" weight="bold">
                    {__('Settings', 'iarf-network')}
                </Heading>
            </div>
            <div className="iarf-settings-tabs">
                <ResponsiveSelectionBar
                    items={items}
                    activeId={active}
                    ariaLabel={__('Settings sections', 'iarf-network')}
                    moreLabel={__('More', 'iarf-network')}
                />
            </div>
            <Suspense
                fallback={
                    <p className="iarf-notify-intro" role="status">
                        {__('Loading settings…', 'iarf-network')}
                    </p>
                }
            >
                <Panel />
            </Suspense>
        </div>
    );
}
