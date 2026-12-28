import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import {
    saveRegistrationPolicy,
    type RegistrationPolicy,
    type SettingsState,
} from '@/api/registrationSettings';
import { Button } from '@/shared/components/ui';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';

export default function RegistrationPolicySettings({
    state,
    saved,
}: {
    state: SettingsState<RegistrationPolicy>;
    saved: (state: SettingsState<RegistrationPolicy>) => void;
}) {
    const [settings, setSettings] = useState(state.settings);
    const [message, setMessage] = useState('');
    const mutation = useMutation({
        // The panel shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: () => saveRegistrationPolicy(settings, state.revision),
        onSuccess: (result) => {
            saved(result);
            setMessage(__('Registration policy saved.', 'iarf-network'));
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
            <h2 className="text-xl font-semibold">
                {__('Account approval and notifications', 'iarf-network')}
            </h2>
            <p className="text-sm text-gray-600">
                {__(
                    'These settings apply to newly submitted registrations. Existing accounts retain their approval status.',
                    'iarf-network',
                )}
            </p>
            <fieldset disabled={mutation.isPending} className="space-y-5">
                <label className="block space-y-2 text-sm font-medium">
                    {__('Approval', 'iarf-network')}
                    <select
                        value={settings.approval_mode}
                        onChange={(e) =>
                            setSettings({
                                ...settings,
                                approval_mode:
                                    e.target.value === 'automatic' ? 'automatic' : 'manual',
                            })
                        }
                        className="block w-full rounded-lg border border-gray-300 bg-white p-3"
                    >
                        <option value="manual">{__('Administrator review', 'iarf-network')}</option>
                        <option value="automatic">
                            {__('Automatic approval', 'iarf-network')}
                        </option>
                    </select>
                </label>
                <label className="flex items-start gap-3 text-sm">
                    <input
                        type="checkbox"
                        checked={settings.confirm_email}
                        onChange={(e) =>
                            setSettings({ ...settings, confirm_email: e.target.checked })
                        }
                        className="mt-1"
                    />
                    <span>
                        {__(
                            'People confirm their e-mail address before the account is approved',
                            'iarf-network',
                        )}
                        <br />
                        <span className="text-gray-600">
                            {__(
                                'After signing up, people receive an e-mail with a link and cannot use the Network until they open it.',
                                'iarf-network',
                            )}
                        </span>
                    </span>
                </label>
                <label className="block space-y-2 text-sm font-medium">
                    {__('Account notifications', 'iarf-network')}
                    <select
                        value={settings.notifications}
                        onChange={(e) =>
                            setSettings({
                                ...settings,
                                notifications:
                                    e.target.value === 'native'
                                        ? 'native'
                                        : e.target.value === 'none'
                                          ? 'none'
                                          : 'review',
                            })
                        }
                        className="block w-full rounded-lg border border-gray-300 bg-white p-3"
                    >
                        <option value="review">
                            {__('Registration and review notices', 'iarf-network')}
                        </option>
                        <option value="native">
                            {__('WordPress account notices', 'iarf-network')}
                        </option>
                        <option value="none">
                            {__('No registration notices', 'iarf-network')}
                        </option>
                    </select>
                </label>
                <label className="flex items-start gap-3 text-sm">
                    <input
                        type="checkbox"
                        checked={settings.newsletter_integration}
                        onChange={(e) =>
                            setSettings({ ...settings, newsletter_integration: e.target.checked })
                        }
                        className="mt-1"
                    />
                    <span>
                        {__('Enable the newsletter integration', 'iarf-network')}
                        <br />
                        <span className="text-gray-600">
                            {__(
                                'Newsletter consent stays optional and separate from account approval.',
                                'iarf-network',
                            )}
                        </span>
                    </span>
                </label>
                <Button type="submit" variant="primary">
                    {mutation.isPending
                        ? __('Saving…', 'iarf-network')
                        : __('Save registration policy', 'iarf-network')}
                </Button>
            </fieldset>
            {mutation.error && (
                <p role="alert" className="text-sm text-red-700">
                    {getApiErrorMessage(
                        mutation.error,
                        __(
                            'The policy could not be saved. Reload before trying again.',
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
