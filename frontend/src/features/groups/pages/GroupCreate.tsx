import { decodeHtmlText } from '@/shared/utils/serverText';
import { toast } from '@/shared/feedback';
import React, { useId, useRef } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router';
import { createGroup, getCreateGroupParentOptions, requestGroupParent } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

const createGroupSchema = () =>
    z.object({
        name: z.string().min(1, __('Name is required', 'iarf-network')),
        description: z.string().min(1, __('Description is required', 'iarf-network')),
        status: z.enum(['public', 'private', 'hidden']),
        parent_group_id: z.coerce.number<number>().int().nonnegative(),
    });

type GroupCreateFormValues = z.output<ReturnType<typeof createGroupSchema>>;

export default function GroupCreate() {
    const fieldId = useId();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const { data: parentOptions = [] } = useQuery({
        queryKey: ['create-group-parent-options'],
        queryFn: getCreateGroupParentOptions,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const {
        register,
        handleSubmit,
        formState: { isDirty, errors },
    } = useForm<GroupCreateFormValues>({
        resolver: zodResolver(createGroupSchema()),
        defaultValues: {
            name: '',
            description: '',
            status: 'public',
            parent_group_id: 0,
        },
    });

    // A click made while the group is being created sends nothing: the form is already on its way.
    const submittingRef = useRef(false);

    const mutation = useMutation({
        mutationFn: async (data: GroupCreateFormValues) => {
            const { parent_group_id, ...groupData } = data;
            const newGroup = await createGroup(groupData);

            // The group exists once it is created, so a refused parent request does not undo it.
            let parentRefused = false;
            if (parent_group_id && newGroup?.id) {
                try {
                    await requestGroupParent(newGroup.id, parent_group_id);
                } catch {
                    parentRefused = true;
                }
            }

            return { group: newGroup, parentRefused };
        },
        onSuccess: ({ group, parentRefused }) => {
            queryClient.invalidateQueries({ queryKey: ['groups'] });
            if (parentRefused) {
                toast.error(
                    __(
                        'The group was created, but its parent group could not be requested.',
                        'iarf-network',
                    ),
                );
            }
            if (group && group.slug) {
                navigate(`${ROOT}/groups/${group.slug}`);
            } else {
                navigate(`${ROOT}/groups`);
            }
        },
        onError: (error) => {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Failed to create group. You may not have permission.', 'iarf-network'),
                ),
            );
        },
    });

    const submitGroup = (data: GroupCreateFormValues) => {
        if (submittingRef.current) return;
        submittingRef.current = true;
        mutation.mutate(data, {
            onSettled: () => {
                submittingRef.current = false;
            },
        });
    };

    useUnsavedWork(isDirty);
    const cancel = async () => {
        const back = window.history.length > 1;
        // The way back asks by itself, except in a browser without the Navigation API.
        if (isDirty && !(back && window.navigation) && !(await confirmLeaving())) return;
        if (back) navigate(-1);
        else navigate(`${ROOT}/groups`);
    };

    return (
        <div className="max-w-2xl mx-auto py-8 px-4 animate-fade-in">
            <div className="mb-8">
                <h1 className="text-3xl font-heading font-bold text-primary">
                    {__('Create a Group', 'iarf-network')}
                </h1>
                <p className="text-muted">
                    {__('Start a new community for collaboration.', 'iarf-network')}
                </p>
            </div>

            <div className="bg-white p-8 rounded-xl border border-gray-200 shadow-sm">
                <form
                    onSubmit={(event) => void handleSubmit(submitGroup)(event)}
                    className="space-y-6"
                >
                    <div>
                        <label
                            htmlFor={`${fieldId}-name`}
                            className="block text-sm font-bold text-gray-700 mb-1"
                        >
                            {__('Group Name', 'iarf-network')}{' '}
                            <span className="text-red-500">*</span>
                        </label>
                        <input
                            id={`${fieldId}-name`}
                            {...register('name', {
                                required: __('Name is required', 'iarf-network'),
                            })}
                            className="w-full p-3 border border-gray-300 rounded-lg focus:border-primary focus:ring-1 focus:ring-blue-100"
                            placeholder={__('e.g. Climate Action Task Force', 'iarf-network')}
                        />
                        {errors.name && (
                            <span className="text-xs text-red-500 mt-1">{errors.name.message}</span>
                        )}
                    </div>

                    <div>
                        <label
                            htmlFor={`${fieldId}-description`}
                            className="block text-sm font-bold text-gray-700 mb-1"
                        >
                            {__('Description', 'iarf-network')}{' '}
                            <span className="text-red-500">*</span>
                        </label>
                        <textarea
                            id={`${fieldId}-description`}
                            {...register('description', {
                                required: __('Description is required', 'iarf-network'),
                            })}
                            rows={4}
                            className="w-full p-3 border border-gray-300 rounded-lg focus:border-primary focus:ring-1 focus:ring-blue-100"
                            placeholder={__('What is this group about?', 'iarf-network')}
                        />
                        {errors.description && (
                            <span className="text-xs text-red-500 mt-1">
                                {errors.description.message}
                            </span>
                        )}
                    </div>

                    <div>
                        <label
                            htmlFor={`${fieldId}-status`}
                            className="block text-sm font-bold text-gray-700 mb-1"
                        >
                            {__('Privacy Status', 'iarf-network')}
                        </label>
                        <select
                            id={`${fieldId}-status`}
                            {...register('status')}
                            className="w-full p-3 border border-gray-300 rounded-lg bg-white focus:border-primary focus:ring-1 focus:ring-blue-100"
                        >
                            <option value="public">
                                {__('Public (Anyone can see and join)', 'iarf-network')}
                            </option>
                            <option value="private">
                                {__(
                                    'Private (Only members can see details, requires approval)',
                                    'iarf-network',
                                )}
                            </option>
                            <option value="hidden">
                                {__('Hidden (Only invited members can see)', 'iarf-network')}
                            </option>
                        </select>
                    </div>

                    <div>
                        <label
                            htmlFor={`${fieldId}-parent`}
                            className="block text-sm font-bold text-gray-700 mb-1"
                        >
                            {__('Parent Group', 'iarf-network')}
                        </label>
                        <select
                            id={`${fieldId}-parent`}
                            {...register('parent_group_id', { valueAsNumber: true })}
                            className="w-full p-3 border border-gray-300 rounded-lg bg-white focus:border-primary focus:ring-1 focus:ring-blue-100"
                        >
                            <option value={0}>
                                {__('None - create a standalone group', 'iarf-network')}
                            </option>
                            {parentOptions.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {decodeHtmlText(option.name)}
                                </option>
                            ))}
                        </select>
                        <p className="text-xs text-gray-500 mt-1">
                            {__(
                                "Choosing a parent creates a subgroup and automatically includes the parent's members.",
                                'iarf-network',
                            )}
                        </p>
                    </div>

                    <div className="pt-4 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => void cancel()}
                            className="px-6 py-2.5 text-gray-600 font-bold hover:bg-gray-100 rounded-lg transition-colors border border-gray-300 bg-white"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        <button
                            type="submit"
                            disabled={mutation.isPending}
                            className="bg-primary text-white px-8 py-2.5 rounded-lg hover:opacity-90 font-bold shadow-md hover:shadow-lg transition-all disabled:opacity-70 disabled:cursor-not-allowed"
                        >
                            {mutation.isPending
                                ? __('Creating...', 'iarf-network')
                                : __('Create Group', 'iarf-network')}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
