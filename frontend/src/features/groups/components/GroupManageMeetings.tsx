import { confirmDialog, toast } from '@/shared/feedback';
import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    deleteMeetingType,
    getCalCategories,
    getGroupSettings,
    getMeetingTypes,
    saveMeetingType,
    updateGroupSettings,
} from '@/api';
import type { MeetingType, MeetingTypeInput } from '@/api';
import type { Group } from '@/types';
import Icon from '@/shared/components/Icon';
import RichTextEditor from '@/shared/components/RichTextEditor';
import Heading from '@/shared/components/ui/Heading';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { meetingFolderPayload, meetingsIntroPayload } from './groupSettingsPayload';

const artifactKinds = [
    'agenda',
    'minutes',
    'transcript',
    'recording',
    'package',
    'substantive',
    'other',
];

const kindLabels = (): Record<string, string> => ({
    agenda: __('Agenda', 'iarf-network'),
    minutes: __('Minutes', 'iarf-network'),
    transcript: __('Transcript', 'iarf-network'),
    recording: __('Recording', 'iarf-network'),
    package: __('Meeting Package', 'iarf-network'),
    substantive: __('Substantive Document', 'iarf-network'),
    other: __('Other', 'iarf-network'),
});

const audienceLabel = (value: string): string => {
    switch (value) {
        case 'network_members':
            return __('Network members', 'iarf-network');
        case 'public':
            return __('Public', 'iarf-network');
        default:
            return value;
    }
};

const emptyType: MeetingTypeInput = {
    name: '',
    slug: '',
    color: '#246FBD',
    description: '',
    default_export_to_calendar: false,
    default_calendar_audience: 'network_members',
    default_calendar_category_id: '',
    default_share_zoom: true,
    default_shared_artifacts: ['agenda'],
    sort_order: 0,
};

export default function GroupManageMeetings({ group }: { group: Group }) {
    const queryClient = useQueryClient();
    const picturesPending = usePicturesPending();
    const [draft, setDraft] = useState<MeetingTypeInput>(emptyType);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [selectedParentOverride, setSelectedParentOverride] = useState<string | null>(null);
    const [introOverride, setIntroOverride] = useState<string | null>(null);

    const { data: settings } = useQuery({
        queryKey: ['group-settings', group.id],
        queryFn: () => getGroupSettings(group.id),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: types = [] } = useQuery({
        queryKey: ['group-meeting-types', group.id],
        queryFn: () => getMeetingTypes(group.id),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: calendarCategories = [] } = useQuery({
        queryKey: ['cal-categories'],
        queryFn: () => getCalCategories(),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });

    const selectedParentId = selectedParentOverride ?? settings?.meeting_gdrive_parent?.id ?? '';
    const meetingsIntro = introOverride ?? settings?.meetings_intro ?? '';

    const saveIntroMutation = useMutation({
        mutationFn: () => updateGroupSettings(group.id, meetingsIntroPayload(meetingsIntro)),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-settings', group.id] });
            setIntroOverride(null);
            toast.success(__('Meetings introduction saved', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not save meetings introduction', 'iarf-network'),
                ),
            ),
    });

    const saveParentMutation = useMutation({
        mutationFn: () => {
            if (!settings) throw new Error(__('Group settings are still loading.', 'iarf-network'));
            const folder = (settings?.gdrive_folders || []).find(
                (item) => item.id === selectedParentId,
            );
            return updateGroupSettings(
                group.id,
                meetingFolderPayload(selectedParentId, folder?.name),
            );
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-settings', group.id] });
            toast.success(__('Meeting storage saved', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('Could not save meeting storage', 'iarf-network')),
            ),
    });

    const saveTypeMutation = useMutation({
        mutationFn: () => saveMeetingType(group.id, draft, editingId || undefined),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-meeting-types', group.id] });
            setDraft(emptyType);
            setEditingId(null);
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('Could not save meeting type', 'iarf-network')),
            ),
    });

    const deleteTypeMutation = useMutation({
        mutationFn: (typeId: number) => deleteMeetingType(group.id, typeId),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: ['group-meeting-types', group.id] }),
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('Could not delete meeting type', 'iarf-network')),
            ),
    });

    const toggleSharedKind = (kind: string) => {
        const current = draft.default_shared_artifacts || [];
        setDraft({
            ...draft,
            default_shared_artifacts: current.includes(kind)
                ? current.filter((item) => item !== kind)
                : [...current, kind],
        });
    };

    const editType = (type: MeetingType) => {
        setEditingId(type.id);
        setDraft({
            name: type.name,
            slug: type.slug,
            color: type.color || '#246FBD',
            description: type.description || '',
            default_export_to_calendar: type.default_export_to_calendar,
            default_calendar_audience: type.default_calendar_audience || 'network_members',
            default_calendar_category_id: type.default_calendar_category_id
                ? String(type.default_calendar_category_id)
                : '',
            default_share_zoom: type.default_share_zoom,
            default_shared_artifacts: type.default_shared_artifacts || [],
            sort_order: type.sort_order || 0,
        });
    };

    const folders = settings?.gdrive_folders || [];

    return (
        <div className="space-y-6">
            <div className="bg-white p-6 rounded-xl border border-border space-y-4">
                <div>
                    <Heading as="h3" size="card" weight="bold" className="text-primary">
                        {__('Meetings Page Introduction', 'iarf-network')}
                    </Heading>
                    <p className="text-sm text-gray-500 mt-1">
                        {__(
                            'Optional text shown above the upcoming and past meeting lists. Use it for archive links, meeting guidance, or other group-specific context.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <RichTextEditor
                    value={meetingsIntro}
                    onChange={setIntroOverride}
                    placeholder={__(
                        'Add meeting guidance, archive links, or other context shown to group members.',
                        'iarf-network',
                    )}
                    minHeightClass="min-h-[160px]"
                />
                <div className="flex justify-end">
                    <button
                        type="button"
                        onClick={() => saveIntroMutation.mutate()}
                        disabled={
                            !settings ||
                            saveIntroMutation.isPending ||
                            picturesPending ||
                            meetingsIntro === (settings?.meetings_intro || '')
                        }
                        className="bg-primary text-white px-4 py-2 rounded-base hover:opacity-90 disabled:opacity-50"
                    >
                        {saveIntroMutation.isPending
                            ? __('Saving...', 'iarf-network')
                            : __('Save introduction', 'iarf-network')}
                    </button>
                </div>
            </div>

            <div className="bg-white p-6 rounded-xl border border-border">
                <Heading as="h3" size="card" weight="bold" className="text-primary mb-4">
                    {__('Meeting Storage', 'iarf-network')}
                </Heading>
                <div className="grid grid-cols-1 md:grid-cols-[1fr_auto] gap-3 items-end">
                    <div>
                        <label
                            htmlFor="group-manage-meetings-default-google-drive-parent"
                            className="block text-sm font-medium text-muted mb-1"
                        >
                            {__('Default Google Drive parent folder', 'iarf-network')}
                        </label>
                        <select
                            id="group-manage-meetings-default-google-drive-parent"
                            value={selectedParentId}
                            onChange={(e) => setSelectedParentOverride(e.target.value)}
                            className="w-full p-2 border border-border rounded-base bg-white"
                        >
                            <option value="">
                                {__('Use the first group Drive folder', 'iarf-network')}
                            </option>
                            {folders.map((folder) => (
                                <option key={folder.id} value={folder.id}>
                                    {folder.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <button
                        onClick={() => saveParentMutation.mutate()}
                        disabled={!settings || saveParentMutation.isPending}
                        className="bg-primary text-white px-4 py-2 rounded-base hover:opacity-90 disabled:opacity-50"
                    >
                        {saveParentMutation.isPending
                            ? __('Saving...', 'iarf-network')
                            : __('Save', 'iarf-network')}
                    </button>
                </div>
                {folders.length === 0 && (
                    <p className="text-xs text-gray-500 mt-2">
                        {__(
                            'No group Drive folders are configured. Meetings will use private local storage until Drive is available.',
                            'iarf-network',
                        )}
                    </p>
                )}
            </div>

            <div className="bg-white p-6 rounded-xl border border-border">
                <Heading as="h3" size="card" weight="bold" className="text-primary mb-4">
                    {__('Meeting Types', 'iarf-network')}
                </Heading>
                <div className="space-y-3 mb-6">
                    {types.map((type) => (
                        <div
                            key={type.id}
                            className="flex flex-col sm:flex-row sm:items-center gap-3 p-3 border border-gray-200 rounded-lg"
                        >
                            <div className="flex items-center gap-3 flex-1">
                                <span
                                    className="w-4 h-4 rounded-full"
                                    style={{ backgroundColor: type.color || '#246FBD' }}
                                ></span>
                                <div>
                                    <div className="font-bold text-gray-900">{type.name}</div>
                                    <div className="text-xs text-gray-500">
                                        {type.default_export_to_calendar
                                            ? sprintf(
                                                  __('Defaults to calendar (%s)', 'iarf-network'),
                                                  audienceLabel(type.default_calendar_audience),
                                              )
                                            : __('Private by default', 'iarf-network')}
                                    </div>
                                </div>
                            </div>
                            <div className="flex gap-2">
                                <button
                                    onClick={() => editType(type)}
                                    className="px-3 py-1.5 rounded-lg border border-gray-300 text-sm font-bold hover:bg-gray-50"
                                >
                                    {__('Edit', 'iarf-network')}
                                </button>
                                <button
                                    onClick={async () => {
                                        if (
                                            await confirmDialog({
                                                title: __('Delete meeting type?', 'iarf-network'),
                                                message: __(
                                                    'Existing meetings will keep no type.',
                                                    'iarf-network',
                                                ),
                                                confirmLabel: __('Delete', 'iarf-network'),
                                                tone: 'danger',
                                            })
                                        )
                                            deleteTypeMutation.mutate(type.id);
                                    }}
                                    className="px-3 py-1.5 rounded-lg text-red-600 text-sm font-bold hover:bg-red-50"
                                >
                                    {__('Delete', 'iarf-network')}
                                </button>
                            </div>
                        </div>
                    ))}
                    {types.length === 0 && (
                        <div className="text-sm text-gray-500">
                            {__('No meeting types yet.', 'iarf-network')}
                        </div>
                    )}
                </div>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        saveTypeMutation.mutate();
                    }}
                    className="border-t border-gray-100 pt-5 space-y-4"
                >
                    <h4 className="font-bold text-gray-900">
                        {editingId
                            ? __('Edit type', 'iarf-network')
                            : __('Add type', 'iarf-network')}
                    </h4>
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div className="md:col-span-2">
                            <label
                                htmlFor="group-manage-meetings-name"
                                className="block text-sm font-medium text-muted mb-1"
                            >
                                {__('Name', 'iarf-network')}
                            </label>
                            <input
                                id="group-manage-meetings-name"
                                required
                                value={draft.name}
                                onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                                className="w-full p-2 border border-border rounded-base"
                            />
                        </div>
                        <div>
                            <label
                                htmlFor="group-manage-meetings-color"
                                className="block text-sm font-medium text-muted mb-1"
                            >
                                {__('Color', 'iarf-network')}
                            </label>
                            <input
                                id="group-manage-meetings-color"
                                type="color"
                                value={draft.color}
                                onChange={(e) => setDraft({ ...draft, color: e.target.value })}
                                className="w-full h-10 p-1 border border-border rounded-base bg-white"
                            />
                        </div>
                    </div>
                    <div>
                        <label
                            htmlFor="group-manage-meetings-description"
                            className="block text-sm font-medium text-muted mb-1"
                        >
                            {__('Description', 'iarf-network')}
                        </label>
                        <textarea
                            id="group-manage-meetings-description"
                            value={draft.description}
                            onChange={(e) => setDraft({ ...draft, description: e.target.value })}
                            rows={2}
                            className="w-full p-2 border border-border rounded-base"
                        />
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <label className="flex items-center gap-2 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={draft.default_export_to_calendar}
                                onChange={(e) =>
                                    setDraft({
                                        ...draft,
                                        default_export_to_calendar: e.target.checked,
                                    })
                                }
                            />
                            {__('Publish this type to calendar by default', 'iarf-network')}
                        </label>
                        <label className="flex items-center gap-2 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={draft.default_share_zoom}
                                onChange={(e) =>
                                    setDraft({ ...draft, default_share_zoom: e.target.checked })
                                }
                            />
                            {__('Share Zoom on exported calendar events', 'iarf-network')}
                        </label>
                        <div>
                            <label
                                htmlFor="group-manage-meetings-default-calendar-audience"
                                className="block text-sm font-medium text-muted mb-1"
                            >
                                {__('Default calendar audience', 'iarf-network')}
                            </label>
                            <select
                                id="group-manage-meetings-default-calendar-audience"
                                value={draft.default_calendar_audience}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        default_calendar_audience:
                                            event.target.value === 'public'
                                                ? 'public'
                                                : 'network_members',
                                    })
                                }
                                className="w-full p-2 border border-border rounded-base bg-white"
                            >
                                <option value="network_members">
                                    {__('Network members', 'iarf-network')}
                                </option>
                                <option value="public">{__('Public', 'iarf-network')}</option>
                            </select>
                        </div>
                        <div>
                            <label
                                htmlFor="group-manage-meetings-default-calendar-category"
                                className="block text-sm font-medium text-muted mb-1"
                            >
                                {__('Default calendar category', 'iarf-network')}
                            </label>
                            <select
                                id="group-manage-meetings-default-calendar-category"
                                value={draft.default_calendar_category_id}
                                onChange={(e) =>
                                    setDraft({
                                        ...draft,
                                        default_calendar_category_id: e.target.value,
                                    })
                                }
                                className="w-full p-2 border border-border rounded-base bg-white"
                            >
                                <option value="">{__('Choose per meeting', 'iarf-network')}</option>
                                {calendarCategories.map((category) => (
                                    <option key={category.id} value={category.id}>
                                        {category.category_name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <span
                                id="group-manage-meetings-shared-artifacts"
                                className="block text-sm font-medium text-muted mb-1"
                            >
                                {__('Shared artifact defaults', 'iarf-network')}
                            </span>
                            <div
                                role="group"
                                aria-labelledby="group-manage-meetings-shared-artifacts"
                                className="flex flex-wrap gap-2"
                            >
                                {artifactKinds.map((kind) => (
                                    <button
                                        type="button"
                                        key={kind}
                                        aria-pressed={
                                            draft.default_shared_artifacts?.includes(kind) ?? false
                                        }
                                        onClick={() => toggleSharedKind(kind)}
                                        className={`px-2.5 py-1 rounded-full border text-xs font-bold ${draft.default_shared_artifacts?.includes(kind) ? 'bg-primary text-white border-primary' : 'bg-white text-gray-600 border-gray-300'}`}
                                    >
                                        {draft.default_shared_artifacts?.includes(kind) && (
                                            <Icon name="check" />
                                        )}
                                        {kindLabels()[kind] || kind}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>
                    <div className="flex justify-end gap-2">
                        {editingId && (
                            <button
                                type="button"
                                onClick={() => {
                                    setEditingId(null);
                                    setDraft(emptyType);
                                }}
                                className="px-4 py-2 rounded-base border border-gray-300 text-gray-700 font-bold hover:bg-gray-50"
                            >
                                {__('Cancel', 'iarf-network')}
                            </button>
                        )}
                        <button
                            type="submit"
                            disabled={saveTypeMutation.isPending}
                            className="bg-primary text-white px-4 py-2 rounded-base hover:opacity-90"
                        >
                            {saveTypeMutation.isPending
                                ? __('Saving...', 'iarf-network')
                                : __('Save Type', 'iarf-network')}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
