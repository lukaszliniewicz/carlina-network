import { useId, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { getCourseTranslationAssignees } from '@/api';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { assigneeRequestParams } from './translationAssigneeQuery';

type Props = {
    courseId: number;
    label: string;
    value: number;
    onChange: (userId: number) => void;
    emptyLabel: string;
    enabled?: boolean;
    compact?: boolean;
};

const FIELD_CLASS =
    'mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium normal-case tracking-normal text-gray-900';
const COMPACT_FIELD_CLASS =
    'mt-1 w-full rounded-lg border border-gray-300 bg-white px-2 py-2 text-xs font-normal normal-case tracking-normal text-gray-800';
const HINT_CLASS = 'mt-1 text-xs font-normal normal-case tracking-normal text-gray-500';

/**
 * A person picker for translators, reviewers and invitees. The name typed is searched among
 * approved accounts, 20 people at a time, and the person already chosen stays in the list.
 */
export default function TranslationAssigneeSelect({
    courseId,
    label,
    value,
    onChange,
    emptyLabel,
    enabled = true,
    compact = false,
}: Props) {
    const fieldId = useId();
    const [typed, setTyped] = useState('');
    const search = useDebouncedValue(typed.trim(), 250);
    const { data, isFetching } = useQuery({
        queryKey: ['lms-course-translation-assignees', courseId, search, value],
        queryFn: () =>
            getCourseTranslationAssignees(courseId, assigneeRequestParams(search, value)),
        enabled: enabled && courseId > 0,
        placeholderData: keepPreviousData,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const users = data?.users ?? [];
    const fieldClass = compact ? COMPACT_FIELD_CLASS : FIELD_CLASS;

    return (
        <div className="text-[11px] font-bold uppercase tracking-wide text-gray-500">
            <label htmlFor={`${fieldId}-select`}>{label}</label>
            <input
                id={`${fieldId}-search`}
                type="search"
                value={typed}
                onChange={(event) => setTyped(event.target.value)}
                placeholder={__('Search by name...', 'iarf-network')}
                aria-label={__('Search by name...', 'iarf-network')}
                className={fieldClass}
            />
            <select
                id={`${fieldId}-select`}
                value={value}
                onChange={(event) => onChange(Number(event.target.value))}
                className={fieldClass}
            >
                <option value={0}>{emptyLabel}</option>
                {users.map((user) => (
                    <option key={user.id} value={user.id}>
                        {user.display_name}
                    </option>
                ))}
            </select>
            {data?.truncated ? (
                <p className={HINT_CLASS}>
                    {__(
                        /* translators: Shown under a name search when more people match than the list shows. */
                        'More people match. Type more of the name to narrow the list.',
                        'iarf-network',
                    )}
                </p>
            ) : null}
            {!isFetching && search !== '' && users.length === 0 ? (
                <p className={HINT_CLASS}>
                    {__(
                        /* translators: Shown under a name search that found nobody. */
                        'No one matches this name.',
                        'iarf-network',
                    )}
                </p>
            ) : null}
        </div>
    );
}
