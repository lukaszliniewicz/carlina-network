import { useId, useState } from 'react';
import type { ContactAudience, ContactPeople } from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import MemberPicker from './MemberPicker';
import type { PickerPerson } from './MemberPicker';
import { FieldError } from './contactUi';
import { describeAudienceChoice } from './whoCanSee';

type Role = ContactAudience['roles'][number];

/** Who may see (or edit) something: two role ticks and named members, with a live sentence. */
export default function AudiencePicker({
    legend,
    value,
    onChange,
    people,
    groupId,
    currentUserId,
    action = 'see',
    lockedUsers = [],
    options,
    membersLabel,
    error,
    note,
    disabled = false,
    showSummary = true,
    onPerson,
}: {
    legend: string;
    value: ContactAudience;
    onChange: (value: ContactAudience) => void;
    people: ContactPeople;
    groupId: number;
    currentUserId: number;
    action?: 'see' | 'edit';
    lockedUsers?: number[];
    options?: PickerPerson[];
    membersLabel?: string;
    error?: string;
    note?: string;
    disabled?: boolean;
    /** The sentence under the picker reads "…will see this": right for one contact or label, not for the group's own settings. */
    showSummary?: boolean;
    onPerson?: (person: PickerPerson) => void;
}) {
    const summaryId = useId();
    const [picked, setPicked] = useState<ContactPeople>({});
    const toggleRole = (role: Role, checked: boolean) => {
        const roles = checked
            ? [...value.roles.filter((item) => item !== role), role]
            : value.roles.filter((item) => item !== role);
        onChange({ ...value, roles });
    };
    const knownPeople = options
        ? Object.fromEntries(
              options.map((person) => [String(person.id), { ...person, member: true }]),
          )
        : {};
    const allPeople = { ...knownPeople, ...picked, ...people };

    return (
        <fieldset className="space-y-3" disabled={disabled}>
            <legend className="text-sm font-medium text-gray-800">{legend}</legend>
            <div className="space-y-1">
                <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                    <input
                        type="checkbox"
                        className="h-4 w-4 rounded text-primary"
                        checked={value.roles.includes('members')}
                        onChange={(event) => toggleRole('members', event.target.checked)}
                    />
                    {membersLabel || __('All members who can see contacts', 'iarf-network')}
                </label>
                <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                    <input
                        type="checkbox"
                        className="h-4 w-4 rounded text-primary"
                        checked={value.roles.includes('moderators')}
                        onChange={(event) => toggleRole('moderators', event.target.checked)}
                    />
                    {__('Moderators and admins', 'iarf-network')}
                </label>
            </div>
            <div>
                <p className="mb-1.5 text-sm text-gray-700">
                    {__('And these people', 'iarf-network')}
                </p>
                <MemberPicker
                    groupId={groupId}
                    value={value.users}
                    people={allPeople}
                    options={options}
                    currentUserId={currentUserId}
                    locked={lockedUsers}
                    disabled={disabled}
                    describedBy={showSummary ? summaryId : undefined}
                    label={__('Named people', 'iarf-network')}
                    onChange={(users, person) => {
                        if (person) {
                            setPicked((current) => ({
                                ...current,
                                [String(person.id)]: { ...person, member: true },
                            }));
                            onPerson?.(person);
                        }
                        onChange({ ...value, users: [...new Set([...lockedUsers, ...users])] });
                    }}
                />
            </div>
            {showSummary && (
                <p id={summaryId} className="text-sm text-gray-600" aria-live="polite">
                    {describeAudienceChoice(value, allPeople, currentUserId, action)}
                </p>
            )}
            {note && <p className="text-sm text-amber-700">{note}</p>}
            <FieldError message={error} />
        </fieldset>
    );
}
