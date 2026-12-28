import { useState } from 'react';
import { mountFeedbackSystem } from '../../src/shared/feedback';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import '../../src/shared/appearance/appearance.css';
import '../../src/index.css';
import { AppearanceProvider } from '../../src/shared/appearance/AppearanceContext';
import ActivityCardFactory from '../../src/shared/components/ActivityCardFactory';
import { MeetingFormModal } from '../../src/features/groups/components/meetings/MeetingFormModal';
import { MeetingDetailModal } from '../../src/features/groups/components/meetings/MeetingDetailModal';
import { CreatePrivateMeetingModal } from '../../src/features/directory/components/member-tabs/MemberMeetings';
import type { GroupMeeting } from '../../src/api';
import type { Group } from '../../src/types';

// WordPress supplies this singleton in production; this fixture uses English only.
Object.assign(window, {
    wp: {
        i18n: {
            __: (text: string) => text,
            _x: (text: string) => text,
            _n: (single: string, plural: string, count: number) => (count === 1 ? single : plural),
            _nx: (single: string, plural: string, count: number) => (count === 1 ? single : plural),
            sprintf: (format: string, ...args: unknown[]) => {
                let index = 0;
                return format.replace(/%(?:(\d+)\$)?[sd]/g, (_match, position?: string) =>
                    String(position ? args[Number(position) - 1] : args[index++]),
                );
            },
        },
    },
});

const group: Group = {
    id: 9,
    name: 'European Chapters',
    slug: 'european-chapters',
    status: 'public',
};
const meeting: GroupMeeting = {
    id: 72,
    group_id: 9,
    type_id: 1,
    type_name: 'Working meeting',
    title: 'Regional coordinators working meeting',
    description: '<p>Agree the autumn programme and assign facilitation roles.</p>',
    start_at: '2027-09-03T08:30:00Z',
    timezone: 'Europe/Warsaw',
    duration_minutes: 60,
    status: 'scheduled',
    zoom_created: false,
    storage_provider: 'local',
    export_to_calendar: false,
    calendar_audience: 'network_members',
    share_zoom_with_calendar: false,
    notify_all: false,
    publish_activity: true,
    can_manage: true,
    artifacts: [],
};
const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, staleTime: Infinity } },
});
const activityMeeting: GroupMeeting = {
    ...meeting,
    type_color: '#246fbd',
    zoom_join_url: 'https://example.test/join',
    artifacts: [
        {
            id: 81,
            meeting_id: 72,
            group_id: 9,
            kind: 'agenda',
            title: 'Agenda for the regional coordinators working meeting',
            provider: 'gdrive',
            url: 'https://docs.google.com/document/d/synthetic-agenda/edit',
            shared_with_calendar: false,
            sort_order: 0,
        },
        {
            id: 82,
            meeting_id: 72,
            group_id: 9,
            kind: 'substantive',
            title: 'Background material',
            provider: 'external',
            url: 'https://example.test/background',
            shared_with_calendar: false,
            sort_order: 1,
        },
        {
            id: 83,
            meeting_id: 72,
            group_id: 9,
            kind: 'minutes',
            title: 'Previous meeting minutes',
            provider: 'local',
            download_url: '/wp-json/iarf/v1/synthetic-download/83',
            shared_with_calendar: false,
            sort_order: 2,
        },
        {
            id: 84,
            meeting_id: 72,
            group_id: 9,
            kind: 'other',
            title: 'Pending document',
            provider: 'local',
            shared_with_calendar: false,
            sort_order: 3,
        },
    ],
};
queryClient.setQueryData(['group-settings', 9], { gdrive_folders: [], meeting_types: [] });
queryClient.setQueryData(['cal-categories'], []);
queryClient.setQueryData(['meeting-participants', 9, 72], []);
const owner = document.getElementById('root')!;
function Harness() {
    const [modal, setModal] = useState<'create' | 'detail' | 'private' | null>(null);
    const [pollState, setPollState] = useState<'open' | 'called' | null>(() => {
        const value = new URLSearchParams(window.location.search).get('poll');
        return value === 'open' || value === 'called' ? value : null;
    });
    const fixtureParams = new URLSearchParams(window.location.search);
    const completion = fixtureParams.get('completion');
    const canManage = fixtureParams.get('access') !== 'member';
    const calledPollId =
        completion === 'needs_attention'
            ? 92
            : completion === 'completed'
              ? 93
              : completion === 'not_requested'
                ? 94
                : 91;
    return (
        <>
            <nav
                aria-label="Appearance fixture"
                style={{
                    position: 'fixed',
                    top: 0,
                    left: 0,
                    fontSize: 10,
                    zIndex: 12000,
                    background: '#fff',
                    color: '#111',
                    padding: 8,
                }}
            >
                <button onClick={() => window.IARFAppearanceV1?.setPreference('light')}>
                    Light fixture
                </button>{' '}
                <button onClick={() => window.IARFAppearanceV1?.setPreference('dark')}>
                    Dark fixture
                </button>
            </nav>
            <main
                style={{
                    padding: 32,
                    minHeight: '100vh',
                    background: 'var(--iarf-appearance-canvas)',
                    color: 'var(--iarf-appearance-text)',
                }}
            >
                <h1>Meeting appearance</h1>
                <button onClick={() => setModal('create')}>Create group meeting</button>{' '}
                <button onClick={() => setModal('detail')}>View group meeting</button>{' '}
                <button onClick={() => setModal('private')}>Create private meeting</button>
                <button onClick={() => setPollState('open')}>View open scheduling poll</button>{' '}
                <button onClick={() => setPollState('called')}>
                    View confirmed scheduling poll
                </button>
                <section aria-label="Meeting activity">
                    <ActivityCardFactory
                        activity={{
                            id: 91,
                            user_id: 7,
                            type: 'new_group_meeting',
                            action: 'Scheduled a group meeting',
                            content: '',
                            date: '2027-08-25T08:00:00Z',
                            group_slug: group.slug,
                            meeting: activityMeeting,
                        }}
                    />
                </section>
                {modal === 'create' && (
                    <MeetingFormModal group={group} types={[]} onClose={() => setModal(null)} />
                )}
                {modal === 'detail' && (
                    <MeetingDetailModal
                        group={group}
                        meeting={meeting}
                        displayTimezone="Europe/Warsaw"
                        isLoading={false}
                        canManage
                        types={[]}
                        onClose={() => setModal(null)}
                        onDelete={() => undefined}
                    />
                )}
                {modal === 'private' && (
                    <CreatePrivateMeetingModal onClose={() => setModal(null)} />
                )}
                {pollState && (
                    <MeetingDetailModal
                        group={group}
                        meeting={{
                            ...meeting,
                            title: 'Garden committee meeting (November/December 2026)',
                            scheduling_poll_id: pollState === 'open' ? 90 : calledPollId,
                            start_at: pollState === 'open' ? '' : '2026-11-25T12:30:00Z',
                            status: pollState === 'open' ? 'polling' : 'scheduled',
                            duration_minutes: 90,
                            timezone: 'UTC',
                        }}
                        initialTab="scheduling"
                        displayTimezone="Europe/Warsaw"
                        isLoading={false}
                        canManage={canManage}
                        types={[]}
                        onClose={() => setPollState(null)}
                        onDelete={() => undefined}
                    />
                )}
            </main>
        </>
    );
}
mountFeedbackSystem();
createRoot(owner).render(
    <AppearanceProvider owner={owner}>
        <QueryClientProvider client={queryClient}>
            <MemoryRouter>
                <Harness />
            </MemoryRouter>
        </QueryClientProvider>
    </AppearanceProvider>,
);
