import { useId } from 'react';
import type { ProfileManagementState } from '../../fields/catalogue';
import { controlClass, type FieldSectionProps } from './fieldDraft';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props extends FieldSectionProps {
    memberTypes: ProfileManagementState['member_types'];
}

/** Which kinds of member have this field at all. */
export default function FieldAudience({ draft, change, memberTypes: registered }: Props) {
    const id = useId();
    const { memberTypes } = draft;
    const everyone = memberTypes.length === 0;
    const nobody = memberTypes.includes('_none');
    const set = (next: string[]) => change(() => ({ memberTypes: next }));
    const options = [
        ...registered,
        { id: 'null', label: __('Members without a type', 'iarf-network') },
        ...memberTypes
            .filter((token) => token !== 'null' && !registered.some((item) => item.id === token))
            .map((token) => ({
                id: token,
                label: sprintf(__('%1$s (no longer registered)', 'iarf-network'), token),
            })),
    ];
    return (
        <>
            <label className="block text-sm font-medium" htmlFor={`${id}-types`}>
                {__('Available to', 'iarf-network')}
                <select
                    id={`${id}-types`}
                    className={controlClass}
                    value={everyone ? 'all' : nobody ? 'none' : 'selected'}
                    onChange={({ target }) =>
                        set(
                            target.value === 'all'
                                ? []
                                : target.value === 'none'
                                  ? ['_none']
                                  : ['null'],
                        )
                    }
                >
                    <option value="all">{__('Everyone', 'iarf-network')}</option>
                    <option value="selected">{__('Selected member types', 'iarf-network')}</option>
                    <option value="none">{__('No member types', 'iarf-network')}</option>
                </select>
            </label>
            {!everyone && !nobody && (
                <div className="flex flex-wrap gap-4">
                    {options.map((item) => (
                        <label key={item.id} className="inline-flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={memberTypes.includes(item.id)}
                                onChange={({ target }) => {
                                    const next = target.checked
                                        ? [...memberTypes, item.id]
                                        : memberTypes.filter((token) => token !== item.id);
                                    set(next.length > 0 ? next : ['_none']);
                                }}
                            />
                            {item.label}
                        </label>
                    ))}
                </div>
            )}
        </>
    );
}
