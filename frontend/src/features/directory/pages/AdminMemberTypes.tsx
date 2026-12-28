import { confirmDialog, toast } from '@/shared/feedback';
import React, { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import {
    getMemberTypes,
    createMemberType,
    updateMemberType,
    deleteMemberType,
    getMemberTypeUsers,
    updateMemberTypeUser,
} from '@/api';
import UserSearchModal from '@/shared/members/UserSearchModal';
import Icon from '../../../shared/components/Icon';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { MemberType, MemberTypeInput, MemberTypeUserAction } from '@/api';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { typeDeleteMessage } from './typeDeleteMessage';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface MemberTypeFormValues {
    name: string;
    slug: string;
    show_label: boolean;
}

interface TypeMembersManagerProps {
    type: MemberType;
}

interface MemberTypeUserMutation {
    userId: number;
    action: MemberTypeUserAction;
}

const TypeMembersManager = ({ type }: TypeMembersManagerProps) => {
    const [isAdding, setIsAdding] = useState(false);
    const queryClient = useQueryClient();

    const { data: members, isLoading } = useQuery({
        queryKey: ['member-type-users', type.slug],
        queryFn: () => getMemberTypeUsers(type.slug),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });

    const updateMutation = useMutation({
        mutationFn: ({ userId, action }: MemberTypeUserMutation) =>
            updateMemberTypeUser(type.slug, userId, action),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['member-type-users', type.slug] });
            setIsAdding(false);
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to update member', 'iarf-network'))),
    });

    if (isLoading)
        return (
            <div className="p-4 text-sm text-gray-500">
                {__('Loading members...', 'iarf-network')}
            </div>
        );

    return (
        <div className="mt-4 p-4 bg-gray-50 rounded-lg border border-gray-100">
            <div className="flex justify-between items-center mb-3">
                <h4 className="font-bold text-sm text-gray-700">
                    {sprintf(
                        /* translators: %1$s is the name of the member type, %2$d is the number of members in it. */ __(
                            'Members in "%1$s" (%2$d)',
                            'iarf-network',
                        ),
                        type.name,
                        members?.length || 0,
                    )}
                </h4>
                <button
                    type="button"
                    onClick={() => setIsAdding(true)}
                    className="text-xs bg-white border border-gray-300 px-3 py-1 rounded hover:bg-gray-50 text-gray-600"
                >
                    {__('+ Add Member', 'iarf-network')}
                </button>
            </div>

            <div className="space-y-2 max-h-[300px] overflow-y-auto">
                {members?.map((user) => (
                    <div
                        key={user.id}
                        className="flex items-center justify-between p-2 bg-white border border-gray-200 rounded text-sm"
                    >
                        <div className="flex items-center gap-2">
                            {user.avatar && (
                                <img
                                    loading="lazy"
                                    decoding="async"
                                    src={
                                        typeof user.avatar === 'string'
                                            ? user.avatar
                                            : user.avatar.thumb || user.avatar.full
                                    }
                                    className="w-6 h-6 rounded-full"
                                    alt=""
                                />
                            )}
                            <span>{user.name}</span>
                        </div>
                        <button
                            type="button"
                            onClick={() =>
                                updateMutation.mutate({ userId: user.id, action: 'remove' })
                            }
                            aria-label={sprintf(__('Remove %1$s', 'iarf-network'), user.name)}
                            className="text-red-500 hover:text-red-700"
                        >
                            <Icon name="times" />
                        </button>
                    </div>
                ))}
                {members?.length === 0 && (
                    <div className="text-xs text-gray-500 italic">
                        {__('No members assigned.', 'iarf-network')}
                    </div>
                )}
            </div>

            {isAdding && (
                <UserSearchModal
                    onClose={() => setIsAdding(false)}
                    onUserSelected={(uid) =>
                        updateMutation.mutate({ userId: Number(uid), action: 'add' })
                    }
                    maxSelections={1}
                />
            )}
        </div>
    );
};

export default function AdminMemberTypes() {
    const queryClient = useQueryClient();
    const [expandedType, setExpandedType] = useState<string | null>(null);
    const { register, handleSubmit, reset } = useForm<MemberTypeFormValues>();

    const { data: types, isLoading } = useQuery({
        queryKey: ['member-types'],
        queryFn: () => getMemberTypes(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const createMutation = useMutation({
        mutationFn: (data: MemberTypeInput) => createMemberType(data),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['member-types'] });
            reset();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to create type.', 'iarf-network'))),
    });

    const updateMutation = useMutation({
        mutationFn: ({ slug, ...data }: MemberTypeInput & { slug: string }) =>
            updateMemberType(slug, data),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['member-types'] }),
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to update type.', 'iarf-network'))),
    });

    const deleteMutation = useMutation({
        mutationFn: (slug: string) => deleteMemberType(slug),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['member-types'] }),
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to delete type.', 'iarf-network'))),
    });

    const onSubmit = (data: MemberTypeFormValues) => {
        // Without a slug the server makes one from the name, so an existing type is never replaced.
        createMutation.mutate({ ...data, slug: data.slug.trim() || undefined });
    };

    if (isLoading) return <div className="p-8">{__('Loading...', 'iarf-network')}</div>;

    return (
        <div className="max-w-4xl mx-auto py-8">
            <h1 className="text-2xl font-bold font-heading text-primary mb-6">
                {__('Member Types', 'iarf-network')}
            </h1>

            {/* Create Form */}
            <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm mb-8">
                <h3 className="font-bold text-lg mb-4">{__('Create New Type', 'iarf-network')}</h3>
                <form
                    onSubmit={handleSubmit(onSubmit)}
                    className="flex flex-col md:flex-row gap-4 items-end"
                >
                    <div className="flex-1 w-full">
                        <label
                            htmlFor="admin-member-types-name"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Name', 'iarf-network')}
                        </label>
                        <input
                            id="admin-member-types-name"
                            {...register('name', { required: true })}
                            className="w-full p-2 border border-gray-300 rounded"
                            placeholder={__('e.g. VIP Member', 'iarf-network')}
                        />
                    </div>
                    <div className="flex-1 w-full">
                        <label
                            htmlFor="admin-member-types-slug-optional"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Slug (Optional)', 'iarf-network')}
                        </label>
                        <input
                            id="admin-member-types-slug-optional"
                            {...register('slug')}
                            className="w-full p-2 border border-gray-300 rounded"
                            placeholder={__('e.g. vip-member', 'iarf-network')}
                        />
                    </div>
                    <div className="mb-2">
                        <label className="flex items-center gap-2 cursor-pointer text-sm text-gray-700">
                            <input
                                type="checkbox"
                                {...register('show_label')}
                                className="text-primary rounded focus:ring-primary"
                            />
                            {__('Show Label on Profile', 'iarf-network')}
                        </label>
                    </div>
                    <button
                        type="submit"
                        className="bg-primary text-white px-6 py-2 rounded font-bold hover:opacity-90 h-10"
                    >
                        {__('Create', 'iarf-network')}
                    </button>
                </form>
            </div>

            {/* List */}
            <div className="space-y-4">
                {types?.map((type) => (
                    <div
                        key={type.slug}
                        className="bg-white border border-gray-200 rounded-xl overflow-hidden shadow-sm"
                    >
                        <div className="p-4 flex justify-between items-center">
                            <button
                                type="button"
                                className="flex items-center gap-4 cursor-pointer flex-1 text-left"
                                onClick={() =>
                                    setExpandedType(expandedType === type.slug ? null : type.slug)
                                }
                            >
                                <div className="font-bold text-gray-800">{type.name}</div>
                                <div className="text-xs text-gray-600 font-mono bg-gray-100 px-2 py-1 rounded">
                                    {type.slug}
                                </div>
                                {type.show_label && (
                                    <span className="text-xs bg-blue-100 text-blue-700 px-2 py-0.5 rounded font-bold">
                                        {__('Public Label', 'iarf-network')}
                                    </span>
                                )}
                            </button>

                            <div className="flex items-center gap-4">
                                {type.is_custom && (
                                    <button
                                        type="button"
                                        onClick={async () => {
                                            if (
                                                await confirmDialog({
                                                    title: __(
                                                        'Delete member type?',
                                                        'iarf-network',
                                                    ),
                                                    message: typeDeleteMessage(
                                                        type.name,
                                                        type.member_count ?? 0,
                                                        'member',
                                                    ),
                                                    confirmLabel: __('Delete', 'iarf-network'),
                                                    tone: 'danger',
                                                })
                                            )
                                                deleteMutation.mutate(type.slug);
                                        }}
                                        className="text-red-500 hover:text-red-700 text-sm"
                                    >
                                        {__('Delete', 'iarf-network')}
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={() =>
                                        setExpandedType(
                                            expandedType === type.slug ? null : type.slug,
                                        )
                                    }
                                    aria-label={sprintf(
                                        __('Members in %1$s', 'iarf-network'),
                                        type.name,
                                    )}
                                    aria-expanded={expandedType === type.slug}
                                    className="text-gray-500 hover:text-gray-600"
                                >
                                    <Icon
                                        name={
                                            expandedType === type.slug
                                                ? 'chevron-up'
                                                : 'chevron-down'
                                        }
                                    />
                                </button>
                            </div>
                        </div>

                        {expandedType === type.slug && (
                            <div className="border-t border-gray-100">
                                <div className="p-4 bg-gray-50 border-b border-gray-200">
                                    <label className="flex items-center gap-2 cursor-pointer text-sm font-bold text-gray-700">
                                        <input
                                            type="checkbox"
                                            checked={type.show_label}
                                            onChange={(e) =>
                                                updateMutation.mutate({
                                                    slug: type.slug,
                                                    name: type.name,
                                                    singular_name: type.singular_name,
                                                    show_label: e.target.checked,
                                                })
                                            }
                                            disabled={updateMutation.isPending}
                                            className="text-primary rounded focus:ring-primary"
                                        />
                                        {__('Show Label on Profile', 'iarf-network')}
                                    </label>
                                    <p className="text-xs text-gray-500 mt-1 pl-6">
                                        {__(
                                            'If checked, this member type will be displayed as a badge on user profiles.',
                                            'iarf-network',
                                        )}
                                    </p>
                                </div>
                                <TypeMembersManager type={type} />
                            </div>
                        )}
                    </div>
                ))}
            </div>
        </div>
    );
}
