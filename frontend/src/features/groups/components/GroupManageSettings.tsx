import { decodeHtmlText } from '@/shared/utils/serverText';
import { confirmDialog, toast } from '@/shared/feedback';
import React, { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { useForm, useWatch } from 'react-hook-form';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    approveGroupParent,
    getGroupParentOptions,
    getGroupSettings,
    rejectGroupParent,
    removeGroupParent,
    requestGroupParent,
    updateGroupSettings,
    uploadGroupAvatar,
    type GroupSettingsUpdate,
    type GroupStatus,
} from '@/api';
import { HEIC_ACCEPT } from '@/shared/utils/heic';
import Heading from '@/shared/components/ui/Heading';
import Icon from '../../../shared/components/Icon';
import type { Group } from '@/types';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { ErrorState } from '../contacts/contactUi';
import { changedSettingsPayload } from './groupSettingsPayload';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';

interface GroupManageSettingsProps {
    group: Group;
}

const relationshipStatusLabel = (value: string): string => {
    switch (value) {
        case 'active':
            return _x('active', 'group relationship status', 'iarf-network');
        case 'pending':
            return _x('pending', 'group relationship status', 'iarf-network');
        default:
            return value;
    }
};

interface GroupSettingsFormValues {
    name: string;
    description: string;
    status: GroupStatus;
    features: Record<string, boolean>;
    task_settings?: {
        feed_widget_enabled: boolean;
        preview_count: 3 | 5 | 8;
    };
}

// A higher number is a group more people can see; a change to a higher one is asked about first.
const openness: Record<string, number> = { hidden: 0, private: 1, public: 2 };

export default function GroupManageSettings({ group }: GroupManageSettingsProps) {
    const fieldId = useId();
    const queryClient = useQueryClient();
    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const [uploading, setUploading] = useState(false);
    const [selectedParentId, setSelectedParentId] = useState('');

    // Fetch detailed settings (includes feature toggles)
    const {
        data: settings,
        isLoading,
        error,
        refetch,
    } = useQuery({
        queryKey: ['group-settings', group.id],
        queryFn: () => getGroupSettings(group.id),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const { data: parentOptions = [] } = useQuery({
        queryKey: ['group-parent-options', group.id],
        queryFn: () => getGroupParentOptions(group.id),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const incomingParentRequests = settings?.hierarchy?.incoming_parent_requests || [];
    const subgroups = settings?.hierarchy?.subgroups || [];

    const initialDescription =
        typeof group.description === 'string'
            ? group.description
            : group.description?.raw || group.description?.rendered || '';
    const {
        register,
        handleSubmit,
        reset,
        control,
        formState: { isSubmitting, isDirty, dirtyFields },
    } = useForm<GroupSettingsFormValues>({
        defaultValues: {
            name: decodeHtmlText(group.name),
            description: initialDescription,
            status: group.status as GroupStatus,
            features: {},
            task_settings: {
                feed_widget_enabled: true,
                preview_count: 3,
            },
        },
    });
    useUnsavedWork(isDirty);
    const isDirtyRef = useRef(isDirty);
    useLayoutEffect(() => {
        isDirtyRef.current = isDirty;
    }, [isDirty]);
    const tasksEnabled = useWatch({ control, name: 'features.tasks' });

    // Populate form when settings load. A later read never replaces edits that are not saved.
    useEffect(() => {
        if (settings && !isDirtyRef.current) {
            const featureValues: Record<string, boolean> = {};
            settings.features.forEach((feature) => {
                featureValues[feature.id] = feature.value;
            });

            reset({
                name: settings.name,
                description: settings.description,
                status: settings.status,
                features: featureValues,
                task_settings: settings.task_settings || undefined,
            });
        }
    }, [settings, reset]);

    const mutation = useMutation({
        mutationFn: (data: GroupSettingsUpdate) => updateGroupSettings(group.id, data),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['groups'] });
            queryClient.invalidateQueries({ queryKey: ['group', group.slug] }); // Refresh nav items
            queryClient.invalidateQueries({ queryKey: ['group-settings', group.id] });
            queryClient.invalidateQueries({ queryKey: ['group-parent-options', group.id] });
            toast.success(__('Settings updated', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to update settings', 'iarf-network'))),
    });

    const refreshHierarchy = () => {
        queryClient.invalidateQueries({ queryKey: ['groups'] });
        queryClient.invalidateQueries({ queryKey: ['group'] });
        queryClient.invalidateQueries({ queryKey: ['group-settings', group.id] });
        queryClient.invalidateQueries({ queryKey: ['group-parent-options', group.id] });
    };

    const relationshipMutationOptions = {
        onSuccess: () => {
            setSelectedParentId('');
            refreshHierarchy();
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Failed to update parent relationship', 'iarf-network'),
                ),
            ),
    };

    const requestParentMutation = useMutation({
        mutationFn: (parentId: number) => requestGroupParent(group.id, parentId),
        ...relationshipMutationOptions,
    });
    const removeParentMutation = useMutation({
        mutationFn: (parentId: number) => removeGroupParent(group.id, parentId),
        ...relationshipMutationOptions,
    });
    const approveParentMutation = useMutation({
        mutationFn: ({ childId, parentId }: { childId: number; parentId: number }) =>
            approveGroupParent(childId, parentId),
        ...relationshipMutationOptions,
    });
    const rejectParentMutation = useMutation({
        mutationFn: ({ childId, parentId }: { childId: number; parentId: number }) =>
            rejectGroupParent(childId, parentId),
        ...relationshipMutationOptions,
    });

    const handleRemoveParent = async (parentId: number, parentName: string, status: string) => {
        const message =
            status === 'pending'
                ? sprintf(__('Cancel the parent request to %s?', 'iarf-network'), parentName)
                : sprintf(
                      __(
                          'Remove %s as a parent? Members inherited only through this relationship will lose access.',
                          'iarf-network',
                      ),
                      parentName,
                  );
        if (
            await confirmDialog({
                title:
                    status === 'pending'
                        ? __('Cancel parent request?', 'iarf-network')
                        : __('Remove parent group?', 'iarf-network'),
                message,
                confirmLabel:
                    status === 'pending'
                        ? __('Cancel request', 'iarf-network')
                        : __('Remove parent', 'iarf-network'),
                tone: 'danger',
            })
        )
            removeParentMutation.mutate(parentId);
    };

    const handleFileChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;

        setUploading(true);
        try {
            await uploadGroupAvatar(group.id, file);
            queryClient.invalidateQueries({ queryKey: ['group', group.slug] });
            queryClient.invalidateQueries({ queryKey: ['groups'] });
            toast.success(__('Group photo updated', 'iarf-network'));
        } catch (error: unknown) {
            toast.error(
                sprintf(
                    __('Failed to upload photo. %s', 'iarf-network'),
                    getApiErrorMessage(error, __('Unknown error', 'iarf-network')),
                ),
            );
        } finally {
            setUploading(false);
        }
    };

    if (isLoading) return <div>{__('Loading settings...', 'iarf-network')}</div>;

    // A failed refresh keeps the form: only a group whose settings never loaded cannot be edited.
    if (!settings) {
        return (
            <ErrorState
                message={getApiErrorMessage(
                    error,
                    __('The settings could not be loaded.', 'iarf-network'),
                )}
                onRetry={() => void refetch()}
            />
        );
    }

    return (
        <div className="bg-white p-6 rounded-xl border border-border">
            {/* Group Photo Section */}
            <div className="flex flex-col sm:flex-row items-center gap-6 mb-8 pb-8 border-b border-gray-100">
                <div
                    className="relative w-24 h-24 rounded-xl overflow-hidden cursor-pointer group shadow-sm border border-gray-200"
                    onClick={() => fileInputRef.current?.click()}
                    title={__('Change Group Photo', 'iarf-network')}
                >
                    {group.avatar_urls?.full ? (
                        <img
                            src={group.avatar_urls.full}
                            alt={decodeHtmlText(group.name)}
                            className="w-full h-full object-cover bg-gray-50"
                        />
                    ) : (
                        <div className="w-full h-full flex items-center justify-center bg-gray-100 text-gray-600">
                            <Icon name="users" className="text-3xl" />
                        </div>
                    )}

                    <div className="absolute inset-0 bg-black/50 flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity duration-200">
                        <Icon name="camera" className="text-white" />
                    </div>

                    {uploading && (
                        <div className="absolute inset-0 bg-white/80 flex items-center justify-center z-10">
                            <Icon name="spinner" className="animate-spin text-primary" />
                        </div>
                    )}
                </div>

                <div className="text-center sm:text-left">
                    <h3 className="font-bold text-gray-900 mb-1">
                        {__('Group Photo', 'iarf-network')}
                    </h3>
                    <p className="text-xs text-gray-500 mb-2">
                        {__('Recommended size: 200x200px', 'iarf-network')}
                    </p>
                    <input
                        type="file"
                        accept={`image/*,${HEIC_ACCEPT}`}
                        onChange={handleFileChange}
                        className="hidden"
                        ref={fileInputRef}
                    />
                    <button
                        type="button"
                        onClick={() => fileInputRef.current?.click()}
                        className="text-xs font-bold text-primary hover:underline"
                    >
                        {__('Upload New Photo', 'iarf-network')}
                    </button>
                </div>
            </div>

            <h3 className="text-lg font-bold text-primary mb-4">
                {__('General Settings', 'iarf-network')}
            </h3>
            <form
                onSubmit={handleSubmit(async (values) => {
                    // Nothing is saved before the settings have loaded, so the form's defaults are never sent.
                    if (!settings) return;
                    if (
                        dirtyFields.status &&
                        (openness[values.status] ?? 0) > (openness[settings.status] ?? 0)
                    ) {
                        const confirmed = await confirmDialog({
                            message:
                                values.status === 'public'
                                    ? __(
                                          'Once public, anyone can see this group’s discussions, members and documents.',
                                          'iarf-network',
                                      )
                                    : __(
                                          'Once private, only members can see this group’s details, and joining needs approval.',
                                          'iarf-network',
                                      ),
                            confirmLabel: __('Change privacy', 'iarf-network'),
                            tone: 'danger',
                        });
                        if (!confirmed) return;
                    }
                    await mutation.mutateAsync(changedSettingsPayload(values, dirtyFields));
                    // What was sent is the new baseline; text typed since then stays unsaved.
                    reset(values, { keepValues: true });
                })}
                className="space-y-6"
            >
                <div>
                    <label
                        htmlFor={`${fieldId}-name`}
                        className="block text-sm font-medium text-muted mb-1"
                    >
                        {__('Group Name', 'iarf-network')}
                    </label>
                    <input
                        id={`${fieldId}-name`}
                        {...register('name', { required: true })}
                        className="w-full p-2 border border-border rounded-base focus:border-primary focus:outline-none"
                    />
                </div>
                <div>
                    <label
                        htmlFor={`${fieldId}-description`}
                        className="block text-sm font-medium text-muted mb-1"
                    >
                        {__('Description', 'iarf-network')}
                    </label>
                    <textarea
                        id={`${fieldId}-description`}
                        {...register('description')}
                        rows={4}
                        className="w-full p-2 border border-border rounded-base focus:border-primary focus:outline-none"
                    />
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-6 pt-4 border-t border-gray-100">
                    <div>
                        <label
                            htmlFor={`${fieldId}-status`}
                            className="block text-sm font-medium text-muted mb-2"
                        >
                            {__('Privacy Status', 'iarf-network')}
                        </label>
                        <select
                            id={`${fieldId}-status`}
                            {...register('status')}
                            className="w-full p-2 border border-border rounded-base focus:border-primary bg-white"
                        >
                            <option value="public">{__('Public', 'iarf-network')}</option>
                            <option value="private">{__('Private', 'iarf-network')}</option>
                            <option value="hidden">{__('Hidden', 'iarf-network')}</option>
                        </select>
                        <ul className="mt-2 space-y-1 text-xs text-gray-500">
                            <li>{__('Public (Anyone can see and join)', 'iarf-network')}</li>
                            <li>
                                {__(
                                    'Private (Only members can see details, requires approval)',
                                    'iarf-network',
                                )}
                            </li>
                            <li>{__('Hidden (Only invited members can see)', 'iarf-network')}</li>
                        </ul>
                    </div>

                    {settings?.features && settings.features.length > 0 && (
                        <fieldset>
                            <legend className="block text-sm font-medium text-muted mb-2">
                                {__('Features', 'iarf-network')}
                            </legend>
                            <div className="space-y-2">
                                {settings.features.map((feature) => (
                                    <label
                                        key={feature.id}
                                        className="flex items-center gap-2 cursor-pointer"
                                    >
                                        <input
                                            type="checkbox"
                                            {...register(`features.${feature.id}`)}
                                            className="text-primary rounded focus:ring-primary"
                                        />
                                        <span className="block">
                                            <span className="block text-sm text-gray-700">
                                                {feature.label}
                                            </span>
                                            <span className="block text-xs text-gray-500">
                                                {feature.description}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                    )}
                </div>

                {settings?.task_settings && (
                    <div className="pt-4 border-t border-gray-100">
                        <div className="flex items-start gap-3">
                            <Icon name="clipboard-list" className="mt-0.5 text-primary" />
                            <div className="flex-1">
                                <div
                                    role="heading"
                                    aria-level={4}
                                    className="text-sm font-bold text-gray-900"
                                >
                                    {__('Tasks', 'iarf-network')}
                                </div>
                                <p className="mt-1 text-xs text-gray-500">
                                    {__(
                                        "Control how this group's task board appears in the activity feed.",
                                        'iarf-network',
                                    )}
                                </p>
                            </div>
                        </div>

                        <div
                            className={`mt-4 grid grid-cols-1 md:grid-cols-2 gap-4 ${tasksEnabled === false ? 'opacity-50' : ''}`}
                        >
                            <label className="flex items-start gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3 cursor-pointer">
                                <input
                                    type="checkbox"
                                    {...register('task_settings.feed_widget_enabled')}
                                    disabled={tasksEnabled === false}
                                    className="mt-0.5 text-primary rounded focus:ring-primary"
                                />
                                <span>
                                    <span className="block text-sm font-bold text-gray-800">
                                        {__('Show task-board activity widget', 'iarf-network')}
                                    </span>
                                    <span className="mt-0.5 block text-xs text-gray-500">
                                        {__(
                                            'Keep one living card in the group feed and move it to the top for important task events.',
                                            'iarf-network',
                                        )}
                                    </span>
                                </span>
                            </label>

                            <div className="rounded-lg border border-gray-200 bg-gray-50 p-3">
                                <label
                                    className="block text-sm font-bold text-gray-800 mb-1"
                                    htmlFor="task-activity-preview-count"
                                >
                                    {__('Recent events shown', 'iarf-network')}
                                </label>
                                <select
                                    id="task-activity-preview-count"
                                    {...register('task_settings.preview_count', {
                                        valueAsNumber: true,
                                    })}
                                    disabled={tasksEnabled === false}
                                    className="w-full p-2 border border-border rounded-base focus:border-primary bg-white disabled:bg-gray-100"
                                >
                                    <option value={3}>
                                        {sprintf(_n('%d event', '%d events', 3, 'iarf-network'), 3)}
                                    </option>
                                    <option value={5}>
                                        {sprintf(_n('%d event', '%d events', 5, 'iarf-network'), 5)}
                                    </option>
                                    <option value={8}>
                                        {sprintf(_n('%d event', '%d events', 8, 'iarf-network'), 8)}
                                    </option>
                                </select>
                                <p className="mt-1 text-xs text-gray-500">
                                    {__(
                                        'The full recent history can still be expanded in the Network widget.',
                                        'iarf-network',
                                    )}
                                </p>
                            </div>
                        </div>
                    </div>
                )}

                <div className="pt-4 border-t border-gray-100">
                    <Heading as="h3" size="widget" className="mb-2">
                        {__('Group Hierarchy', 'iarf-network')}
                    </Heading>
                    <p className="text-xs text-gray-500 mt-2">
                        {__(
                            'A group can belong to up to two parent groups. Members of each active parent automatically become members of this shared space.',
                            'iarf-network',
                        )}
                    </p>

                    <div className="mt-4 space-y-2">
                        {(settings?.hierarchy?.parent_relationships || []).map((relationship) => (
                            <div
                                key={relationship.id}
                                className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 p-3 rounded-lg border border-gray-200 bg-gray-50"
                            >
                                <div className="min-w-0">
                                    <div className="text-sm font-bold text-gray-800">
                                        {decodeHtmlText(relationship.parent_group.name)}
                                    </div>
                                    <div className="text-xs text-gray-500">
                                        {relationship.status === 'active'
                                            ? __('Active parent', 'iarf-network')
                                            : __(
                                                  'Waiting for parent administrator approval',
                                                  'iarf-network',
                                              )}
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span
                                        className={`px-2 py-1 rounded-full text-[11px] font-bold uppercase tracking-wide ${
                                            relationship.status === 'active'
                                                ? 'bg-green-50 text-green-700 border border-green-100'
                                                : 'bg-amber-50 text-amber-700 border border-amber-100'
                                        }`}
                                    >
                                        {relationshipStatusLabel(relationship.status)}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            handleRemoveParent(
                                                relationship.parent_group.id,
                                                decodeHtmlText(relationship.parent_group.name),
                                                relationship.status,
                                            )
                                        }
                                        disabled={removeParentMutation.isPending}
                                        className="px-2.5 py-1.5 rounded text-xs font-bold text-red-600 border border-red-100 bg-white hover:bg-red-50"
                                    >
                                        {relationship.status === 'pending'
                                            ? __('Cancel', 'iarf-network')
                                            : __('Remove', 'iarf-network')}
                                    </button>
                                </div>
                            </div>
                        ))}
                    </div>

                    {(settings?.hierarchy?.parent_relationships?.length || 0) < 2 && (
                        <div className="mt-4 flex flex-col sm:flex-row gap-2">
                            <select
                                aria-label={__('Parent Group', 'iarf-network')}
                                value={selectedParentId}
                                onChange={(event) => setSelectedParentId(event.target.value)}
                                className="flex-1 p-2 border border-border rounded-base focus:border-primary bg-white"
                            >
                                <option value="">
                                    {__('Select a parent group', 'iarf-network')}
                                </option>
                                {parentOptions
                                    .filter((option) => !option.relationship_status)
                                    .map((option) => (
                                        <option key={option.id} value={option.id}>
                                            {decodeHtmlText(option.name)}
                                        </option>
                                    ))}
                            </select>
                            <button
                                type="button"
                                disabled={!selectedParentId || requestParentMutation.isPending}
                                onClick={() =>
                                    requestParentMutation.mutate(Number(selectedParentId))
                                }
                                className="bg-primary text-white px-4 py-2 rounded-base hover:opacity-90 disabled:opacity-50"
                            >
                                {requestParentMutation.isPending
                                    ? __('Adding...', 'iarf-network')
                                    : __('Add Parent', 'iarf-network')}
                            </button>
                        </div>
                    )}

                    {settings?.hierarchy?.is_subgroup && (
                        <div className="mt-3 flex flex-wrap gap-2 text-xs">
                            <span className="px-2.5 py-1 rounded-full bg-gray-50 text-gray-600 border border-gray-200 font-bold">
                                {sprintf(
                                    _n(
                                        '%d inherited',
                                        '%d inherited',
                                        settings.hierarchy.membership_counts?.inherited || 0,
                                        'iarf-network',
                                    ),
                                    settings.hierarchy.membership_counts?.inherited || 0,
                                )}
                            </span>
                            <span className="px-2.5 py-1 rounded-full bg-gray-50 text-gray-600 border border-gray-200 font-bold">
                                {sprintf(
                                    _n(
                                        '%d direct',
                                        '%d direct',
                                        settings.hierarchy.membership_counts?.direct || 0,
                                        'iarf-network',
                                    ),
                                    settings.hierarchy.membership_counts?.direct || 0,
                                )}
                            </span>
                        </div>
                    )}

                    {incomingParentRequests.length > 0 && (
                        <div className="mt-5 p-3 rounded-lg bg-amber-50 border border-amber-200">
                            <div className="text-xs font-bold uppercase tracking-wide text-amber-800 mb-2">
                                {__('Collaboration Requests', 'iarf-network')}
                            </div>
                            <div className="space-y-2">
                                {incomingParentRequests.map((request) => (
                                    <div
                                        key={request.id}
                                        className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 p-2.5 bg-white rounded border border-amber-100"
                                    >
                                        <span className="text-sm font-bold text-gray-800">
                                            {sprintf(
                                                __(
                                                    '%s wants to add this group as a parent.',
                                                    'iarf-network',
                                                ),
                                                decodeHtmlText(request.child_group.name),
                                            )}
                                        </span>
                                        <div className="flex gap-2">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    approveParentMutation.mutate({
                                                        childId: request.child_group.id,
                                                        parentId: group.id,
                                                    })
                                                }
                                                disabled={approveParentMutation.isPending}
                                                className="px-3 py-1.5 rounded text-xs font-bold text-white bg-green-600 hover:bg-green-700"
                                            >
                                                {__('Approve', 'iarf-network')}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    rejectParentMutation.mutate({
                                                        childId: request.child_group.id,
                                                        parentId: group.id,
                                                    })
                                                }
                                                disabled={rejectParentMutation.isPending}
                                                className="px-3 py-1.5 rounded text-xs font-bold text-red-600 border border-red-100 bg-white hover:bg-red-50"
                                            >
                                                {__('Reject', 'iarf-network')}
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {subgroups.length > 0 && (
                        <div className="mt-4 p-3 rounded-lg bg-gray-50 border border-gray-200">
                            <div className="text-xs font-bold uppercase tracking-wide text-gray-500 mb-2">
                                {__('Subgroups', 'iarf-network')}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {subgroups.map((subgroup) => (
                                    <span
                                        key={subgroup.id}
                                        className="px-2.5 py-1 rounded-full bg-white text-gray-700 border border-gray-200 text-xs font-bold"
                                    >
                                        {decodeHtmlText(subgroup.name)}
                                    </span>
                                ))}
                            </div>
                        </div>
                    )}
                </div>

                <div className="text-right pt-4">
                    <button
                        type="submit"
                        disabled={isSubmitting || mutation.isPending}
                        className="bg-primary text-white px-4 py-2 rounded-base hover:opacity-90 transition-opacity"
                    >
                        {isSubmitting
                            ? __('Saving...', 'iarf-network')
                            : __('Save Changes', 'iarf-network')}
                    </button>
                </div>
            </form>
        </div>
    );
}
