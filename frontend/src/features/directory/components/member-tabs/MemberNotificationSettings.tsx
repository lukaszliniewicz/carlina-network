import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import api, { getCourses, getNotificationPrefs } from '@/api';
import type { Course, Group } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { settings } from './memberModels';
import { MemberEmailSubscriptions } from './MemberEmailSubscriptions';
import { NotificationTopics } from './NotificationTopics';
import { SwitchRow } from './NotificationSettingsControls';
import { useMailStepDone } from './useMailStepDone';
import { useNotificationPreferencesCommand } from './useNotificationPreferencesCommand';
import { PushDevicesSection } from './PushDevicesSection';
import { SettingsTabIntro } from './SettingsSaveStatus';
import './settings.css';
import './notificationSettings.css';

/** The Notifications tab: what reaches the member, summary email, and push devices. */
export function NotificationSettings() {
    useMailStepDone();
    const {
        data: preferences,
        isLoading,
        refetch,
    } = useQuery({
        queryKey: ['notification-prefs'],
        queryFn: () => getNotificationPrefs(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const { data: myCourses } = useQuery({
        queryKey: ['member-courses-simple'],
        queryFn: () => getCourses({ scope: 'mine', fields: 'card' }).catch((): Course[] => []),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const { data: myInstructorCourses } = useQuery({
        queryKey: ['member-instructor-courses-simple'],
        queryFn: () =>
            getCourses({ scope: 'instructor', fields: 'card' }).catch((): Course[] => []),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const { data: myGroups } = useQuery({
        queryKey: ['member-groups-simple'],
        queryFn: () =>
            api
                .get<Group[]>('buddypress/v1/groups', {
                    params: {
                        user_id: settings.user_id,
                        per_page: 50,
                        status: 'public,private,hidden',
                    },
                })
                .then((response) => response.data),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const courses = useMemo<Course[]>(() => {
        const seen = new Set<number>();
        return [...(myCourses || []), ...(myInstructorCourses || [])].filter((course) => {
            if (seen.has(course.id)) return false;
            seen.add(course.id);
            return true;
        });
    }, [myCourses, myInstructorCourses]);
    const command = useNotificationPreferencesCommand();

    if (isLoading)
        return (
            <div className="iarf-notify-body" role="status">
                <Icon name="spinner" className="animate-spin text-2xl" aria-hidden="true" />
                <span className="sr-only">
                    {__('Loading notification settings…', 'iarf-network')}
                </span>
            </div>
        );

    if (!preferences)
        return (
            <div className="iarf-notify-body">
                <p role="alert" className="iarf-notify-intro">
                    {__('Could not load notification preferences.', 'iarf-network')}
                </p>
                <div className="iarf-notify-push__actions">
                    <button
                        type="button"
                        className="iarf-settings-button"
                        onClick={() => void refetch()}
                    >
                        {__('Retry preferences', 'iarf-network')}
                    </button>
                </div>
            </div>
        );

    return (
        <div className="iarf-notify-body">
            <SettingsTabIntro
                text={__(
                    'Choose what reaches you and where. Changes are saved as you make them.',
                    'iarf-network',
                )}
                status={command.status}
            />
            <fieldset aria-busy={command.isPending} className="iarf-notify-body">
                <SwitchRow
                    id="notify-message-text"
                    title={__('Show the text of messages in e-mails and alerts', 'iarf-network')}
                    description={__(
                        'When off, e-mails and alerts say who wrote to you and link to the conversation, without the words. Digests follow the same choice.',
                        'iarf-network',
                    )}
                    checked={preferences.privacy?.show_message_text ?? true}
                    onChange={(value) => command.mutate({ privacy: { show_message_text: value } })}
                />
                <NotificationTopics
                    preferences={preferences}
                    command={command}
                    groups={myGroups || []}
                    courses={courses}
                />

                <MemberEmailSubscriptions preferences={preferences} command={command} />
            </fieldset>
            <PushDevicesSection />
        </div>
    );
}
