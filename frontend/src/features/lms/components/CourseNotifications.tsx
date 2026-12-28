import { toast } from '@/shared/feedback';
import React from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
    getNotificationPrefs,
    updateNotificationPrefs,
    type CourseNotificationFrequency,
} from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { __, _x } from '@/shared/i18n/wordpress';
import LoadFailed from '@/shared/components/ui/LoadFailed';

interface CourseNotificationsProps {
    courseId: number;
}

const CourseNotifications = ({ courseId }: CourseNotificationsProps) => {
    const queryClient = useQueryClient();
    const prefsQuery = useQuery({
        queryKey: ['notification-prefs'],
        queryFn: () => getNotificationPrefs(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const prefs = prefsQuery.data;

    const mutation = useMutation({
        mutationFn: (value: CourseNotificationFrequency) =>
            updateNotificationPrefs({ courses: { [courseId]: value } }),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['notification-prefs'] });
        },
        onError: () => toast.error(__('Failed to save.', 'iarf-network')),
    });
    const headingId = React.useId();

    if (prefsQuery.isLoading)
        return (
            <div className="p-8 text-center text-muted">
                {__('Loading preferences...', 'iarf-network')}
            </div>
        );

    // Without the saved choice the cards would show a default as if it were the member's own.
    if (prefsQuery.isError)
        return (
            <LoadFailed
                query={prefsQuery}
                message={__('Your notification preferences could not be loaded.', 'iarf-network')}
            />
        );

    const current = prefs?.courses?.[courseId] || 'all_posts';

    return (
        <div className="animate-fade-in tour-notifications-area">
            <h2 id={headingId} className="text-2xl font-heading font-bold text-gray-800 mb-2">
                {__('Notification Preferences', 'iarf-network')}
            </h2>
            <p className="text-gray-500 mb-8">
                {__('Manage how you receive updates for this course.', 'iarf-network')}
            </p>

            {/* The six choices as cards across the tab's width; one radio group. */}
            <div
                role="radiogroup"
                aria-labelledby={headingId}
                className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
            >
                {(
                    [
                        {
                            val: 'all_posts',
                            title: _x('Every post, right away', 'course email', 'iarf-network'),
                            desc: __(
                                'Receive instant emails for all new discussions, replies, and announcements.',
                                'iarf-network',
                            ),
                        },
                        {
                            val: 'announcements',
                            title: _x(
                                'Announcements only, right away',
                                'course email',
                                'iarf-network',
                            ),
                            desc: __(
                                'Only receive instant emails for important updates from the instructor.',
                                'iarf-network',
                            ),
                        },
                        {
                            val: 'daily',
                            title: _x('Daily summary', 'email frequency', 'iarf-network'),
                            desc: __(
                                "Gather this course's activity into your daily summary email.",
                                'iarf-network',
                            ),
                        },
                        {
                            val: 'threedays',
                            title: _x('Summary every 3 days', 'email frequency', 'iarf-network'),
                            desc: __(
                                "Gather this course's activity into a summary email every 3 days.",
                                'iarf-network',
                            ),
                        },
                        {
                            val: 'weekly',
                            title: _x('Weekly summary', 'email frequency', 'iarf-network'),
                            desc: __(
                                "Gather this course's activity into your weekly summary email.",
                                'iarf-network',
                            ),
                        },
                        {
                            val: 'none',
                            title: __('Off', 'iarf-network'),
                            desc: __('Do not send any emails for this course.', 'iarf-network'),
                        },
                    ] satisfies Array<{
                        val: CourseNotificationFrequency;
                        title: string;
                        desc: string;
                    }>
                ).map((opt) => (
                    <label
                        key={opt.val}
                        className={`flex cursor-pointer items-start gap-4 rounded-xl border p-5 shadow-sm transition-colors ${current === opt.val ? 'border-primary bg-blue-50/50' : 'border-gray-200 bg-white hover:bg-gray-50'}`}
                    >
                        <div className="pt-1">
                            <input
                                type="radio"
                                name={`course-notifications-${courseId}`}
                                value={opt.val}
                                checked={current === opt.val}
                                onChange={() => mutation.mutate(opt.val)}
                                className="w-5 h-5 text-primary border-gray-300 focus:ring-primary"
                            />
                        </div>
                        <div>
                            <div className="font-bold text-gray-900 mb-1">{opt.title}</div>
                            <div className="text-sm text-gray-500">{opt.desc}</div>
                        </div>
                    </label>
                ))}
            </div>
        </div>
    );
};

export default CourseNotifications;
