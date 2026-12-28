import type { ReactNode } from 'react';
import type { XProfileField } from '@/api';
import { XProfileFieldDisplay } from '@/features/directory/components/XProfileRenderer';
import { __, sprintf } from '@/shared/i18n/wordpress';

/** A field the editor shows but cannot change, and why. */
export default function ReadOnlyField({
    field,
    aside,
}: {
    field: XProfileField;
    aside?: ReactNode;
}) {
    return (
        <div className="min-w-0 space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-x-3">
                <p className="text-sm font-semibold text-gray-800">
                    {field.is_required
                        ? sprintf(
                              /* translators: %s: the name of the profile field. */
                              __('%s · required', 'iarf-network'),
                              field.name,
                          )
                        : field.name}
                </p>
                {aside}
            </div>
            <div className="break-words text-sm text-gray-700">
                <XProfileFieldDisplay field={field} />
            </div>
            <p className="text-xs text-gray-500">
                {field.archived
                    ? __('Archived field. Its saved value is retained.', 'iarf-network')
                    : field.applicable === false
                      ? __('This field does not apply to this member type.', 'iarf-network')
                      : __('This field is read only.', 'iarf-network')}
            </p>
        </div>
    );
}
