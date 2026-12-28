import { useRef, useState } from 'react';
import {
    createProfileField,
    previewProfileField,
    updateProfileField,
    type ConfigurationTokens,
} from '@/api/profileManagement';
import { confirmDialog } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorStatus, getCodedErrorMessage } from '@/shared/utils/errors';
import type {
    CreateFieldInput,
    FieldCommandResult,
    ManagedFieldState,
    UpdateFieldInput,
} from '../../fields/catalogue';

interface FieldSaveOptions {
    tokens: ConfigurationTokens;
    registrationOpen: boolean;
    onSaved: (result: FieldCommandResult) => void;
    onBusyChange: (busy: boolean) => void;
}

/** The app's sentences for the refusals a field save can meet, by the code the server gives beside each. */
function fieldSaveSentences(): Record<string, string> {
    return {
        google_required_field: __(
            'Google sign-in needs this field, so it must stay on and open to members. Remove it from the Google sign-in settings first.',
            'iarf-network',
        ),
        profile_management_conflict: __(
            'Profile settings changed. Reload settings and try again.',
            'iarf-network',
        ),
        profile_management_confirmation_required: __(
            'Review the changes and confirm them again before saving.',
            'iarf-network',
        ),
        profile_management_invalid: __(
            'Some field settings are not valid. Check them and try again.',
            'iarf-network',
        ),
        profile_management_not_found: __(
            'This field no longer exists. Reload the profile settings.',
            'iarf-network',
        ),
        profile_management_uncertain: __(
            'It is not certain that this was saved. Save it again.',
            'iarf-network',
        ),
        profile_management_unavailable: __(
            'Field changes are unavailable at the moment. Try again shortly.',
            'iarf-network',
        ),
        profile_registration_incompatible: __(
            'This change would make the published registration form unavailable. Close registration or update the form first.',
            'iarf-network',
        ),
    };
}

/**
 * Saves one field. When the server's answer is lost, the same request can be sent again with
 * the same key, and nothing else can be saved until its outcome is known.
 */
export function useFieldSave({
    tokens,
    registrationOpen,
    onSaved,
    onBusyChange,
}: FieldSaveOptions) {
    const [busy, setBusy] = useState(false);
    const [uncertain, setUncertain] = useState(false);
    const [error, setError] = useState('');
    const requestRef = useRef<(() => Promise<FieldCommandResult>) | null>(null);
    const heldRef = useRef({ busy: false, uncertain: false });

    const hold = (change: Partial<typeof heldRef.current>) => {
        heldRef.current = { ...heldRef.current, ...change };
        setBusy(heldRef.current.busy);
        setUncertain(heldRef.current.uncertain);
        onBusyChange(heldRef.current.busy || heldRef.current.uncertain);
    };
    const send = async (request: () => Promise<FieldCommandResult>) => {
        requestRef.current = request;
        try {
            const result = await request();
            hold({ uncertain: false });
            onSaved(result);
        } catch (failure: unknown) {
            const status = getApiErrorStatus(failure);
            hold({ uncertain: status === undefined || status >= 500 });
            setError(
                getCodedErrorMessage(
                    failure,
                    __(
                        'The field could not be saved. Your settings are still here.',
                        'iarf-network',
                    ),
                    fieldSaveSentences(),
                ),
            );
        }
    };
    const whileBusy = async (work: () => Promise<void>) => {
        if (heldRef.current.busy) return;
        hold({ busy: true });
        try {
            await work();
        } catch (failure: unknown) {
            setError(
                getCodedErrorMessage(
                    failure,
                    __('The field changes could not be reviewed.', 'iarf-network'),
                    fieldSaveSentences(),
                ),
            );
        } finally {
            hold({ busy: false });
        }
    };

    const create = (input: CreateFieldInput) =>
        whileBusy(async () => {
            setError('');
            const key = crypto.randomUUID();
            await send(() => createProfileField(input, tokens, key));
        });

    const update = (state: ManagedFieldState, patch: UpdateFieldInput) =>
        whileBusy(async () => {
            setError('');
            const { compatible, impact } = await previewProfileField(
                state.field_key,
                patch,
                tokens,
            );
            if (!compatible && registrationOpen) {
                setError(
                    __(
                        'This change would make the published registration form unavailable. Close registration or update the form first.',
                        'iarf-network',
                    ),
                );
                return;
            }
            if (
                impact.requires_confirmation &&
                !(await confirmDialog({
                    title: __('Review field changes', 'iarf-network'),
                    message: impact.summary.join('\n\n'),
                    confirmLabel: __('Save field settings', 'iarf-network'),
                }))
            )
                return;
            const captured = structuredClone(patch);
            const key = crypto.randomUUID();
            await send(() =>
                updateProfileField(state.field_key, captured, tokens, impact.token, key),
            );
        });

    const retry = () =>
        whileBusy(async () => {
            if (requestRef.current) await send(requestRef.current);
        });

    return { busy, uncertain, error, create, update, retry, isBusy: () => heldRef.current.busy };
}
