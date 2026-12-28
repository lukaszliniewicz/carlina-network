import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { saveGoogleSettings, type GoogleSettingsState } from '@/api/registrationSettings';
import type { CatalogueField } from '../../fields/catalogue';
import { Button } from '@/shared/components/ui';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';

export default function GoogleIdentitySettings({
    state,
    fields,
    saved,
}: {
    state: GoogleSettingsState;
    fields: CatalogueField[];
    saved: (state: GoogleSettingsState) => void;
}) {
    const [settings, setSettings] = useState(state.settings);
    const [message, setMessage] = useState('');
    const eligible = fields.filter(
        (field) =>
            field.policy.enabled &&
            !field.policy.archived &&
            field.policy.edit_contexts.includes('registration') &&
            field.policy.edit_contexts.includes('profile') &&
            (!field.member_types.length || field.member_types.includes('null')) &&
            field.kind &&
            [
                'text',
                'textarea',
                'phone',
                'url',
                'number',
                'date',
                'single_choice',
                'multi_choice',
            ].includes(field.kind),
    );
    const missing = settings.required_fields.filter(
        (key) => !eligible.some((field) => field.field_key === key),
    );
    const mutation = useMutation({
        // The panel shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: () => saveGoogleSettings(settings, state.revision),
        onSuccess: (result) => {
            saved(result);
            setMessage(__('Google sign-in settings saved.', 'iarf-network'));
        },
    });
    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                setMessage('');
                mutation.mutate();
            }}
            className="space-y-5 rounded-xl border border-gray-200 bg-white p-5 sm:p-7"
        >
            <h2 className="text-xl font-semibold">{__('Google sign-in', 'iarf-network')}</h2>
            <p className="text-sm text-gray-600">
                {__(
                    'People can use Google to authenticate, then complete the published registration form. Account approval follows the policy above.',
                    'iarf-network',
                )}
            </p>
            <div className="rounded-lg bg-gray-50 p-4 text-sm">
                <p className="font-medium">
                    {state.provider.configured
                        ? __('OAuth client configured', 'iarf-network')
                        : __('OAuth client not configured', 'iarf-network')}
                </p>
                {!state.provider.configured && (
                    <p className="mt-2 text-gray-600">
                        {__(
                            'An administrator must create a Google OAuth web client, define its client ID and secret as the constants IARF_GOOGLE_CLIENT_ID and IARF_GOOGLE_CLIENT_SECRET in wp-config.php, and allow the redirect URI below in that client before enabling sign-in.',
                            'iarf-network',
                        )}
                    </p>
                )}
                {state.provider.callback_url && (
                    <p className="mt-2 break-all text-gray-600">
                        {interpolate(
                            /* translators: <uri/> is the redirect address, shown in code. */ __(
                                'Authorized redirect URI: <uri/>',
                                'iarf-network',
                            ),
                            {
                                uri: <code>{state.provider.callback_url}</code>,
                            },
                        )}
                    </p>
                )}
            </div>
            <fieldset disabled={mutation.isPending} className="space-y-5">
                <label className="flex items-start gap-3 text-sm">
                    <input
                        type="checkbox"
                        checked={settings.enabled}
                        disabled={!state.provider.configured && !settings.enabled}
                        onChange={(e) => setSettings({ ...settings, enabled: e.target.checked })}
                        className="mt-1"
                    />
                    <span>
                        {__('Offer Google sign-in', 'iarf-network')}
                        <br />
                        <span className="text-gray-600">
                            {__('Email and password sign-in remains available.', 'iarf-network')}
                        </span>
                    </span>
                </label>
                <fieldset className="space-y-3">
                    <legend className="mb-2 text-sm font-semibold">
                        {__('Always require these profile fields', 'iarf-network')}
                    </legend>
                    <p className="text-sm text-gray-600">
                        {__(
                            'New Google accounts must supply valid values before creation. Fields already required by the registration form remain required.',
                            'iarf-network',
                        )}
                    </p>
                    {eligible.map((field) => (
                        <label key={field.field_key} className="flex items-start gap-3 text-sm">
                            <input
                                type="checkbox"
                                checked={settings.required_fields.includes(field.field_key)}
                                onChange={(e) =>
                                    setSettings({
                                        ...settings,
                                        required_fields: e.target.checked
                                            ? [...settings.required_fields, field.field_key]
                                            : settings.required_fields.filter(
                                                  (key) => key !== field.field_key,
                                              ),
                                    })
                                }
                                className="mt-1"
                            />
                            <span>
                                {field.name}
                                <span className="ml-2 text-gray-500">{field.group.name}</span>
                            </span>
                        </label>
                    ))}
                    {!eligible.length && (
                        <p className="text-sm text-gray-600">
                            {__(
                                'Enable registration and profile editing on a field to include it here.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {missing.map((key) => (
                        <label key={key} className="flex items-center gap-3 text-sm text-red-700">
                            <input
                                type="checkbox"
                                checked
                                onChange={() =>
                                    setSettings({
                                        ...settings,
                                        required_fields: settings.required_fields.filter(
                                            (value) => value !== key,
                                        ),
                                    })
                                }
                            />
                            {sprintf(
                                __(
                                    'Unavailable field: %1$s. Clear it before saving.',
                                    'iarf-network',
                                ),
                                key,
                            )}
                        </label>
                    ))}
                </fieldset>
                <label className="flex items-start gap-3 text-sm">
                    <input
                        type="checkbox"
                        checked={settings.apply_to_existing}
                        onChange={(e) =>
                            setSettings({ ...settings, apply_to_existing: e.target.checked })
                        }
                        className="mt-1"
                    />
                    <span>
                        {__(
                            'Apply completion requirements to existing linked accounts',
                            'iarf-network',
                        )}
                        <br />
                        <span className="text-gray-600">
                            {__(
                                'Approved members with missing or invalid required values must complete them before using member features. Unlinked accounts keep their current access.',
                                'iarf-network',
                            )}
                        </span>
                    </span>
                </label>
                <Button type="submit" variant="primary" disabled={missing.length > 0}>
                    {mutation.isPending
                        ? __('Saving…', 'iarf-network')
                        : __('Save Google settings', 'iarf-network')}
                </Button>
            </fieldset>
            {mutation.error && (
                <p role="alert" className="text-sm text-red-700">
                    {getApiErrorMessage(
                        mutation.error,
                        __(
                            'The settings could not be saved. Reload before trying again.',
                            'iarf-network',
                        ),
                    )}
                </p>
            )}
            {message && (
                <p role="status" className="text-sm text-green-800">
                    {message}
                </p>
            )}
        </form>
    );
}
