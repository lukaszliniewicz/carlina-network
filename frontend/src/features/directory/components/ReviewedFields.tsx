import type { XProfileField } from '@/api/members';
import { __ } from '@/shared/i18n/wordpress';
import { hasProfileValue } from './profileValue';
import { XProfileFieldDisplay } from './XProfileRenderer';

const isLong = ({ type }: XProfileField) => type === 'textarea' || type === 'wp-biography';

const fieldNotes = (field: XProfileField) =>
    [
        field.is_required && __('required', 'iarf-network'),
        field.archived && __('archived', 'iarf-network'),
        field.applicable === false && __('does not apply to this member type', 'iarf-network'),
    ]
        .filter(Boolean)
        .join(', ');

/** What the member filled in, then one line naming what they left empty. */
export default function ReviewedFields({
    fields,
    allFields,
}: {
    fields: XProfileField[];
    allFields: XProfileField[];
}) {
    const empty = fields.filter((field) => !hasProfileValue(field));
    return (
        <>
            <dl className="grid gap-x-6 gap-y-5 sm:grid-cols-2">
                {fields.filter(hasProfileValue).map((field) => (
                    <div
                        key={field.id}
                        className={`min-w-0 ${isLong(field) ? 'sm:col-span-2' : ''}`}
                    >
                        <dt className="mb-1 text-xs font-semibold text-gray-500">
                            {field.name.trim()}
                            {fieldNotes(field) && (
                                <span className="font-normal"> · {fieldNotes(field)}</span>
                            )}
                        </dt>
                        <dd className="m-0 break-words text-sm text-gray-900">
                            <XProfileFieldDisplay field={field} allFields={allFields} />
                        </dd>
                    </div>
                ))}
            </dl>
            {empty.length > 0 && (
                <p className="mt-4 text-sm text-gray-500">
                    <span className="font-semibold">{__('Not provided:', 'iarf-network')}</span>{' '}
                    {empty
                        .map((field) =>
                            fieldNotes(field)
                                ? `${field.name.trim()} (${fieldNotes(field)})`
                                : field.name.trim(),
                        )
                        .join(', ')}
                </p>
            )}
        </>
    );
}
