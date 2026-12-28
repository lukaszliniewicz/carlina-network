import type { CompiledRegistrationSchema } from '../../fields/schema';
import type { registrationFieldState } from '../../fields/registrationFieldState';
import { __ } from '@/shared/i18n/wordpress';

export default function RuleTestResults({
    schema,
    state,
}: {
    schema: CompiledRegistrationSchema;
    state: ReturnType<typeof registrationFieldState>;
}) {
    return (
        <details className="mx-4 mb-5 rounded-lg border border-gray-200 bg-gray-50 p-4 sm:mx-7">
            <summary className="cursor-pointer text-sm font-semibold text-gray-900">
                {__('Test rule results', 'iarf-network')}
            </summary>
            <p className="mt-3 text-xs leading-relaxed text-gray-600">
                {__(
                    'Change the preview answers to check visibility, requirements and excluded choices.',
                    'iarf-network',
                )}
            </p>
            <ul className="mt-4 space-y-3 text-sm">
                {schema.sections
                    .flatMap((section) => section.items)
                    .filter((field) => field.kind !== 'account')
                    .map((field) => (
                        <li key={field.id}>
                            <span className="font-medium">{field.label}</span>:{' '}
                            {!state.visible.has(field.id)
                                ? __('Hidden', 'iarf-network')
                                : state.required.has(field.id)
                                  ? __('Visible and required', 'iarf-network')
                                  : __('Visible and optional', 'iarf-network')}
                            {state.excludedChoices[field.id]?.length > 0 && (
                                <p className="mt-1 text-xs text-gray-600">
                                    {__('Unavailable:', 'iarf-network')}{' '}
                                    {state.excludedChoices[field.id]
                                        .map(
                                            (value) =>
                                                field.choices.find(
                                                    (choice) => choice.value === value,
                                                )?.label ?? value,
                                        )
                                        .join(', ')}
                                </p>
                            )}
                            {state.selectionErrors[field.id] && (
                                <p className="mt-1 text-xs text-red-700">
                                    {state.selectionErrors[field.id]}
                                </p>
                            )}
                        </li>
                    ))}
            </ul>
        </details>
    );
}
