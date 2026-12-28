import { addRestLocale } from '../../api/restLocale';
import { fetchWithSessionKey } from '../../api/sessionKey';

type ShellSettings = {
    root?: string;
} & Record<string, unknown>;

const getSettings = (): ShellSettings => (window.IARF_Settings || {}) as ShellSettings;

function getRestRoot(root?: string) {
    try {
        return new URL(root || '/wp-json/', window.location.origin).toString();
    } catch {
        return `${window.location.origin}/wp-json/`;
    }
}

async function shellRestResponse(path: string, init: RequestInit = {}): Promise<Response> {
    const settings = getSettings();
    const root = getRestRoot(settings.root);
    const url = addRestLocale(new URL(path.replace(/^\/+/, ''), root));

    const response = await fetchWithSessionKey(url, {
        ...init,
        headers: {
            Accept: 'application/json',
            ...(init.body ? { 'Content-Type': 'application/json' } : {}),
            ...init.headers,
        },
    });

    if (!response.ok) {
        throw new Error(`Shell REST request failed: ${response.status}`);
    }

    return response;
}

async function shellRestRequest<T>(path: string, init: RequestInit = {}): Promise<T> {
    const response = await shellRestResponse(path, init);
    return response.json() as Promise<T>;
}

export async function shellRestGet<T>(path: string, signal?: AbortSignal): Promise<T> {
    return shellRestRequest<T>(path, { signal });
}

export async function shellRestPost<T>(
    path: string,
    body: unknown,
    signal?: AbortSignal,
): Promise<T> {
    return shellRestRequest<T>(path, {
        method: 'POST',
        keepalive: true,
        signal,
        body: JSON.stringify(body),
    });
}

export async function shellRestPatch<T>(path: string, body: unknown): Promise<T> {
    return shellRestRequest<T>(path, { method: 'PATCH', body: JSON.stringify(body) });
}

export async function shellRestDelete<T>(path: string, signal?: AbortSignal): Promise<T> {
    return shellRestRequest<T>(path, { method: 'DELETE', keepalive: true, signal });
}
