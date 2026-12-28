import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { EmailSubscriptionCategory, NotificationPreferences } from '../../src/api/common';
import client from '../../src/api/client';
import { MemberEmailSubscriptions } from '../../src/features/directory/components/member-tabs/MemberEmailSubscriptions';
import '../../src/index.css';
import '../../src/shared/appearance/appearance.css';

const params = new URLSearchParams(location.search);
const initialStatus = params.get('status') || 'C';
const available = !params.has('unavailable');
function category(label: string, enabled = true): EmailSubscriptionCategory {
    return {
        label,
        description: `${label} emails.`,
        optional: true,
        mandatory: false,
        configurable: true,
        enabled,
        effective_enabled: enabled,
        source: 'preference',
        reason: 'enabled',
        preference_key: null,
        manage_url: '',
    };
}
const newsletter = category('Receive the IARF newsletter', ['C', 'S'].includes(initialStatus));
newsletter.effective_enabled = initialStatus === 'C';
newsletter.configurable = available && !['B', 'P'].includes(initialStatus);
newsletter.protected = ['B', 'P'].includes(initialStatus);
newsletter.source = available ? 'provider' : 'unavailable';
newsletter.reason = !available
    ? 'provider_unavailable'
    : initialStatus === 'S'
      ? 'confirmation_pending'
      : initialStatus === 'P'
        ? 'complained'
        : initialStatus === 'B'
          ? 'bounced'
          : initialStatus === 'U'
            ? 'unsubscribed'
            : 'confirmed';
const preferences: NotificationPreferences = {
    schema_version: 1,
    email_frequency: 'immediate',
    push_enabled: true,
    in_app_enabled: true,
    network_digest_frequency: 'weekly',
    comment_view_mode: 'flat',
    messages: { email_frequency: 'immediate', push_enabled: true },
    scheduling_poll_organizer: { email_enabled: true, push_enabled: true, in_app_enabled: true },
    groups: {},
    courses: {},
    email_subscriptions: {
        schema_version: 1,
        suppression_available: true,
        global_optional: category('All optional email', !params.has('paused')),
        streams: {
            conversation: category('Conversation'),
            activity: category('Activity'),
            reminder: category('Reminders'),
            scheduling_poll: category('Scheduling polls'),
            digest: category('Network digest'),
            calendar_subscription: category('Calendar announcements'),
            newsletter,
            ...Object.fromEntries(
                ['account', 'security', 'operational_roster'].map((stream) => [
                    stream,
                    {
                        ...category(
                            {
                                account: 'Account messages',
                                security: 'Security messages',
                                operational_roster: 'Operational roster notices',
                            }[stream] || stream,
                        ),
                        optional: false,
                        mandatory: true,
                        configurable: false,
                    },
                ]),
            ),
        },
    },
};
client.defaults.adapter = async (config) => {
    if (config.url !== 'iarf/v1/members/me/notifications')
        throw new Error('Unexpected fixture request');
    if (config.method === 'post') {
        const patch = JSON.parse(config.data);
        const email = patch.email_subscriptions;
        if (typeof email?.global_optional === 'boolean') {
            preferences.email_subscriptions!.global_optional.enabled = email.global_optional;
            preferences.email_subscriptions!.global_optional.effective_enabled =
                email.global_optional;
        }
        if (typeof email?.streams?.newsletter === 'boolean') {
            newsletter.enabled = email.streams.newsletter;
            newsletter.effective_enabled = newsletter.enabled;
            newsletter.reason = newsletter.enabled ? 'confirmed' : 'unsubscribed';
        }
        document.dispatchEvent(
            new CustomEvent('newsletter-settings-preview-save', { detail: patch }),
        );
    }
    return {
        data: structuredClone(preferences),
        status: 200,
        statusText: 'OK',
        headers: {},
        config,
    };
};
function SettingsPreview() {
    const [patches, setPatches] = useState<unknown[]>([]);
    useEffect(() => {
        const record = (event: Event) =>
            setPatches((previous) => [...previous, (event as CustomEvent).detail]);
        document.addEventListener('newsletter-settings-preview-save', record);
        return () => document.removeEventListener('newsletter-settings-preview-save', record);
    }, []);
    return (
        <div className="min-h-screen bg-gray-50 px-4 py-8">
            <main className="mx-auto max-w-5xl">
                <div className="mb-6 rounded-lg bg-blue-50 p-3 text-sm text-gray-700">
                    Local preview: an existing newsletter subscription is shown. Changes stay in
                    this fixture.
                </div>
                <MemberEmailSubscriptions />
                <output data-testid="saved-patches" className="block whitespace-pre-wrap text-xs">
                    {JSON.stringify(patches, null, 2)}
                </output>
            </main>
        </div>
    );
}
createRoot(document.getElementById('root')!).render(
    <QueryClientProvider client={new QueryClient()}>
        <SettingsPreview />
    </QueryClientProvider>,
);
