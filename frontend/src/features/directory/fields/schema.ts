export type FieldValue = string | number | boolean | string[];
export type ValueKind =
    | 'text'
    | 'textarea'
    | 'phone'
    | 'url'
    | 'number'
    | 'date'
    | 'single_choice'
    | 'multi_choice'
    | 'boolean'
    | 'email'
    | 'password';

export type FieldCondition =
    | { item_id: string; op: 'eq' | 'neq'; value: string | number | boolean }
    | { item_id: string; op: 'contains' | 'not_contains'; value: string }
    | { item_id: string; op: 'answered' | 'not_answered' }
    | { all: FieldCondition[] }
    | { any: FieldCondition[] };

export interface FieldConstraints {
    format?: 'native' | 'email' | 'url';
    min_length?: number;
    max_length?: number;
    min_number?: number;
    max_number?: number;
}

export interface SelectionRules {
    min?: number | null;
    max?: number | null;
    exclusive_groups?: string[][];
    exclude_when?: { values: string[]; when: FieldCondition }[];
}

/** A titled set of choices on one question. Values not in any group follow the groups. */
export interface ChoiceGroup {
    title: string;
    description: string;
    values: string[];
}

/** Form-level presentation of an item; copy may contain [text](https://…) or [text](/path) links. */
export interface ItemPresentation {
    width: 'full' | 'half';
    choice_groups?: ChoiceGroup[];
    choice_descriptions?: { value: string; description: string }[];
}

export interface CompiledField {
    id: string;
    kind: 'account' | 'profile' | 'control' | 'consent';
    key: string;
    value_kind: ValueKind;
    label: string;
    help: string;
    required: boolean;
    native_required: boolean;
    when: FieldCondition | null;
    required_when: FieldCondition | null;
    widget: string;
    choices: { value: string; label: string }[];
    constraints: FieldConstraints;
    selection?: SelectionRules;
    presentation?: ItemPresentation;
}

type FieldVisibilitySummary = Record<
    string,
    { level: 'public' | 'loggedin' | 'friends' | 'adminsonly'; can_change: boolean }
>;

export interface CompiledRegistrationSchema {
    privacy_policy_url?: string;
    schema_version: 1 | 2;
    form_key: 'main';
    title: string;
    description: string;
    revision: string;
    catalogue_revision: string;
    sections: { id: string; title: string; description: string; items: CompiledField[] }[];
    /** Who will see each profile answer, by item. Missing when the server cannot tell. */
    field_visibility?: FieldVisibilitySummary;
}

type ItemCopy = { id: string; label?: string; help?: string };
type ConditionalItem = {
    required: boolean;
    when?: FieldCondition;
    required_when?: FieldCondition;
    selection?: SelectionRules;
    presentation?: ItemPresentation;
};
export type CompositionItem = ItemCopy &
    (
        | { kind: 'account'; account_key: 'username' | 'email' | 'password' | 'confirm_password' }
        | (ConditionalItem & {
              kind: 'profile';
              field_key: string;
              widget?: 'default' | 'country_picker';
              choice_source?: string;
          })
        | (ConditionalItem & { kind: 'control'; control_key: string })
        | { kind: 'consent'; consent_key: string; required?: boolean }
    );

export interface FormComposition {
    schema_version: 1 | 2;
    form_key: 'main';
    title: string;
    description: string;
    sections: { id: string; title: string; description: string; items: CompositionItem[] }[];
}

export interface CompilationResult {
    ok: boolean;
    schema: CompiledRegistrationSchema | null;
    error_code: string | null;
    errors: Record<string, string>;
    /** Codes for refusals the screen words itself, by field key; `errors` keeps the server's English. */
    codes?: Record<string, string>;
    /** Parameters for those codes, by field key. */
    params?: Record<string, { label?: string }>;
    field_visibility?: FieldVisibilitySummary | null;
}

export interface RegistrationAdminState {
    configuration_revision: string;
    native_signature: string;
    catalogue_revision: string;
    enabled: boolean;
    draft: FormComposition | null;
    draft_compilation: CompilationResult;
    active_revision: string | null;
    active_composition: FormComposition | null;
    active_compilation: CompilationResult;
    history: {
        revision: string;
        published_at: string | null;
        published_by: number | null;
        /** Display name of the publishing administrator, when the server provides it. */
        published_by_name?: string | null;
        status: 'available' | 'missing';
    }[];
}
