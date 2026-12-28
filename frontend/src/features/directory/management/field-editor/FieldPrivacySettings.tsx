import { useId } from 'react';
import type { ProfileManagementState } from '../../fields/catalogue';
import { controlClass } from './fieldDraft';
import { __ } from '@/shared/i18n/wordpress';

interface Props {
    levels: ProfileManagementState['visibility_levels'];
    level: string;
    onLevelChange: (level: string) => void;
    memberChoice: boolean;
    onMemberChoiceChange: (allowed: boolean) => void;
}

/** Who sees a field, and whether members may decide that for themselves. */
export default function FieldPrivacySettings({
    levels,
    level,
    onLevelChange,
    memberChoice,
    onMemberChoiceChange,
}: Props) {
    const id = useId();
    return (
        <>
            <label className="block text-sm font-medium" htmlFor={`${id}-level`}>
                {__('Default visibility', 'iarf-network')}
                <select
                    id={`${id}-level`}
                    className={controlClass}
                    value={level}
                    onChange={(event) => onLevelChange(event.target.value)}
                >
                    {levels.map((entry) => (
                        <option key={entry.id} value={entry.id}>
                            {entry.label}
                        </option>
                    ))}
                </select>
            </label>
            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={memberChoice}
                    onChange={(event) => onMemberChoiceChange(event.target.checked)}
                />
                {__('Members can choose their own privacy', 'iarf-network')}
            </label>
            <p className="text-xs text-gray-600">
                {memberChoice
                    ? __('Choices that members made earlier are kept.', 'iarf-network')
                    : __(
                          'Everybody’s answer follows the default. Choices that members made earlier are kept, and apply again when members can choose.',
                          'iarf-network',
                      )}
            </p>
        </>
    );
}
