import { useId } from 'react';
import { TextField } from '@/shared/components/ui';
import type { FieldConstraints } from '../../fields/schema';
import { controlClass, type FieldSectionProps } from './fieldDraft';
import { __ } from '@/shared/i18n/wordpress';

/** Limits on a text or number answer. */
export default function FieldLimits({
    draft: { type, policy },
    change,
    hasFormat,
}: FieldSectionProps & { hasFormat: boolean }) {
    const id = useId();
    const isNumber = type === 'number';
    const set = (next: FieldConstraints) =>
        change((draft) => ({ policy: { ...draft.policy, validation: next } }));
    return (
        <fieldset className="space-y-4 rounded-lg border border-gray-200 p-4">
            <legend className="px-1 text-sm font-semibold">
                {__('Validation', 'iarf-network')}
            </legend>
            {hasFormat && (
                <label className="block text-sm font-medium" htmlFor={`${id}-format`}>
                    {__('Value format', 'iarf-network')}
                    <select
                        id={`${id}-format`}
                        className={controlClass}
                        value={policy.validation.format ?? 'native'}
                        onChange={(event) =>
                            set({
                                ...policy.validation,
                                format: event.target.value as FieldConstraints['format'],
                            })
                        }
                    >
                        <option value="native">
                            {__('Default for this field', 'iarf-network')}
                        </option>
                        <option value="email">{__('Email address', 'iarf-network')}</option>
                        <option value="url">{__('Website address', 'iarf-network')}</option>
                    </select>
                </label>
            )}
            <div className="grid gap-4 sm:grid-cols-2">
                {(isNumber
                    ? (['min_number', 'max_number'] as const)
                    : (['min_length', 'max_length'] as const)
                ).map((key) => (
                    <label key={key} className="text-sm font-medium" htmlFor={`${id}-${key}`}>
                        {key.startsWith('min')
                            ? isNumber
                                ? __('Minimum value', 'iarf-network')
                                : __('Minimum characters', 'iarf-network')
                            : isNumber
                              ? __('Maximum value', 'iarf-network')
                              : __('Maximum characters', 'iarf-network')}
                        <TextField
                            id={`${id}-${key}`}
                            type="number"
                            min={isNumber ? undefined : 0}
                            step={isNumber ? 'any' : 1}
                            value={policy.validation[key] ?? ''}
                            onChange={({ target }) => {
                                const { [key]: _removed, ...rest } = policy.validation;
                                set(
                                    target.value === ''
                                        ? rest
                                        : { ...rest, [key]: Number(target.value) },
                                );
                            }}
                        />
                    </label>
                ))}
            </div>
        </fieldset>
    );
}
