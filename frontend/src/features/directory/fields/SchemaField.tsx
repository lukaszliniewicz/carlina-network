import { useId, type ReactNode } from 'react';
import { __, sprintf } from '@/shared/i18n/wordpress';
import CopyText from './CopyText';
import ChoiceControl from './controls/ChoiceControl';
import { choiceControlFor } from './controls/controlTypes';
import ScalarControl from './controls/ScalarControl';
import type { FieldControlProps } from './controls/controlTypes';
import type { CompiledField, FieldValue } from './schema';
import { localiseCountryOptions } from '@/shared/i18n/countryNames';
import { localiseLanguageOptions } from '@/shared/i18n/languageNames';

interface SchemaFieldProps {
    field: CompiledField;
    value: FieldValue | undefined;
    onChange: (value: FieldValue) => void;
    required?: boolean;
    error?: string;
    disabled?: boolean;
    preview?: boolean;
    validateRequired?: boolean;
    namePrefix?: 'registration' | 'profile';
    savedChoices?: string[];
    containerId?: string;
    excludedChoices?: string[];
    /** A visible note under the field, such as which conflicting choice was just cleared. */
    notice?: string;
    /** Shown at the end of the label's row, such as who sees the answer. */
    aside?: ReactNode;
    /** A button beside the box, such as one that takes a link away. */
    action?: ReactNode;
}

export default function SchemaField({
    field,
    value,
    onChange,
    required = field.required,
    error,
    disabled = false,
    preview = false,
    validateRequired = required,
    namePrefix = 'registration',
    savedChoices = [],
    containerId,
    excludedChoices = [],
    notice,
    aside,
    action,
}: SchemaFieldProps) {
    const id = useId();
    const helpId = `${id}-help`;
    const errorId = `${id}-error`;
    const describedBy =
        [field.help && helpId, error && errorId].filter(Boolean).join(' ') || undefined;
    const choiceControl =
        field.choices.length > 0 || ['single_choice', 'multi_choice'].includes(field.value_kind);
    const unavailable = (choiceControl ? savedChoices : []).filter(
        (saved) => !field.choices.some((choice) => choice.value === saved),
    );
    const offered =
        field.widget === 'country_picker'
            ? localiseCountryOptions(field.choices)
            : localiseLanguageOptions(field.choices);
    const choices = [
        ...offered,
        ...unavailable.map((saved) => ({
            value: saved,
            label: sprintf(
                /* translators: %s: a saved answer that is no longer one of the offered choices. */
                __('%s (saved value)', 'iarf-network'),
                saved,
            ),
        })),
    ];
    const label = (
        <>
            {field.label}
            {required && (
                <>
                    <span className="ml-1 text-red-700" aria-hidden="true">
                        *
                    </span>
                    <span className="sr-only"> {__('(required)', 'iarf-network')}</span>
                </>
            )}
        </>
    );
    const help = field.help ? (
        <p id={helpId} className="whitespace-pre-line text-sm leading-relaxed text-gray-600">
            <CopyText text={field.help} />
        </p>
    ) : null;
    const consent = field.kind === 'consent' && field.value_kind === 'boolean';
    const ownLabel =
        consent || (choiceControl && choiceControlFor(field, choices.length) === 'tiles');
    const props: FieldControlProps = {
        field,
        value,
        onChange,
        label,
        help: ownLabel && !consent ? help : undefined,
        choices,
        unavailable: [...unavailable, ...excludedChoices],
        excluded: excludedChoices,
        preview,
        input: {
            id,
            name: `${namePrefix}[${namePrefix === 'registration' ? field.id : field.key}]`,
            disabled,
            required: validateRequired,
            'aria-invalid': !!error,
            'aria-describedby': describedBy,
        },
    };
    return (
        <div
            id={containerId}
            className={`min-w-0 space-y-2.5 ${aside ? 'field-with-aside' : ''} ${field.presentation?.width === 'half' ? '' : '@xl:col-span-2'}`}
            data-field-id={field.id}
        >
            {!ownLabel && (
                <label htmlFor={id} className="block text-base font-semibold text-gray-900">
                    {label}
                </label>
            )}
            {!ownLabel && help}
            {consent ? (
                <label
                    htmlFor={id}
                    className="flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 bg-gray-50 p-4"
                >
                    <input
                        {...props.input}
                        type="checkbox"
                        required={false}
                        checked={value === true}
                        onChange={(event) => onChange(event.target.checked)}
                        className="mt-1 h-4 w-4 shrink-0 accent-primary"
                    />
                    <span className="text-base font-medium text-gray-800">{label}</span>
                </label>
            ) : choiceControl ? (
                <ChoiceControl {...props} />
            ) : (
                <div className="flex gap-2">
                    <div className="min-w-0 flex-1">
                        <ScalarControl {...props} />
                    </div>
                    {action}
                </div>
            )}
            {consent && help}
            {notice && <p className="text-sm text-gray-700">{notice}</p>}
            {error && (
                <p id={errorId} className="text-sm font-medium text-red-700">
                    {error}
                </p>
            )}
            {aside && <div className="field-aside">{aside}</div>}
        </div>
    );
}
