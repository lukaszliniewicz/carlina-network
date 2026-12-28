import { useId } from 'react';
import type { ProfileManagementState } from '../../fields/catalogue';
import { controlClass, type FieldDraft, type FieldSectionProps } from './fieldDraft';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props extends FieldSectionProps {
    management: ProfileManagementState;
    fieldKey: string | null;
}

/** What a new field needs so that its answer turns up in the right place. */
function presetFor(role: string, label: string, draft: FieldDraft): Partial<FieldDraft> {
    const name = draft.name.trim() === '' ? label : draft.name;
    const keep = { name, choices: [] };
    if (role.startsWith('link.')) return { ...keep, type: 'url' };
    if (role === 'languages')
        return {
            ...keep,
            type: 'multiselectbox',
            policy: {
                ...draft.policy,
                choice_source: { kind: 'catalogue', key: 'core.languages' },
                choice_labels: [],
            },
        };
    return { name };
}

export default function FieldPurpose({ draft, change, management, fieldKey }: Props) {
    const id = useId();
    const isNew = fieldKey === null;
    const available = management.semantic_roles.filter(
        ({ role }) => isNew || !role.startsWith('link.') || draft.type === 'url',
    );
    return (
        <div>
            <label className="block text-sm font-medium" htmlFor={`${id}-role`}>
                {__('What is this field?', 'iarf-network')}
            </label>
            <select
                id={`${id}-role`}
                className={controlClass}
                value={draft.role ?? ''}
                aria-describedby={`${id}-role-help`}
                onChange={(event) => {
                    const role = event.target.value || null;
                    const label = available.find((item) => item.role === role)?.label ?? '';
                    change((current) => ({
                        ...(isNew && role ? presetFor(role, label, current) : {}),
                        role,
                    }));
                }}
            >
                <option value="">{__('Something else', 'iarf-network')}</option>
                {available.map((item) => {
                    const holder =
                        item.field_key && item.field_key !== fieldKey
                            ? management.catalogue.fields[item.field_key]?.name
                            : undefined;
                    return (
                        <option key={item.role} value={item.role} disabled={holder !== undefined}>
                            {holder === undefined
                                ? item.label
                                : sprintf(
                                      /* translators: %1$s is the purpose's label, %2$s is the name of the field that uses it. */ __(
                                          '%1$s (used by %2$s)',
                                          'iarf-network',
                                      ),
                                      item.label,
                                      holder,
                                  )}
                        </option>
                    );
                })}
            </select>
            <p id={`${id}-role-help`} className="mt-1 text-xs text-gray-600">
                {__(
                    'This puts the answer in its place, such as a country beside the member’s name or a website under Links. Only one field can have each.',
                    'iarf-network',
                )}
            </p>
        </div>
    );
}
