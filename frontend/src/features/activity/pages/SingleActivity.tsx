import { __ } from '@/shared/i18n/wordpress';
import useActivityTranslationLanguage from '@/features/activity/hooks/useActivityTranslationLanguage';
import React, { useEffect } from 'react';
import { useParams, useNavigate } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import api, { getActivityContext } from '@/api';
import useHighlightScroll from '@/features/activity/hooks/useHighlightScroll';
import ActivityItem from '../components/ActivityItem';
import Icon from '../../../shared/components/Icon';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { usePageTitle } from '@/shared/navigation/usePageTitle';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

export default function SingleActivity() {
    const translationLanguage = useActivityTranslationLanguage();
    const { activityId } = useParams();
    const navigate = useNavigate();

    const { data: context, isLoading: isContextLoading } = useQuery({
        queryKey: ['single-activity-context', activityId],
        queryFn: () => getActivityContext(Number(activityId)),
        enabled: !!activityId,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    usePageTitle(context?.topic_title);

    const shouldRedirectToGroup = !!(
        context &&
        context.component === 'groups' &&
        context.group_slug &&
        context.topic_title &&
        context.can_view
    );

    useEffect(() => {
        if (!shouldRedirectToGroup) return;

        const params = new URLSearchParams();
        params.set('topic', context.topic_title);
        if (context.root_id) params.set('root', String(context.root_id));
        if (activityId) params.set('highlight', String(activityId));

        navigate(`${ROOT}/groups/${context.group_slug}?${params.toString()}`, { replace: true });
    }, [shouldRedirectToGroup, context, activityId, navigate]);

    const {
        data: activity,
        isLoading,
        isError,
    } = useQuery({
        queryKey: ['single-activity', activityId, translationLanguage],
        queryFn: async () => {
            // 1. Fetch the requested item to check type/parent
            try {
                const checkRes = await api.get(`buddypress/v1/activity/${activityId}`, {
                    params: { translation_language: translationLanguage },
                });
                let checkItem = checkRes.data;

                // Handle array response if API returns list
                if (Array.isArray(checkItem)) {
                    checkItem = checkItem.length > 0 ? checkItem[0] : null;
                }

                if (!checkItem || !checkItem.id) throw new Error('Activity not found');

                let rootId = checkItem.id;
                if (checkItem.type === 'activity_comment' && checkItem.primary_item_id) {
                    rootId = checkItem.primary_item_id;
                }

                // 2. Fetch Root with full thread
                const listRes = await api.get('buddypress/v1/activity', {
                    params: {
                        translation_language: translationLanguage,
                        include: rootId,
                        display_comments: 'threaded',
                    },
                });

                const rootItem = listRes.data && listRes.data.length > 0 ? listRes.data[0] : null;
                if (rootItem) {
                    // Attach highlight info for UI
                    return { ...rootItem, highlightId: Number(activityId) };
                }
                return null;
            } catch (err) {
                throw err;
            }
        },
        enabled: !!activityId && !isContextLoading && !shouldRedirectToGroup,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    useHighlightScroll(activity?.highlightId, !!activity);

    if (shouldRedirectToGroup)
        return (
            <div className="p-12 text-center text-muted">
                <Icon name="spinner" className="animate-spin" />{' '}
                {__('Redirecting...', 'iarf-network')}
            </div>
        );
    if (context?.component === 'groups' && context?.can_view === false)
        return (
            <div className="p-12 text-center text-red-500">
                {__('You do not have access to this discussion.', 'iarf-network')}
            </div>
        );
    if (isContextLoading || isLoading)
        return (
            <div className="p-12 text-center text-muted">
                <Icon name="spinner" className="animate-spin" /> {__('Loading...', 'iarf-network')}
            </div>
        );
    if (isError || !activity)
        return (
            <div className="p-12 text-center text-red-500">
                {__("Activity not found or you don't have permission to view it.", 'iarf-network')}
            </div>
        );

    return (
        <div className="max-w-[800px] mx-auto pb-12">
            <div className="mb-6">
                <button
                    onClick={() =>
                        window.history.length > 1 ? navigate(-1) : navigate(`${ROOT}/activity`)
                    }
                    className="text-gray-500 hover:text-primary flex items-center gap-2 font-bold text-sm"
                >
                    <Icon name="arrow-left" /> {__('Back', 'iarf-network')}
                </button>
            </div>

            <ActivityItem
                item={activity}
                invalidationKey={['single-activity', activityId, translationLanguage]}
                showGroupInfo={true}
            />
        </div>
    );
}
