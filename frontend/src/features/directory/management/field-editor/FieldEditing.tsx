import type { FieldSectionProps } from './fieldDraft';
import { __ } from '@/shared/i18n/wordpress';

const contexts = [
    ['registration', 'Registration form'],
    ['profile', 'Member profile'],
    ['admin', 'Admin editing'],
] as const;

interface Props extends FieldSectionProps {
    isNew: boolean;
    /** The account cannot do without this field, so it stays in use. */
    locked: boolean;
}

/** Where a field can be filled in, and whether it is still in use. */
export default function FieldEditing({ draft: { policy }, change, isNew, locked }: Props) {
    const set = (next: Partial<typeof policy>) =>
        change((draft) => ({ policy: { ...draft.policy, ...next } }));
    return (
        <fieldset className="space-y-3 rounded-lg border border-gray-200 p-4">
            <legend className="px-1 text-sm font-semibold">
                {__('Editing permissions', 'iarf-network')}
            </legend>
            <div className="flex flex-wrap gap-5">
                {contexts.map(([context, label]) => (
                    <label key={context} className="inline-flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={policy.edit_contexts.includes(context)}
                            onChange={(event) =>
                                set({
                                    edit_contexts: event.target.checked
                                        ? [...policy.edit_contexts, context]
                                        : policy.edit_contexts.filter((item) => item !== context),
                                })
                            }
                        />
                        {label}
                    </label>
                ))}
            </div>
            {!isNew && (
                <>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={policy.enabled}
                            disabled={locked}
                            onChange={(event) => set({ enabled: event.target.checked })}
                        />
                        {__('Allow editing', 'iarf-network')}
                    </label>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={policy.archived}
                            disabled={locked}
                            onChange={(event) => set({ archived: event.target.checked })}
                        />
                        {__(
                            'Archive field: hide it from members and keep stored values',
                            'iarf-network',
                        )}
                    </label>
                </>
            )}
        </fieldset>
    );
}
