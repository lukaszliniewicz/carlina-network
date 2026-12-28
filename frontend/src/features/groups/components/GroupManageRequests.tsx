import { confirmDialog, toast } from '@/shared/feedback';
import React from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getGroupRequests, approveGroupRequest, rejectGroupRequest } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { getApiErrorMessage } from '@/shared/utils/errors';

interface GroupManageRequestsProps {
    groupId: number;
}

export default function GroupManageRequests({ groupId }: GroupManageRequestsProps) {
    const queryClient = useQueryClient();

    const { data: requests, isLoading } = useQuery({
        queryKey: ['group-requests', groupId],
        queryFn: () => getGroupRequests(groupId),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });

    const approveMutation = useMutation({
        mutationFn: (requestId: number) => approveGroupRequest(requestId),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-requests', groupId] });
            // Also invalidate members list just in case
            queryClient.invalidateQueries({ queryKey: ['group-members', groupId] });
            toast.success(__('Member approved.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to approve', 'iarf-network'))),
    });

    const rejectMutation = useMutation({
        mutationFn: (requestId: number) => rejectGroupRequest(requestId),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-requests', groupId] });
            toast.success(__('Request rejected.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to reject', 'iarf-network'))),
    });

    if (isLoading) return <div>{__('Loading requests...', 'iarf-network')}</div>;

    if (!requests || requests.length === 0) {
        return (
            <div className="bg-white p-6 rounded-xl border border-border">
                <h3 className="text-lg font-bold text-primary mb-2">
                    {__('Membership Requests', 'iarf-network')}
                </h3>
                <p className="text-muted text-sm">{__('No pending requests.', 'iarf-network')}</p>
            </div>
        );
    }

    return (
        <div className="bg-white p-6 rounded-xl border border-border">
            <h3 className="text-lg font-bold text-primary mb-4">
                {__('Membership Requests', 'iarf-network')}{' '}
                <span className="font-normal text-muted">({requests.length})</span>
            </h3>
            <div className="space-y-4">
                {requests.map((req) => (
                    <div
                        key={req.id}
                        className="flex flex-col sm:flex-row justify-between items-center gap-4 p-4 bg-gray-50 rounded-lg border border-gray-100"
                    >
                        <div className="flex items-center gap-3">
                            {req.user_avatar?.full && (
                                <img
                                    loading="lazy"
                                    decoding="async"
                                    src={req.user_avatar.full}
                                    alt=""
                                    className="w-10 h-10 rounded-full bg-white border border-gray-200"
                                />
                            )}
                            <div>
                                <div className="font-bold text-gray-800">
                                    {req.user_name ||
                                        sprintf(__('User %d', 'iarf-network'), req.user_id)}
                                </div>
                                {req.date_modified && (
                                    <div className="text-xs text-gray-500">
                                        {sprintf(
                                            __('Requested: %s', 'iarf-network'),
                                            new Date(req.date_modified).toLocaleDateString(
                                                displayLocale(),
                                            ),
                                        )}
                                    </div>
                                )}
                                {req.message?.raw?.trim() && (
                                    <div className="text-xs text-gray-600 mt-1 italic">
                                        "{req.message.raw}"
                                    </div>
                                )}
                            </div>
                        </div>
                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={async () => {
                                    if (
                                        await confirmDialog({
                                            message: __('Reject this request?', 'iarf-network'),
                                            confirmLabel: __('Reject', 'iarf-network'),
                                            tone: 'danger',
                                        })
                                    )
                                        rejectMutation.mutate(req.id);
                                }}
                                className="px-3 py-1.5 text-xs font-bold text-red-600 hover:bg-red-50 border border-transparent hover:border-red-100 rounded transition-colors"
                                disabled={rejectMutation.isPending}
                            >
                                {__('Reject', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                onClick={() => approveMutation.mutate(req.id)}
                                className="px-4 py-1.5 text-xs font-bold text-white bg-green-600 hover:bg-green-700 rounded shadow-sm transition-colors"
                                disabled={approveMutation.isPending}
                            >
                                {__('Approve', 'iarf-network')}
                            </button>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}
