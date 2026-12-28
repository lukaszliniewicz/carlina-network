import { toast } from '@/shared/feedback';
import React, { useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import { getAdminZoomSettings, updateAdminZoomSettings, type AdminZoomSettingsUpdate } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { LoadFailed } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';

export default function AdminZoom() {
    const { register, handleSubmit, reset } = useForm<AdminZoomSettingsUpdate>();
    const queryClient = useQueryClient();

    const settingsQuery = useQuery({
        queryKey: ['admin-zoom'],
        queryFn: () => getAdminZoomSettings(),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const settings = settingsQuery.data;

    useEffect(() => {
        if (settings) {
            reset({
                account_id: settings.account_id || '',
                client_id: settings.client_id || '',
                host_user: settings.host_user || '',
                waiting_room: !!settings.waiting_room,
                join_before_host: !!settings.join_before_host,
            });
        }
    }, [settings, reset]);

    const mutation = useMutation({
        mutationFn: updateAdminZoomSettings,
        onSuccess: async () => {
            await queryClient.invalidateQueries({ queryKey: ['admin-zoom'] });
            toast.success(__('Zoom settings saved', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                `Failed to save settings: ${getApiErrorMessage(error, __('Unknown error', 'iarf-network'))}`,
            ),
    });

    if (settingsQuery.isPending)
        return <div className="p-8">{__('Loading settings...', 'iarf-network')}</div>;
    // A blank form here would let someone save empty credentials over the saved ones.
    if (settingsQuery.isLoadingError)
        return (
            <div className="max-w-2xl mx-auto py-8">
                <LoadFailed
                    query={settingsQuery}
                    message={__('The Zoom settings could not be loaded.', 'iarf-network')}
                />
            </div>
        );

    return (
        <div className="max-w-2xl mx-auto py-8">
            <h1 className="text-2xl font-bold font-heading text-primary mb-6">
                {__('Zoom Integration Settings', 'iarf-network')}
            </h1>

            <form
                onSubmit={handleSubmit((data) => mutation.mutate(data))}
                className="bg-white p-8 rounded-xl border border-gray-200 shadow-sm space-y-6"
            >
                <div className="bg-blue-50 border border-blue-100 rounded-lg p-4 text-sm text-blue-800">
                    <p className="mb-2">
                        {interpolate(
                            /* translators: <app/> is the name of the Zoom app type, shown in bold. */
                            __('<app/> is required.', 'iarf-network'),
                            {
                                app: (
                                    <strong>
                                        {__('Server-to-Server OAuth App', 'iarf-network')}
                                    </strong>
                                ),
                            },
                        )}
                    </p>
                    <ol className="list-decimal list-inside space-y-1 ml-1">
                        <li>
                            {__('Go to', 'iarf-network')}{' '}
                            <a
                                href="https://marketplace.zoom.us/"
                                target="_blank"
                                rel="noreferrer"
                                className="underline"
                            >
                                {__('Zoom Marketplace', 'iarf-network')}
                            </a>
                        </li>
                        <li>{__('Create a "Server-to-Server OAuth" app', 'iarf-network')}</li>
                        <li>
                            {__(
                                'Store secrets in protected host configuration and enter only the non-secret IDs below',
                                'iarf-network',
                            )}
                        </li>
                    </ol>
                </div>

                <div>
                    <label
                        htmlFor="admin-zoom-account-id"
                        className="block text-sm font-bold text-gray-700 mb-1"
                    >
                        {__('Account ID', 'iarf-network')}
                    </label>
                    <input
                        id="admin-zoom-account-id"
                        {...register('account_id')}
                        className="w-full p-3 border border-gray-300 rounded-lg font-mono text-sm"
                    />
                </div>

                <div>
                    <label
                        htmlFor="admin-zoom-client-id"
                        className="block text-sm font-bold text-gray-700 mb-1"
                    >
                        {__('Client ID', 'iarf-network')}
                    </label>
                    <input
                        id="admin-zoom-client-id"
                        {...register('client_id')}
                        className="w-full p-3 border border-gray-300 rounded-lg font-mono text-sm"
                    />
                </div>

                <div>
                    <label
                        htmlFor="admin-zoom-meeting-host"
                        className="block text-sm font-bold text-gray-700 mb-1"
                    >
                        {__('Meeting host', 'iarf-network')}
                    </label>
                    <input
                        id="admin-zoom-meeting-host"
                        {...register('host_user')}
                        disabled={settings?.host_user_managed}
                        placeholder={__('Licensed Zoom user ID or email', 'iarf-network')}
                        className="w-full p-3 border border-gray-300 rounded-lg font-mono text-sm disabled:bg-gray-100"
                    />
                    <p className="mt-1 text-xs text-gray-500">
                        {interpolate(
                            /* translators: <me/> is the special value me, shown in code. */
                            __(
                                'Standalone and generated private meetings are created for this licensed user. Course and group meetings are created under the owner of the Zoom app, whatever is entered here. The special value <me/> is not accepted for Server-to-Server OAuth.',
                                'iarf-network',
                            ),
                            { me: <code>{__('me', 'iarf-network')}</code> },
                        )}
                        {settings?.host_user_managed
                            ? ' ' +
                              __(
                                  'This value is managed by protected host configuration.',
                                  'iarf-network',
                              )
                            : ''}
                    </p>
                </div>

                <fieldset className="space-y-4">
                    <legend className="block text-sm font-bold text-gray-700 mb-2">
                        {__('Meeting room', 'iarf-network')}
                    </legend>
                    <label className="flex items-start gap-3 text-sm text-gray-700">
                        <input type="checkbox" className="mt-1" {...register('waiting_room')} />
                        <span>
                            <span className="block font-bold">
                                {__('Waiting room', 'iarf-network')}
                            </span>
                            <span className="block text-xs text-gray-500">
                                {__(
                                    'People wait until the host admits them. Applies to meetings created from now on.',
                                    'iarf-network',
                                )}
                            </span>
                        </span>
                    </label>
                    <label className="flex items-start gap-3 text-sm text-gray-700">
                        <input type="checkbox" className="mt-1" {...register('join_before_host')} />
                        <span>
                            <span className="block font-bold">
                                {__('People may join before the host', 'iarf-network')}
                            </span>
                            <span className="block text-xs text-gray-500">
                                {__(
                                    'When off, nobody can enter a meeting before its host has joined. Applies to meetings created from now on.',
                                    'iarf-network',
                                )}
                            </span>
                        </span>
                    </label>
                </fieldset>

                <div>
                    <div className="flex items-center justify-between gap-4 rounded-lg border border-gray-200 bg-gray-50 p-4">
                        <div>
                            <div className="block text-sm font-bold text-gray-700 mb-1">
                                {__('Client Secret', 'iarf-network')}
                            </div>
                            <p className="text-xs text-gray-500">
                                {__(
                                    'Managed in protected host configuration; it is never accepted or returned by this application.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                        <span
                            className={`shrink-0 rounded-full px-3 py-1 text-xs font-bold ${settings?.client_secret_configured ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'}`}
                        >
                            {settings?.client_secret_configured
                                ? __('Configured', 'iarf-network')
                                : __('Not configured', 'iarf-network')}
                        </span>
                    </div>
                </div>

                <div className="pt-6 border-t border-gray-100">
                    <div className="flex items-center justify-between gap-4">
                        <div>
                            <div className="block text-sm font-bold text-gray-700 mb-1">
                                {__('Webhook Secret Token', 'iarf-network')}
                            </div>
                            <p className="text-xs text-gray-500">
                                {__(
                                    'Required for every Zoom webhook and managed in protected host configuration; its value is never returned here.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                        <span
                            className={`shrink-0 rounded-full px-3 py-1 text-xs font-bold ${settings?.webhook_secret_configured ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'}`}
                        >
                            {settings?.webhook_secret_configured
                                ? __('Configured', 'iarf-network')
                                : __('Not configured', 'iarf-network')}
                        </span>
                    </div>
                </div>

                <div className="flex justify-end pt-4">
                    <button
                        type="submit"
                        disabled={mutation.isPending}
                        className="bg-primary text-white px-8 py-3 rounded-lg font-bold hover:opacity-90 disabled:opacity-50"
                    >
                        {mutation.isPending
                            ? __('Saving...', 'iarf-network')
                            : __('Save Settings', 'iarf-network')}
                    </button>
                </div>
            </form>
        </div>
    );
}
