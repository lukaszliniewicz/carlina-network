import { decodeHtmlText } from '@/shared/utils/serverText';
import { __ } from '@/shared/i18n/wordpress';
import { toast } from '@/shared/feedback';
import React, { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import api from '@/api/client';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '../../../shared/components/Icon';
import { HeaderRow, IconButton } from '@/shared/components/ui';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { Group } from '@/types';
import { getCourses } from '@/api/lms';
import { buildActivitySharePayload, getShareableCourses } from '../utils/activitySharePayload';
import { idempotencyHeaders } from '../utils/activityCreateRequest';
import { publishKeyFor, type PublishKey } from '@/shared/drafts/publishKey';
import useModalDialog from '@/shared/components/ui/useModalDialog';

interface ShareModalProps {
    originalId: number;
    onClose: () => void;
}

export default function ShareModal({ originalId, onClose }: ShareModalProps) {
    const queryClient = useQueryClient();
    const [content, setContent] = useState('');
    const [destination, setDestination] = useState('profile');
    // A share that failed goes out again under the same key; changed text is a new share.
    const [publishKey, setPublishKey] = useState<PublishKey | null>(null);
    const userId = window.IARF_Settings?.user_id;

    const {
        data: groups = [],
        isLoading: isLoadingGroups,
        isError: groupsError,
        refetch: refetchGroups,
    } = useQuery({
        queryKey: ['my-groups', userId],
        queryFn: () =>
            api
                .get<Group[]>('buddypress/v1/groups', {
                    params: {
                        user_id: window.IARF_Settings?.user_id || 'me',
                        per_page: 100,
                        status: 'public,private,hidden',
                        populate_extras: true,
                    },
                })
                .then((res) => res.data),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const {
        data: courses = [],
        isLoading: isLoadingCourses,
        isError: coursesError,
        refetch: refetchCourses,
    } = useQuery({
        queryKey: ['courses', 'share-destinations', userId],
        queryFn: async () => {
            // Include managed drafts as well as accessible catalogue courses.
            const [catalogue, managed] = await Promise.all([
                getCourses({ fields: 'card' }),
                getCourses({ scope: 'instructor', fields: 'card' }),
            ]);
            return getShareableCourses([...catalogue, ...managed]);
        },
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const isCourseDestination = destination.startsWith('course:');
    const destinationAvailable =
        destination === 'profile' ||
        (destination.startsWith('group:') &&
            !groupsError &&
            groups.some((group) => destination === `group:${group.id}`)) ||
        (isCourseDestination &&
            !coursesError &&
            courses.some((course) => destination === `course:${course.id}`));

    const shareMutation = useMutation({
        mutationFn: async () => {
            if (!destinationAvailable)
                throw new Error(
                    __('Please select an available sharing destination.', 'iarf-network'),
                );
            const payload = buildActivitySharePayload(originalId, content, destination);
            const identity = publishKeyFor(JSON.stringify(payload), publishKey);
            if (identity !== publishKey) setPublishKey(identity);
            return api
                .post('iarf/v1/activity', payload, idempotencyHeaders(identity.key))
                .then((res) => res.data);
        },
        onSuccess: () => {
            // The sent share leaves no key behind: the same text shared again is a new share.
            setPublishKey(null);
            queryClient.invalidateQueries({ queryKey: ['activity'] });
            if (isCourseDestination) {
                queryClient.invalidateQueries({ queryKey: ['course-activity'] });
            }
            toast.success(
                isCourseDestination
                    ? __('Post shared to the course feed.', 'iarf-network')
                    : __('Post shared.', 'iarf-network'),
            );
            onClose();
        },
        onError: (error: unknown) => {
            toast.error(getApiErrorMessage(error, __('Failed to share post.', 'iarf-network')));
        },
    });

    const dialog = useModalDialog(onClose, { closeOnBackdrop: false });

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10060] flex items-center justify-center bg-black/40 backdrop-blur-sm p-4"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby="share-post-title"
                    className="bg-white rounded-xl shadow-xl w-full max-w-lg overflow-hidden flex flex-col max-h-full"
                >
                    <HeaderRow
                        size="sm"
                        className="p-4 border-b border-gray-100 bg-gray-50 shrink-0"
                        actions={
                            <IconButton
                                onClick={onClose}
                                className="text-gray-500 hover:text-gray-600"
                                variant="ghost"
                                size="sm"
                                icon="xmark"
                                aria-label={__('Close share dialog', 'iarf-network')}
                            />
                        }
                    >
                        <h3 id="share-post-title" className="font-bold text-gray-900">
                            {__('Share Post', 'iarf-network')}
                        </h3>
                    </HeaderRow>

                    <div className="p-4 overflow-y-auto shrink-0 flex flex-col gap-4">
                        <div>
                            <label
                                htmlFor="share-destination"
                                className="block text-sm font-bold text-gray-700 mb-1"
                            >
                                {__('Share To', 'iarf-network')}
                            </label>
                            <select
                                id="share-destination"
                                value={destination}
                                onChange={(e) => setDestination(e.target.value)}
                                className="w-full border border-gray-200 rounded-lg p-2 text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                                disabled={shareMutation.isPending}
                            >
                                <option value="profile">{__('My Profile', 'iarf-network')}</option>
                                <optgroup label={__('Groups', 'iarf-network')}>
                                    {isLoadingGroups && (
                                        <option disabled>
                                            {__('Loading groups...', 'iarf-network')}
                                        </option>
                                    )}
                                    {groups.map((group) => (
                                        <option key={group.id} value={`group:${group.id}`}>
                                            {decodeHtmlText(group.name)}
                                        </option>
                                    ))}
                                </optgroup>
                                <optgroup label={__('Course Feeds', 'iarf-network')}>
                                    {isLoadingCourses && (
                                        <option disabled>
                                            {__('Loading courses...', 'iarf-network')}
                                        </option>
                                    )}
                                    {!isLoadingCourses && !coursesError && courses.length === 0 && (
                                        <option disabled>
                                            {__('No available course feeds', 'iarf-network')}
                                        </option>
                                    )}
                                    {courses.map((course) => (
                                        <option key={course.id} value={`course:${course.id}`}>
                                            {course.title}
                                        </option>
                                    ))}
                                </optgroup>
                            </select>
                            {groupsError && (
                                <p role="alert" className="mt-2 text-sm text-red-700">
                                    {__('Could not load groups.', 'iarf-network')}{' '}
                                    <button
                                        type="button"
                                        className="underline"
                                        onClick={() => void refetchGroups()}
                                    >
                                        {__('Retry', 'iarf-network')}
                                    </button>
                                </p>
                            )}
                            {coursesError && (
                                <p role="alert" className="mt-2 text-sm text-red-700">
                                    {__('Could not load course feeds.', 'iarf-network')}{' '}
                                    <button
                                        type="button"
                                        className="underline"
                                        onClick={() => void refetchCourses()}
                                    >
                                        {__('Retry', 'iarf-network')}
                                    </button>
                                </p>
                            )}
                            {isCourseDestination && (
                                <p className="mt-2 text-sm text-gray-500">
                                    {__(
                                        'This share will appear in the course discussion, not the sitewide feed. Access restrictions on the original post still apply.',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                        </div>

                        <div>
                            <label
                                htmlFor="share-message"
                                className="block text-sm font-bold text-gray-700 mb-1"
                            >
                                {__('Message (Optional)', 'iarf-network')}
                            </label>
                            <textarea
                                id="share-message"
                                disabled={shareMutation.isPending}
                                value={content}
                                onChange={(e) => setContent(e.target.value)}
                                placeholder={__('Say something about this...', 'iarf-network')}
                                className="w-full border border-gray-200 rounded-lg p-3 text-sm min-h-[100px] resize-y focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none"
                            ></textarea>
                        </div>
                    </div>

                    <div className="p-4 border-t border-gray-100 bg-gray-50 flex justify-end gap-2 shrink-0">
                        <button
                            type="button"
                            onClick={onClose}
                            className="px-4 py-2 text-sm font-bold text-gray-600 hover:text-gray-800 transition-colors"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            onClick={() => shareMutation.mutate()}
                            disabled={shareMutation.isPending || !destinationAvailable}
                            className="px-5 py-2 text-sm font-bold bg-primary text-white rounded-lg hover:bg-blue-600 transition-colors disabled:opacity-50 flex items-center gap-2"
                        >
                            {shareMutation.isPending && (
                                <Icon name="spinner" className="animate-spin" />
                            )}
                            {__('Share Now', 'iarf-network')}
                        </button>
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
}
