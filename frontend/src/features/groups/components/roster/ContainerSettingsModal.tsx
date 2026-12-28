import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { createGroupContainer, updateContainer, updateRosterMetadata } from '@/api';
import type { RosterContainer } from '@/api';
import { useGuardedClose } from '@/shared/unsaved/useGuardedClose';
import RichTextEditor from '@/shared/components/RichTextEditor';
import Icon from '@/shared/components/Icon';
import { toast } from '@/shared/feedback';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __ } from '@/shared/i18n/wordpress';
import { createEditableRole } from './rosterModels';
import type { ContainerSettingsFormValues } from './rosterModels';
import { rosterContainerPayload } from './containerSettingsPayload';
import { Dialog } from '@/shared/components/ui';

type SettingsSave = { data: ContainerSettingsFormValues; descriptionChanged: boolean };

interface ContainerSettingsModalProps {
    container?: RosterContainer | null;
    groupId: number;
    description?: string;
    onClose: () => void;
}

export function ContainerSettingsModal({
    container = null,
    groupId,
    description = '',
    onClose,
}: ContainerSettingsModalProps) {
    const queryClient = useQueryClient();
    const picturesPending = usePicturesPending();
    const containerId = container?.id;
    const isEdit = containerId !== undefined;

    const {
        register,
        handleSubmit,
        setValue,
        control,
        formState: { isDirty, dirtyFields },
    } = useForm<ContainerSettingsFormValues>({
        defaultValues: {
            name: container?.name || 'New Schedule',
            description,
            container_type: container?.container_type || 'duty_roster',
            period_type: container?.period_type || 'weekly',
            item_name_singular: container?.item_name_singular || 'Event',
            item_name_plural: container?.item_name_plural || 'Events',
            name_field_label: container?.name_field_label || 'Title',
            role_fields: container?.role_fields || ['Host', 'Guest'],
            guest_role_map: container?.guest_role_map || '',
            enable_sharing: !!container?.share_token,
            regenerate_token: false,
            one_per_weekend: Boolean(container?.one_per_weekend),
            enable_courses: Boolean(container?.enable_courses),
            guest_start_date: container?.guest_start_date || '',
            guest_end_date: container?.guest_end_date || '',
            contact_email: container?.contact_email || '',
            reminder_hours_before: container?.reminder_hours_before ?? 24,
            notify_on_submission: Boolean(container?.notify_on_submission),
        },
    });

    const [roles, setRoles] = useState(() =>
        (
            container?.role_fields ||
            (container?.container_type === 'schedule' ? ['Host', 'Guest'] : ['Assignee'])
        ).map(createEditableRole),
    );
    const containerType = useWatch({ control, name: 'container_type' });
    const enableSharing = useWatch({ control, name: 'enable_sharing' });

    const applyContainerTypeDefaults = (nextType: string) => {
        if (isEdit) return;
        const roleNames = roles.map((role) => role.value);
        if (
            (nextType === 'duty_roster' || nextType === 'roster') &&
            JSON.stringify(roleNames) === JSON.stringify(['Host', 'Guest'])
        ) {
            setRoles([createEditableRole('Assignee')]);
            setValue('role_fields', ['Assignee']);
            setValue('item_name_singular', 'Block');
            setValue('item_name_plural', 'Blocks');
            setValue('name_field_label', 'Block Name');
        } else if (
            nextType === 'schedule' &&
            JSON.stringify(roleNames) === JSON.stringify(['Assignee'])
        ) {
            setRoles(['Host', 'Guest'].map(createEditableRole));
            setValue('role_fields', ['Host', 'Guest']);
            setValue('item_name_singular', 'Event');
            setValue('item_name_plural', 'Events');
            setValue('name_field_label', 'Event Title');
        }
    };

    const handleRoleChange = (idx: number, val: string) => {
        const newRoles = roles.map((role, index) =>
            index === idx ? { ...role, value: val } : role,
        );
        setRoles(newRoles);
        setValue(
            'role_fields',
            newRoles.map((role) => role.value),
        );
    };
    const addRole = () => {
        const next = [...roles, createEditableRole('')];
        setRoles(next);
        setValue(
            'role_fields',
            next.map((role) => role.value),
        );
    };
    const removeRole = (idx: number) => {
        const next = roles.filter((_, index) => index !== idx);
        setRoles(next);
        setValue(
            'role_fields',
            next.map((role) => role.value),
        );
    };

    const descriptionChanged = Boolean(dirtyFields.description);
    const mutation = useMutation({
        mutationFn: async ({ data, descriptionChanged }: SettingsSave) => {
            const payload = rosterContainerPayload(data, roles);
            const savedContainer = isEdit
                ? await updateContainer(containerId, payload)
                : await createGroupContainer(groupId, payload);
            const rosterId = Number(savedContainer?.id || container?.id);
            if (!rosterId) throw new Error('The saved roster did not return an ID.');
            // Only an edited description is written: one that failed to load must not be saved empty.
            if (descriptionChanged)
                await updateRosterMetadata(groupId, rosterId, data.description || '');
            return savedContainer;
        },
        onSuccess: (savedContainer: RosterContainer) => {
            const rosterId = Number(savedContainer?.id || container?.id);
            queryClient.invalidateQueries({ queryKey: ['group-containers', groupId] });
            queryClient.invalidateQueries({ queryKey: ['roster-metadata', groupId, rosterId] });
            onClose();
        },
        onError: () => toast.error(__('Failed to save settings', 'iarf-network')),
    });

    const roleNames = JSON.stringify(roles.map((role) => role.value));
    const [openedRoleNames] = useState(roleNames);
    const requestClose = useGuardedClose(isDirty || roleNames !== openedRoleNames, onClose);
    const shareUrl = container?.share_url;

    return (
        <Dialog
            title={
                isEdit
                    ? __('Configure Plan', 'iarf-network')
                    : __('New Schedule/Roster', 'iarf-network')
            }
            onClose={() => void requestClose()}
            onSubmit={handleSubmit((data) => mutation.mutate({ data, descriptionChanged }))}
            submitLabel={
                mutation.isPending
                    ? __('Saving...', 'iarf-network')
                    : __('Save Settings', 'iarf-network')
            }
            submitDisabled={mutation.isPending || picturesPending}
            size="lg"
            bodyClassName="space-y-5 p-6"
        >
            <div className="mb-6 p-4 bg-gray-50 rounded-lg border border-gray-200">
                <label className="block text-xs font-bold text-gray-500 uppercase tracking-wide mb-3">
                    {__('Plan Type', 'iarf-network')}
                </label>
                <div className="flex gap-6">
                    <label className="flex items-center gap-2 cursor-pointer group">
                        <input
                            type="radio"
                            value="duty_roster"
                            {...register('container_type', {
                                onChange: (event) => applyContainerTypeDefaults(event.target.value),
                            })}
                            className="text-primary w-4 h-4"
                        />
                        <span className="text-sm font-bold text-gray-800 group-hover:text-primary transition-colors">
                            {__('Duty Roster', 'iarf-network')}
                        </span>
                    </label>
                    <label className="flex items-center gap-2 cursor-pointer group">
                        <input
                            type="radio"
                            value="schedule"
                            {...register('container_type', {
                                onChange: (event) => applyContainerTypeDefaults(event.target.value),
                            })}
                            className="text-primary w-4 h-4"
                        />
                        <span className="text-sm font-bold text-gray-800 group-hover:text-primary transition-colors">
                            {__('Event Schedule', 'iarf-network')}
                        </span>
                    </label>
                </div>
                <p className="text-xs text-gray-500 mt-2">
                    {containerType === 'schedule'
                        ? __(
                              'Schedules are for individual events (like classes or meetings) with specific start times that members can volunteer for.',
                              'iarf-network',
                          )
                        : __(
                              'Duty Rosters are blocks of time (like weeks or months) where members are assigned specific recurring roles.',
                              'iarf-network',
                          )}
                </p>
            </div>

            <div>
                <label
                    htmlFor="container-settings-modal-plan-name"
                    className="block text-xs font-bold text-gray-500 mb-1"
                >
                    {__('Plan Name *', 'iarf-network')}
                </label>
                <input
                    id="container-settings-modal-plan-name"
                    {...register('name', { required: true })}
                    className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                    placeholder={__('e.g., Sunday Service Roster', 'iarf-network')}
                />
            </div>

            <div>
                <label className="block text-xs font-bold text-gray-500 mb-1">
                    {__('Description', 'iarf-network')}
                </label>
                <Controller
                    name="description"
                    control={control}
                    render={({ field }) => (
                        <RichTextEditor
                            value={field.value || ''}
                            ariaLabel={__('Description', 'iarf-network')}
                            onChange={field.onChange}
                            placeholder={__(
                                'Explain the purpose of this roster and add any useful links or guidance.',
                                'iarf-network',
                            )}
                            minHeightClass="min-h-[160px]"
                        />
                    )}
                />
                <p className="text-xs text-gray-500 mt-1">
                    {__(
                        'Shown below the title when members open this plan. Links and basic formatting are supported.',
                        'iarf-network',
                    )}
                </p>
            </div>

            {containerType === 'schedule' && (
                <>
                    <div className="grid grid-cols-2 gap-4">
                        <div>
                            <label
                                htmlFor="container-settings-modal-item-singular"
                                className="block text-xs font-bold text-gray-500 mb-1"
                            >
                                {__('Item (Singular)', 'iarf-network')}
                            </label>
                            <input
                                id="container-settings-modal-item-singular"
                                {...register('item_name_singular')}
                                className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                                placeholder={__('e.g., Session', 'iarf-network')}
                            />
                        </div>
                        <div>
                            <label
                                htmlFor="container-settings-modal-items-plural"
                                className="block text-xs font-bold text-gray-500 mb-1"
                            >
                                {__('Items (Plural)', 'iarf-network')}
                            </label>
                            <input
                                id="container-settings-modal-items-plural"
                                {...register('item_name_plural')}
                                className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                                placeholder={__('e.g., Sessions', 'iarf-network')}
                            />
                        </div>
                    </div>
                    <div>
                        <label
                            htmlFor="container-settings-modal-title-field-label"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Title Field Label', 'iarf-network')}
                        </label>
                        <input
                            id="container-settings-modal-title-field-label"
                            {...register('name_field_label')}
                            className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                            placeholder={__('e.g., Theme / Topic', 'iarf-network')}
                        />
                        <p className="text-xs text-gray-500 mt-1">
                            {__(
                                'What to call the main text field for each item in the creation modal.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                </>
            )}

            {(containerType === 'duty_roster' || containerType === 'roster') && (
                <div className="p-4 bg-orange-50 border border-orange-100 rounded-lg">
                    <label className="block text-xs font-bold text-orange-800 mb-2 uppercase tracking-wide">
                        {__('Roster Configuration', 'iarf-network')}
                    </label>
                    <div>
                        <label
                            htmlFor="container-settings-modal-default-block-period"
                            className="block text-xs font-bold text-gray-600 mb-1"
                        >
                            {__('Default Block Period', 'iarf-network')}
                        </label>
                        <select
                            id="container-settings-modal-default-block-period"
                            {...register('period_type')}
                            className="w-full p-2 border border-gray-300 rounded bg-white focus:ring-1 focus:ring-primary focus:border-primary"
                        >
                            <option value="weekly">{__('Weekly', 'iarf-network')}</option>
                            <option value="monthly">{__('Monthly', 'iarf-network')}</option>
                            <option value="daily">{__('Daily', 'iarf-network')}</option>
                        </select>
                    </div>
                </div>
            )}

            <div>
                <label className="block text-xs font-bold text-gray-500 mb-2">
                    {__('Participant Roles', 'iarf-network')}
                </label>
                <div className="space-y-2">
                    {roles.map((role, idx) => (
                        <div key={role.id} className="flex gap-2">
                            <input
                                value={role.value}
                                aria-label={__('Role Name', 'iarf-network')}
                                onChange={(e) => handleRoleChange(idx, e.target.value)}
                                className="flex-1 p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                                placeholder={__('Role Name', 'iarf-network')}
                            />
                            <button
                                aria-label={__('Remove role', 'iarf-network')}
                                type="button"
                                onClick={() => removeRole(idx)}
                                className="text-red-500 hover:bg-red-50 px-2 rounded relative before:absolute before:-inset-1 before:content-['']"
                            >
                                <Icon name="times" />
                            </button>
                        </div>
                    ))}
                    <button
                        type="button"
                        onClick={addRole}
                        className="text-xs text-primary font-bold hover:underline"
                    >
                        {__('+ Add Role', 'iarf-network')}
                    </button>
                </div>
            </div>

            {containerType === 'schedule' && (
                <div className="p-4 bg-blue-50 border border-blue-100 rounded-lg space-y-4">
                    <label className="block text-xs font-bold text-blue-800 uppercase tracking-wide border-b border-blue-200 pb-2">
                        {__('Schedule Settings', 'iarf-network')}
                    </label>
                    <div>
                        <label
                            htmlFor="container-settings-modal-guest-mapping"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Guest Mapping', 'iarf-network')}
                        </label>
                        <select
                            id="container-settings-modal-guest-mapping"
                            {...register('guest_role_map')}
                            className="w-full p-2 border border-gray-300 rounded bg-white focus:ring-1 focus:ring-primary focus:border-primary"
                        >
                            <option value="">{__('-- No auto-assign --', 'iarf-network')}</option>
                            {roles.map((role) => (
                                <option key={role.id} value={role.value}>
                                    {role.value}
                                </option>
                            ))}
                        </select>
                        <p className="text-xs text-gray-500 mt-1">
                            {__(
                                'If using a public guest link, which role should they be assigned to automatically?',
                                'iarf-network',
                            )}
                        </p>
                    </div>

                    <div className="bg-white p-3 rounded border border-gray-200 shadow-sm">
                        <label className="flex items-center gap-2 cursor-pointer mb-2">
                            <input
                                type="checkbox"
                                {...register('enable_sharing')}
                                className="text-primary rounded focus:ring-primary"
                            />
                            <span className="font-bold text-sm text-gray-800">
                                {__('Enable Public Guest Link', 'iarf-network')}
                            </span>
                        </label>
                        {shareUrl && (
                            <div className="mt-2 space-y-2 bg-gray-50 p-2 rounded border border-gray-100">
                                <input
                                    readOnly
                                    aria-label={__('Public guest link', 'iarf-network')}
                                    value={shareUrl}
                                    className="w-full p-1.5 text-xs bg-white border border-gray-300 rounded text-gray-600 font-mono"
                                    onClick={(e) => (e.target as HTMLInputElement).select()}
                                />
                                <label className="flex items-center gap-2 cursor-pointer text-xs text-red-600 hover:text-red-700 font-bold">
                                    <input
                                        type="checkbox"
                                        {...register('regenerate_token')}
                                        className="rounded border-red-300 text-red-600 focus:ring-red-500"
                                    />{' '}
                                    {__('Regenerate Link (Invalidates old link)', 'iarf-network')}
                                </label>
                            </div>
                        )}
                    </div>

                    {enableSharing && (
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label
                                    htmlFor="container-settings-modal-guest-start-date"
                                    className="block text-xs font-bold text-gray-500 mb-1"
                                >
                                    {__('Guest Start Date', 'iarf-network')}
                                </label>
                                <input
                                    id="container-settings-modal-guest-start-date"
                                    type="date"
                                    {...register('guest_start_date')}
                                    className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                                />
                            </div>
                            <div>
                                <label
                                    htmlFor="container-settings-modal-guest-end-date"
                                    className="block text-xs font-bold text-gray-500 mb-1"
                                >
                                    {__('Guest End Date', 'iarf-network')}
                                </label>
                                <input
                                    id="container-settings-modal-guest-end-date"
                                    type="date"
                                    {...register('guest_end_date')}
                                    className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                                />
                            </div>
                            <label className="sm:col-span-2 flex items-center gap-2 cursor-pointer text-sm text-gray-700">
                                <input
                                    type="checkbox"
                                    {...register('one_per_weekend')}
                                    className="text-primary rounded focus:ring-primary"
                                />
                                {__('Keep only one public submission per weekend', 'iarf-network')}
                            </label>
                        </div>
                    )}

                    <div className="space-y-2">
                        <label className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                {...register('enable_courses')}
                                className="text-primary rounded focus:ring-primary"
                            />
                            <span className="text-sm text-gray-700">
                                {__(
                                    'Enable Course Grouping (Multi-session grouping)',
                                    'iarf-network',
                                )}
                            </span>
                        </label>
                        <label className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                {...register('notify_on_submission')}
                                className="text-primary rounded focus:ring-primary"
                            />
                            <span className="text-sm text-gray-700">
                                {__('Email manager on new guest submissions', 'iarf-network')}
                            </span>
                        </label>
                    </div>

                    <div>
                        <label
                            htmlFor="container-settings-modal-contact-email"
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Contact Email', 'iarf-network')}
                        </label>
                        <input
                            id="container-settings-modal-contact-email"
                            type="email"
                            {...register('contact_email')}
                            className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                            placeholder="admin@example.com"
                        />
                        <p className="text-xs text-gray-500 mt-1">
                            {__(
                                'Required if you want to receive submission notifications.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                </div>
            )}

            <div className="p-4 bg-gray-50 border border-gray-200 rounded-lg mt-4">
                <label className="block text-xs font-bold text-gray-500 uppercase tracking-wide mb-3">
                    {__('Notifications', 'iarf-network')}
                </label>
                <div>
                    <label
                        htmlFor="container-settings-modal-reminder-timing-hours-before"
                        className="block text-xs font-bold text-gray-500 mb-1"
                    >
                        {__('Reminder Timing (Hours Before)', 'iarf-network')}
                    </label>
                    <input
                        id="container-settings-modal-reminder-timing-hours-before"
                        type="number"
                        {...register('reminder_hours_before')}
                        className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                    />
                    <p className="text-xs text-gray-500 mt-1">
                        {__(
                            'How many hours before an item starts should volunteers be reminded? (Default: 24)',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </div>
        </Dialog>
    );
}
