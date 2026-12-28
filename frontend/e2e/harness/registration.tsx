import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { AxiosError } from 'axios';
import client from '../../src/api/client';
import Register from '../../src/features/directory/pages/Register';
import FeedbackHost from '../../src/shared/feedback/FeedbackHost';
import '../../src/index.css';
import '../../src/shared/appearance/appearance.css';

let attempts = 0;
client.defaults.adapter = async (config) => {
    if (config.method !== 'post' || config.url !== 'iarf/v1/register') {
        throw new Error(`Unexpected fixture request: ${config.method} ${config.url}`);
    }
    attempts += 1;
    const payload = JSON.parse(config.data);
    document.dispatchEvent(new CustomEvent('registration-preview-submit', { detail: payload }));
    const response = {
        data: { success: true, message: 'Fixture registration accepted.' },
        status: 200,
        statusText: 'OK',
        headers: {},
        config,
    };
    if (new URLSearchParams(window.location.search).has('failure') && attempts === 1) {
        throw new AxiosError('Fixture failure', 'ERR_BAD_RESPONSE', config, undefined, {
            ...response,
            status: 503,
            data: { message: 'Temporary failure. Please try again.' },
        });
    }
    return response;
};

function RegistrationPreview() {
    const [payload, setPayload] = useState<Record<string, unknown> | null>(null);
    useEffect(() => {
        const onSubmit = (event: Event) => setPayload((event as CustomEvent).detail);
        document.addEventListener('registration-preview-submit', onSubmit);
        return () => document.removeEventListener('registration-preview-submit', onSubmit);
    }, []);
    return (
        <>
            <div className="bg-blue-50 p-3 text-center text-sm text-gray-700">
                Local preview: no accounts are created and no emails are sent.
            </div>
            <Register />
            {payload && (
                <pre
                    data-testid="registration-payload"
                    className="mx-auto max-w-3xl overflow-auto p-4 text-xs"
                >
                    {JSON.stringify({ ...payload, password: '[redacted]' }, null, 2)}
                </pre>
            )}
            <FeedbackHost />
        </>
    );
}

createRoot(document.getElementById('root')!).render(
    <QueryClientProvider client={new QueryClient()}>
        <RegistrationPreview />
    </QueryClientProvider>,
);
