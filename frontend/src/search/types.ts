import type { NetworkIdentity } from '../shared/utils/networkIdentity';
export type SearchScope = 'global' | 'group';

export interface SearchOpenOptions {
    scope?: SearchScope;
    groupId?: number;
    groupName?: string;
    groupSlug?: string;
    initialTerm?: string;
    trigger?: HTMLElement | null;
}

export interface SearchBridge {
    version: string;
    open(options?: SearchOpenOptions): Promise<void>;
    close(): Promise<void>;
}

export interface SearchClientSettings {
    root?: string;
    nonce?: string;
    nonce_url?: string;
    user_id?: number | string;
    app_root?: string;
    search_fallback_url?: string;
    localeContext?: { wpLocale?: string } | null;
    site_locale?: string;
    identity?: NetworkIdentity;
    /** The shared appearance token sheet, loaded only where the page's theme has not loaded it. */
    appearance_tokens_url?: string;
}

export interface SearchProviderDescriptor {
    key: string;
    label: string;
    /** The line shown under the source in the dialog, as the server words it for this scope. */
    description?: string;
    result_noun: string;
    icon: string;
    owner: string;
    contract_version: number;
    order: number;
    default_enabled: boolean;
    scope: SearchScope;
    cache: 'no-store';
    execution: 'local' | 'remote';
}

export interface SearchProviderStatus {
    key: string;
    status: 'complete' | 'unavailable' | 'not_selected';
    count: number;
    duration_ms: number;
    has_more?: boolean;
    limited?: boolean;
}

export interface SearchResult {
    id: string;
    resource_id: string;
    provider: string;
    provider_label: string;
    type: string;
    title: string;
    excerpt: string;
    url: string;
    image: string | null;
    image_srcset: string;
    image_width: number;
    image_height: number;
    image_alt: string;
    image_shape: 'square' | 'portrait' | 'circle' | 'landscape';
    meta: string;
    badges: string[];
}

export interface SearchResponse {
    results: SearchResult[];
    meta: {
        contract_version: number;
        request_id: string;
        scope: SearchScope;
        group_id: number | null;
        group_name: string;
        actor_class: 'anonymous' | 'restricted' | 'approved_member' | 'administrator';
        minimum_length: number;
        per_provider: number;
        page?: number;
        providers: SearchProviderDescriptor[];
        provider_status: SearchProviderStatus[];
        total: number;
        duration_ms: number;
        input_state: 'empty' | 'ready' | 'too_short';
    };
}

declare global {
    interface Window {
        IARFNetworkSearch?: SearchBridge;
        IARF_Search_Settings?: SearchClientSettings;
    }
}

export {};
