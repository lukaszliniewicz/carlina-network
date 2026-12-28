import { publicRoleLabel } from '../../../utils/contributorLabels';
import { useMemo, useState } from 'react';
import type { UseFormRegister, UseFormSetValue } from 'react-hook-form';
import Icon from '@/shared/components/Icon';
import {
    PUBLIC_COURSE_CONTRIBUTOR_ROLES,
    type CourseContributorFormValue,
    type CourseSessionContributorFormValue,
    type CourseSyllabusFormValues,
} from '../courseWizardTypes';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props {
    name: `items.${number}.contributors` | `items.${number}.occurrences.${number}.contributors`;
    roster?: CourseContributorFormValue[];
    assigned?: CourseSessionContributorFormValue[];
    register: UseFormRegister<CourseSyllabusFormValues>;
    setValue: UseFormSetValue<CourseSyllabusFormValues>;
    compact?: boolean;
}

/**
 * Ordered, reference-only assignment from the course public roster.
 * Course access and notification flags deliberately remain outside this UI.
 */
export default function SessionContributorSelector({
    name,
    roster = [],
    assigned = [],
    register,
    setValue,
    compact = false,
}: Props) {
    const [selection, setSelection] = useState('');
    const options = useMemo(() => roster, [roster]);

    const replace = (rows: CourseSessionContributorFormValue[]) => {
        setValue(
            name,
            rows.map((row, index) => ({
                library_author_id: Number(row.library_author_id),
                role: row.role,
                display_name: row.display_name || '',
                sort_order: index,
                name: row.name,
                photo_url: row.photo_url,
            })),
            { shouldDirty: true, shouldValidate: true },
        );
    };

    const add = () => {
        const [authorId, role] = selection.split(':');
        const person = options.find(
            (row) => Number(row.library_author_id) === Number(authorId) && row.role === role,
        );
        if (
            !person ||
            assigned.some(
                (row) => Number(row.library_author_id) === Number(authorId) && row.role === role,
            )
        )
            return;
        replace([...assigned, { ...person, display_name: person.display_name || '' }]);
        setSelection('');
    };

    const move = (index: number, delta: number) => {
        const target = index + delta;
        if (target < 0 || target >= assigned.length) return;
        const rows = [...assigned];
        [rows[index], rows[target]] = [rows[target], rows[index]];
        replace(rows);
    };

    // A sole contributor is inherited automatically. Keep any explicit exception
    // editable rather than hiding a different role or custom session credit.
    const sole = options.length === 1 ? options[0] : undefined;
    if (
        sole &&
        assigned.every(
            (person) =>
                Number(person.library_author_id) === Number(sole.library_author_id) &&
                person.role === sole.role &&
                (!person.display_name || person.display_name === sole.display_name),
        )
    )
        return null;

    return (
        <div
            className={`rounded-xl border border-indigo-100 bg-indigo-50/50 ${compact ? 'p-3' : 'p-4'}`}
        >
            <div className="mb-3">
                <div className="text-xs font-bold uppercase tracking-wide text-indigo-900">
                    {__('Session instructors / leaders', 'iarf-network')}
                </div>
                <p className="mt-1 text-xs leading-relaxed text-indigo-700">
                    {__(
                        'Choose one or more people for this session. With no explicit assignment, it inherits the parent session or full course team.',
                        'iarf-network',
                    )}
                </p>
            </div>

            <div className="space-y-2">
                {assigned.map((person, index) => (
                    <div
                        key={`${person.library_author_id}-${person.role}`}
                        className="flex flex-wrap items-center gap-2 rounded-lg border border-indigo-100 bg-white p-2"
                    >
                        <input
                            type="hidden"
                            {...register(`${name}.${index}.library_author_id`, {
                                valueAsNumber: true,
                            })}
                        />
                        <div className="min-w-[10rem] flex-1 text-sm font-bold text-gray-800">
                            {person.name ||
                                sprintf(
                                    __('Library author #%s', 'iarf-network'),
                                    person.library_author_id,
                                )}
                        </div>
                        <select
                            {...register(`${name}.${index}.role`)}
                            className="rounded border border-gray-300 bg-white px-2 py-1.5 text-xs"
                        >
                            {PUBLIC_COURSE_CONTRIBUTOR_ROLES.map((role) => (
                                <option key={role} value={role}>
                                    {publicRoleLabel(role)}
                                </option>
                            ))}
                        </select>
                        <input
                            {...register(`${name}.${index}.display_name`)}
                            className="w-36 rounded border border-gray-300 px-2 py-1.5 text-xs"
                            placeholder={__('Display label', 'iarf-network')}
                        />
                        <div className="flex items-center gap-1">
                            <button
                                type="button"
                                onClick={() => move(index, -1)}
                                disabled={index === 0}
                                className="p-1 text-gray-500 disabled:opacity-30"
                                aria-label={
                                    person.name
                                        ? sprintf(__('Move %s up', 'iarf-network'), person.name)
                                        : __('Move contributor up', 'iarf-network')
                                }
                            >
                                <Icon name="chevron-up" />
                            </button>
                            <button
                                type="button"
                                onClick={() => move(index, 1)}
                                disabled={index === assigned.length - 1}
                                className="p-1 text-gray-500 disabled:opacity-30"
                                aria-label={
                                    person.name
                                        ? sprintf(__('Move %s down', 'iarf-network'), person.name)
                                        : __('Move contributor down', 'iarf-network')
                                }
                            >
                                <Icon name="chevron-down" />
                            </button>
                            <button
                                type="button"
                                onClick={() =>
                                    replace(assigned.filter((_, rowIndex) => rowIndex !== index))
                                }
                                className="p-1 text-red-500"
                                aria-label={
                                    person.name
                                        ? sprintf(__('Remove %s', 'iarf-network'), person.name)
                                        : __('Remove contributor', 'iarf-network')
                                }
                            >
                                <Icon name="times" />
                            </button>
                        </div>
                    </div>
                ))}
            </div>

            <div className="mt-3 flex flex-col gap-2 sm:flex-row">
                <select
                    aria-label={__('Add a contributor from the course public team', 'iarf-network')}
                    value={selection}
                    onChange={(event) => setSelection(event.target.value)}
                    className="min-w-0 flex-1 rounded border border-gray-300 bg-white p-2 text-sm"
                >
                    <option value="">
                        {__('Select from the course public team…', 'iarf-network')}
                    </option>
                    {options.map((person) => (
                        <option
                            key={`${person.library_author_id}:${person.role}`}
                            value={`${person.library_author_id}:${person.role}`}
                        >
                            {person.name} — {publicRoleLabel(person.role)}
                        </option>
                    ))}
                </select>
                <button
                    type="button"
                    onClick={add}
                    disabled={!selection}
                    className="rounded bg-indigo-700 px-3 py-2 text-sm font-bold text-white disabled:opacity-40"
                >
                    {__('Add', 'iarf-network')}
                </button>
            </div>
            {options.length === 0 && (
                <p className="mt-2 text-xs text-amber-700">
                    {__(
                        'Add public contributors in the course identity step first.',
                        'iarf-network',
                    )}
                </p>
            )}
        </div>
    );
}
