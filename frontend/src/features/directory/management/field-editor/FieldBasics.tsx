import { useId } from 'react';
import { TextField } from '@/shared/components/ui';
import type { ProfileManagementState } from '../../fields/catalogue';
import { controlClass, fieldKinds, hasChoices, type FieldSectionProps } from './fieldDraft';
import { __ } from '@/shared/i18n/wordpress';

interface Props extends FieldSectionProps {
    management: ProfileManagementState;
    isNew: boolean;
    editable: boolean;
}

export default function FieldBasics({ draft, change, management, isNew, editable }: Props) {
    const id = useId();
    return (
        <>
            <div className="grid gap-4 sm:grid-cols-2">
                <label className="text-sm font-medium" htmlFor={`${id}-name`}>
                    {__('Field name', 'iarf-network')}
                    <TextField
                        id={`${id}-name`}
                        value={draft.name}
                        onChange={(event) => {
                            const name = event.target.value;
                            change(() => ({ name }));
                        }}
                        maxLength={200}
                        required
                        disabled={!editable}
                    />
                </label>
                <label className="text-sm font-medium" htmlFor={`${id}-group`}>
                    {__('Profile group', 'iarf-network')}
                    <select
                        id={`${id}-group`}
                        className={controlClass}
                        value={draft.groupId}
                        onChange={(event) => {
                            const groupId = Number(event.target.value);
                            change(() => ({ groupId }));
                        }}
                        disabled={!isNew}
                    >
                        {management.groups.map((group) => (
                            <option key={group.id} value={group.id}>
                                {group.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="text-sm font-medium" htmlFor={`${id}-type`}>
                    {__('Field type', 'iarf-network')}
                    <select
                        id={`${id}-type`}
                        className={controlClass}
                        value={draft.type}
                        disabled={!isNew || Boolean(draft.role?.startsWith('link.'))}
                        onChange={(event) => {
                            const type = event.target.value;
                            // Choices carry over between the one-choice and several-choice types.
                            change((previous) => ({
                                type,
                                choices:
                                    hasChoices(type) && hasChoices(previous.type)
                                        ? previous.choices
                                        : [],
                                policy: {
                                    ...previous.policy,
                                    validation: { format: 'native' },
                                    retired_choices: [],
                                },
                            }));
                        }}
                    >
                        {!fieldKinds.some(([kind]) => kind === draft.type) && (
                            <option value={draft.type}>{draft.type}</option>
                        )}
                        {fieldKinds.map(([kind, label]) => (
                            <option key={kind} value={kind}>
                                {label}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="text-sm font-medium" htmlFor={`${id}-order`}>
                    {__('Position in group', 'iarf-network')}
                    <TextField
                        id={`${id}-order`}
                        type="number"
                        min={0}
                        max={1000000}
                        step={1}
                        value={draft.order}
                        onChange={(event) => {
                            const order = Number(event.target.value);
                            change(() => ({ order }));
                        }}
                        disabled={!editable}
                    />
                </label>
            </div>
            <div>
                <label className="block text-sm font-medium" htmlFor={`${id}-help`}>
                    {__('Help text', 'iarf-network')}
                </label>
                <textarea
                    id={`${id}-help`}
                    className={controlClass}
                    rows={3}
                    maxLength={4000}
                    value={draft.description}
                    onChange={(event) => {
                        const description = event.target.value;
                        change(() => ({ description }));
                    }}
                    disabled={!editable}
                />
            </div>
        </>
    );
}
