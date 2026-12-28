/** Addresses and anchors shared by the four Settings tabs. */
export const SETTINGS_TABS = ['account', 'notifications', 'preferences', 'privacy'] as const;
export type SettingsTab = (typeof SETTINGS_TABS)[number];

/** The devices list on the Notifications tab, which the push note scrolls to. */
export const PUSH_DEVICES_SECTION_ID = 'settings-push-devices';

/** Account lives at the bare settings address, which emails already carry. */
export const settingsTabPath = (memberRoot: string, tab: SettingsTab): string =>
    tab === 'account' ? `${memberRoot}/settings` : `${memberRoot}/settings/${tab}`;

export const settingsTabFromPath = (pathname: string): SettingsTab => {
    const segment = pathname.replace(/\/+$/, '').split('/settings/')[1]?.split('/')[0] ?? '';
    return (SETTINGS_TABS as readonly string[]).includes(segment)
        ? (segment as SettingsTab)
        : 'account';
};
