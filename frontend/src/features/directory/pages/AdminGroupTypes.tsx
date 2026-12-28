import { decodeHtmlText } from '@/shared/utils/serverText';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import React, { useState, useId } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import api, {
    getGroupTypes,
    createGroupType,
    deleteGroupType,
    getGroupTypeGroups,
    updateGroupTypeGroup,
    type GroupType,
    type GroupTypeFormData,
    type GroupTypeMembershipAction,
} from '@/api';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '../../../shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { typeDeleteMessage } from './typeDeleteMessage';
import type { Group } from '@/types';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import useModalDialog from '@/shared/components/ui/useModalDialog';

interface GroupSearchModalProps {
    onClose: () => void;
    onSelect: (groupId: number) => void;
}

interface TypeGroupsManagerProps {
    type: GroupType;
}

interface TypeMembershipVariables {
    groupId: number;
    action: GroupTypeMembershipAction;
}

interface GroupTypeDraft {
    name: string;
    slug?: string;
}

const GroupSearchModal = ({ onClose, onSelect }: GroupSearchModalProps) => {
    const [search, setSearch] = useState('');
    const { data: results } = useQuery({
        queryKey: ['group-search-admin', search],
        queryFn: () =>
            api
                .get<Group[]>('buddypress/v1/groups', {
                    params: { search, per_page: 5, show_hidden: true },
                })
                .then((res) => res.data),
        enabled: search.length > 2,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });

    const titleId = useId();
    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 bg-black/50 z-[10050] flex items-center justify-center p-4"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white rounded-xl shadow-xl w-full max-w-md overflow-hidden"
                >
                    <div className="p-4 border-b border-gray-100 flex justify-between items-center">
                        <h4 id={titleId} className="font-bold text-gray-700">
                            {__('Search Groups', 'iarf-network')}
                        </h4>
                        <button
                            aria-label={__('Close', 'iarf-network')}
                            onClick={onClose}
                            className="bg-transparent border-none shadow-none"
                        >
                            <Icon name="times" />
                        </button>
                    </div>
                    <div className="p-4">
                        <input
                            autoFocus
                            className="w-full p-2 border border-gray-300 rounded mb-4"
                            placeholder={__('Group name...', 'iarf-network')}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                        <div className="space-y-2">
                            {results?.map((g) => (
                                <button
                                    key={g.id}
                                    onClick={() => onSelect(g.id)}
                                    className="w-full text-left p-2 hover:bg-gray-50 rounded flex items-center gap-3 border border-transparent hover:border-gray-200"
                                >
                                    <span className="font-bold text-sm text-gray-800">
                                        {decodeHtmlText(g.name)}
                                    </span>
                                </button>
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
};

const TypeGroupsManager = ({ type }: TypeGroupsManagerProps) => {
    const [isAdding, setIsAdding] = useState(false);
    const queryClient = useQueryClient();

    const { data: groups, isLoading } = useQuery({
        queryKey: ['group-type-groups', type.slug],
        queryFn: () => getGroupTypeGroups(type.slug),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });

    const updateMutation = useMutation({
        mutationFn: ({ groupId, action }: TypeMembershipVariables) =>
            updateGroupTypeGroup(type.slug, groupId, action),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-type-groups', type.slug] });
            setIsAdding(false);
        },
        onError: (error: unknown) =>
            toast.error(
                `Failed to update group: ${getApiErrorMessage(error, __('Unknown error', 'iarf-network'))}`,
            ),
    });

    if (isLoading)
        return (
            <div className="p-4 text-sm text-gray-500">
                {__('Loading groups...', 'iarf-network')}
            </div>
        );

    return (
        <div className="mt-4 p-4 bg-gray-50 rounded-lg border border-gray-100">
            <div className="flex justify-between items-center mb-3">
                <h4 className="font-bold text-sm text-gray-700">
                    {sprintf(
                        /* translators: %1$s is the name of the group type, %2$d is the number of groups in it. */ __(
                            'Groups in "%1$s" (%2$d)',
                            'iarf-network',
                        ),
                        decodeHtmlText(type.name),
                        groups?.length || 0,
                    )}
                </h4>
                <button
                    onClick={() => setIsAdding(true)}
                    className="text-xs bg-white border border-gray-300 px-3 py-1 rounded hover:bg-gray-50 text-gray-600"
                >
                    {__('+ Add Group', 'iarf-network')}
                </button>
            </div>

            <div className="space-y-2 max-h-[300px] overflow-y-auto">
                {groups?.map((g) => (
                    <div
                        key={g.id}
                        className="flex items-center justify-between p-2 bg-white border border-gray-200 rounded text-sm"
                    >
                        <div className="flex items-center gap-2">
                            {g.avatar && (
                                <img
                                    loading="lazy"
                                    decoding="async"
                                    src={g.avatar}
                                    className="w-6 h-6 rounded-full"
                                    alt=""
                                />
                            )}
                            <SafeHtml html={g.name} policy="inline" />
                        </div>
                        <button
                            aria-label={sprintf(
                                /* translators: %s: the name of a group that is being removed from the list. */
                                __('Remove %s', 'iarf-network'),
                                g.name.replace(/<[^>]*>/g, ''),
                            )}
                            onClick={() =>
                                updateMutation.mutate({ groupId: g.id, action: 'remove' })
                            }
                            className="text-red-500 hover:text-red-700 bg-transparent border-none"
                        >
                            <Icon name="times" />
                        </button>
                    </div>
                ))}
                {groups?.length === 0 && (
                    <div className="text-xs text-gray-500 italic">
                        {__('No groups assigned.', 'iarf-network')}
                    </div>
                )}
            </div>

            {isAdding && (
                <GroupSearchModal
                    onClose={() => setIsAdding(false)}
                    onSelect={(gid) => updateMutation.mutate({ groupId: gid, action: 'add' })}
                />
            )}
        </div>
    );
};

export default function AdminGroupTypes() {
    const queryClient = useQueryClient();
    const [expandedType, setExpandedType] = useState<string | null>(null);
    const { register, handleSubmit, reset } = useForm<GroupTypeDraft>({
        defaultValues: { name: '', slug: '' },
    });

    const { data: types, isLoading } = useQuery({
        queryKey: ['group-types'],
        queryFn: () => getGroupTypes(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const createMutation = useMutation({
        mutationFn: (data: GroupTypeFormData) => createGroupType(data),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-types'] });
            reset();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to create type.', 'iarf-network'))),
    });

    const deleteMutation = useMutation({
        mutationFn: (slug: string) => deleteGroupType(slug),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['group-types'] }),
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to delete type.', 'iarf-network'))),
    });

    const onSubmit = (data: GroupTypeDraft) => {
        // Without a slug the server makes one from the name, so an existing type is never replaced.
        const payload: GroupTypeFormData = { ...data, slug: data.slug?.trim() || undefined };
        createMutation.mutate(payload);
    };

    if (isLoading) return <div className="p-8">{__('Loading...', 'iarf-network')}</div>;

    return (
        <div className="max-w-4xl mx-auto py-8">
            <h1 className="text-2xl font-bold font-heading text-primary mb-6">
                {__('Group Types', 'iarf-network')}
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
                            htmlFor="admin-group-types-name"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Name', 'iarf-network')}
                        </label>
                        <input
                            id="admin-group-types-name"
                            {...register('name', { required: true })}
                            className="w-full p-2 border border-gray-300 rounded"
                            placeholder={__('e.g. Working Group', 'iarf-network')}
                        />
                    </div>
                    <div className="flex-1 w-full">
                        <label
                            htmlFor="admin-group-types-slug-optional"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Slug (Optional)', 'iarf-network')}
                        </label>
                        <input
                            id="admin-group-types-slug-optional"
                            {...register('slug')}
                            className="w-full p-2 border border-gray-300 rounded"
                            placeholder={__('e.g. working-group', 'iarf-network')}
                        />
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
                            <div
                                className="flex items-center gap-4 cursor-pointer flex-1"
                                onClick={() =>
                                    setExpandedType(expandedType === type.slug ? null : type.slug)
                                }
                            >
                                <div className="font-bold text-gray-800">
                                    {decodeHtmlText(type.name)}
                                </div>
                                <div className="text-xs text-gray-600 font-mono bg-gray-100 px-2 py-1 rounded">
                                    {type.slug}
                                </div>
                                {type.is_system && (
                                    <span className="text-xs bg-yellow-100 text-yellow-800 px-2 py-0.5 rounded font-bold">
                                        {__('System', 'iarf-network')}
                                    </span>
                                )}
                            </div>

                            <div className="flex items-center gap-4">
                                {type.is_custom && !type.is_system && (
                                    <button
                                        onClick={async () => {
                                            if (
                                                await confirmDialog({
                                                    title: __('Delete group type?', 'iarf-network'),
                                                    message: typeDeleteMessage(
                                                        type.name,
                                                        type.group_count ?? 0,
                                                        'group',
                                                    ),
                                                    confirmLabel: __('Delete', 'iarf-network'),
                                                    tone: 'danger',
                                                })
                                            )
                                                deleteMutation.mutate(type.slug);
                                        }}
                                        className="text-red-500 hover:text-red-700 text-sm bg-transparent border-none"
                                    >
                                        {__('Delete', 'iarf-network')}
                                    </button>
                                )}
                                <button
                                    onClick={() =>
                                        setExpandedType(
                                            expandedType === type.slug ? null : type.slug,
                                        )
                                    }
                                    aria-label={sprintf(
                                        __('Groups in %1$s', 'iarf-network'),
                                        decodeHtmlText(type.name),
                                    )}
                                    aria-expanded={expandedType === type.slug}
                                    className="text-gray-500 hover:text-gray-600 bg-transparent border-none"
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
                                {type.slug === 'subgroup' ? (
                                    <div className="p-4 text-sm text-gray-500 bg-gray-50">
                                        {__(
                                            "Subgroup labels are assigned automatically from each group's hierarchy settings.",
                                            'iarf-network',
                                        )}
                                    </div>
                                ) : (
                                    <TypeGroupsManager type={type} />
                                )}
                            </div>
                        )}
                    </div>
                ))}
            </div>
        </div>
    );
}
