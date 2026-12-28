import type { UpdateMemberProfileResponse } from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import { profileFieldSentence } from '../../fields/profileErrorMessages';

/** What to say under each field after a save that was refused, or stored only in part. */
export function profileFieldErrors(
    refused: Record<string, unknown> | undefined,
    answer: UpdateMemberProfileResponse | undefined,
    codes?: Record<string, unknown>,
): Record<string, string> {
    const errors: Record<string, string> = Object.fromEntries(
        Object.keys(refused ?? {})
            .filter((key) => typeof refused?.[key] === 'string')
            .map((key) => {
                const code = codes?.[key];
                return [key, profileFieldSentence(typeof code === 'string' ? code : undefined)];
            }),
    );
    if (answer?.success !== false) return errors;
    for (const key of answer.failed ?? [])
        errors[key] = __('This field could not be saved. Your edit is still here.', 'iarf-network');
    for (const key of answer.pending ?? [])
        errors[key] = __('This field has not been saved yet.', 'iarf-network');
    const { failed = [], pending = [] } = answer.visibility ?? {};
    for (const key of [...failed, ...pending])
        errors[key] ??= __(
            'Who can see this field has not changed yet. Save again to retry.',
            'iarf-network',
        );
    return errors;
}
