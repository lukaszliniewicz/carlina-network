import type { FieldConstraints, ValueKind } from './schema';

export interface ProfilePolicy {
    enabled: boolean;
    archived: boolean;
    edit_contexts: ('registration' | 'profile' | 'admin')[];
    validation: FieldConstraints;
    retired_choices: string[];
    choice_source?:
        | null
        | { kind: 'catalogue'; key: string }
        | { kind: 'fixed'; options: { value: string; label: string }[] };
    choice_labels?: { value: string; label: string }[];
    presentation?: {
        widget: 'auto' | 'select' | 'searchable_select' | 'tiles' | 'checkboxes' | 'chips';
        width: 'full' | 'half';
    };
}

export interface CatalogueField {
    field_key: string;
    semantic_role: string | null;
    source: { provider: 'buddypress'; field_id: number };
    name: string;
    description: string;
    group: { id: number; name: string; order: number };
    order: number;
    native_type: string;
    kind: ValueKind | null;
    native_required: boolean;
    supports_required: boolean;
    supports_options: boolean;
    choices: { id: number; value: string; label: string; order: number; is_default: boolean }[];
    visibility: { default_visibility: string; allow_custom_visibility: string };
    member_types: string[];
    wp_user_key: string | null;
    policy: ProfilePolicy;
}

export interface ProfileCatalogue {
    configuration_revision: string;
    native_signature: string;
    catalogue_revision: string;
    fields: Record<string, CatalogueField>;
}

export interface NativeFieldDefinition {
    id: number;
    group_id: number;
    native_type: string;
    name: string;
    description: string;
    native_required: boolean;
    order: number;
    choices: { id: number; value: string; order: number; default: boolean }[];
    visibility: { default_visibility: string; allow_custom_visibility: string };
    member_types: string[];
    can_delete: boolean;
    supports_required: boolean;
    supports_options: boolean;
    wp_user_key: string | null;
    management_revision: string;
}

export interface RegistrationIntegrations {
    choice_sources: Record<string, string[]>;
    /** Choices are plain strings or labelled values; choice_source controls resolve on the server. */
    controls: Record<
        string,
        {
            label: string;
            help: string;
            kind: ValueKind;
            choices: (string | { value: string; label: string })[];
            /** Profile fields this control fills; asking them again on the form is an error. */
            profile_outputs?: string[];
        }
    >;
    consents: Record<string, { label: string; help: string }>;
}

export interface ProfileManagementState {
    catalogue: ProfileCatalogue;
    groups: { id: number; name: string; order: number }[];
    visibility_levels: { id: string; label: string }[];
    /** What a field can be to the site, and the field that already is each. */
    semantic_roles: { role: string; label: string; field_key: string | null }[];
    member_types: { id: string; label: string }[];
    integrations: RegistrationIntegrations;
}

export interface ManagedFieldState {
    field_key: string;
    definition: NativeFieldDefinition;
    policy: ProfilePolicy;
    configuration_revision: string;
    native_signature: string;
}

export type NativeDefinitionPatch = Pick<
    NativeFieldDefinition,
    'name' | 'description' | 'native_required' | 'order' | 'visibility' | 'member_types'
> & { choices: { id: number; value: string; order: number }[] };

export interface CreateFieldInput {
    definition: {
        group_id: number;
        native_type: string;
        name: string;
        description: string;
        order: number;
        choices: { value: string }[];
    };
    policy: ProfilePolicy;
    semantic_role?: string;
}

export interface UpdateFieldInput {
    definition: NativeDefinitionPatch | null;
    policy: ProfilePolicy;
    /** Sent only when it changes; null takes the role away. */
    semantic_role?: string | null;
}

export interface FieldImpact {
    token: string;
    requires_confirmation: boolean;
    active_form_items: string[];
    summary: string[];
}

export interface FieldPreview {
    compatible: boolean;
    impact: FieldImpact;
    errors: Record<string, string>;
}

export interface FieldCommandResult {
    success: true;
    field_key: string;
    field_id: number;
    configuration_revision: string;
    native_signature: string;
    catalogue_revision: string;
    impact: FieldImpact;
    replayed?: boolean;
}
