import type { AssessmentItem } from '@/api';
import { __, _n, sprintf } from '../../../../../shared/i18n/wordpress.ts';

// A chosen option is stored by its uuid; the attempt's snapshot carries the option's text.
const optionText = (uuid: unknown, item?: Pick<AssessmentItem, 'options'>) => {
    const key = String(uuid);
    return item?.options?.find((option) => option.option_uuid === key)?.option_text || key;
};

export const responseText = (response: unknown, item?: Pick<AssessmentItem, 'options'>) => {
    if (response == null) return __('No response', 'iarf-network');
    if (typeof response === 'string' || typeof response === 'number') return String(response);
    if (Array.isArray(response))
        return response.map(String).join(', ') || __('No response', 'iarf-network');
    if (typeof response === 'object') {
        const value = response as Record<string, unknown>;
        if (typeof value.text === 'string')
            return value.text || __('No written response', 'iarf-network');
        if (typeof value.selected_option_uuid === 'string')
            return value.selected_option_uuid
                ? optionText(value.selected_option_uuid, item)
                : __('No response', 'iarf-network');
        if (Array.isArray(value.selected_option_uuids))
            return (
                value.selected_option_uuids.map((uuid) => optionText(uuid, item)).join(', ') ||
                __('No response', 'iarf-network')
            );
        if (Array.isArray(value.artifact_ids))
            return sprintf(
                /* translators: %d: the number of files submitted with an answer. */
                _n(
                    '%d submitted file',
                    '%d submitted files',
                    value.artifact_ids.length,
                    'iarf-network',
                ),
                value.artifact_ids.length,
            );
    }
    return JSON.stringify(response);
};

/** An answer with no text, no choice and no file. The server scores it zero, so it needs no points. */
export const responseIsEmpty = (response: unknown): boolean => {
    if (response == null) return true;
    if (typeof response !== 'object') return String(response).trim() === '';
    return Object.values(response).every((value) =>
        Array.isArray(value) ? value.length === 0 : String(value ?? '').trim() === '',
    );
};

// The queue filter calls the graded state "Finalised"; the badge must use
// the same word rather than the raw status name.
export const statusLabel = (status: string): string => {
    switch (status) {
        case 'graded':
            return __('Finalised', 'iarf-network');
        case 'auto_graded':
            return __('auto graded', 'iarf-network');
        case 'in_progress':
            return __('in progress', 'iarf-network');
        case 'needs_grading':
            return __('needs grading', 'iarf-network');
        case 'returned':
            return __('returned', 'iarf-network');
        case 'submitted':
            return __('submitted', 'iarf-network');
        case 'voided':
            return __('voided', 'iarf-network');
        default:
            return status.replaceAll('_', ' ');
    }
};

export const statusClass = (status: string) => {
    if (status === 'graded' || status === 'auto_graded') return 'bg-emerald-50 text-emerald-700';
    if (status === 'returned') return 'bg-violet-50 text-violet-700';
    if (status === 'voided') return 'bg-red-50 text-red-700';
    return 'bg-amber-50 text-amber-800';
};
