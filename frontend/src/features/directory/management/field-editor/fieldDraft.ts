import type {
    CatalogueField,
    CreateFieldInput,
    ManagedFieldState,
    ProfileManagementState,
    ProfilePolicy,
    UpdateFieldInput,
} from '../../fields/catalogue';
import type { EditableChoice } from './NativeChoiceOptions';

export const fieldKinds = [
    ['textbox', 'Text'],
    ['textarea', 'Long text'],
    ['telephone', 'Telephone'],
    ['url', 'Web address'],
    ['number', 'Number'],
    ['datebox', 'Date'],
    ['selectbox', 'One choice'],
    ['radio', 'One choice, shown as buttons'],
    ['multiselectbox', 'Multiple choices'],
    ['checkbox', 'Multiple choices, shown as checkboxes'],
] as const;

export const controlClass = 'w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm';

export const hasChoices = (type: string): boolean =>
    ['selectbox', 'radio', 'multiselectbox', 'checkbox'].includes(type);

/** WordPress owns some fields; their name, order and type are not ours to change. */
export const definitionIsOurs = (state: ManagedFieldState | null): boolean =>
    state === null ||
    (state.definition.wp_user_key === null &&
        fieldKinds.some(([kind]) => kind === state.definition.native_type));

/** WordPress keeps the biography, but this plugin decides who sees it. */
export const privacyIsOurs = (state: ManagedFieldState | null): boolean =>
    definitionIsOurs(state) || state?.definition.native_type === 'wp-biography';

/** Everything an administrator can change about one field. */
export interface FieldDraft {
    role: string | null;
    name: string;
    description: string;
    groupId: number;
    type: string;
    order: number;
    required: boolean;
    visibility: string;
    memberChoice: boolean;
    memberTypes: string[];
    choices: EditableChoice[];
    policy: ProfilePolicy;
}

export type ChangeDraft = (change: (draft: FieldDraft) => Partial<FieldDraft>) => void;

export interface FieldSectionProps {
    draft: FieldDraft;
    change: ChangeDraft;
}

export function draftOf(
    state: ManagedFieldState | null,
    field: CatalogueField | undefined,
    management: ProfileManagementState,
): FieldDraft {
    const native = state?.definition;
    return {
        role: field?.semantic_role ?? null,
        name: native?.name ?? '',
        description: native?.description ?? '',
        groupId: native?.group_id ?? management.groups[0]?.id ?? 0,
        type: native?.native_type ?? 'textbox',
        order: native?.order ?? 0,
        required: native?.native_required ?? false,
        visibility: native?.visibility.default_visibility ?? 'adminsonly',
        memberChoice: native?.visibility.allow_custom_visibility !== 'disabled',
        memberTypes: native?.member_types ?? [],
        choices: (native?.choices ?? []).map(({ id, value, order }) => ({
            id,
            value,
            order,
            localId: `native-${id}`,
        })),
        policy: structuredClone(
            state?.policy ?? {
                enabled: true,
                archived: false,
                edit_contexts: ['profile', 'admin'],
                validation: { format: 'native' },
                retired_choices: [],
            },
        ),
    };
}

/** The values of the shared list a choice field takes its answers from, if it does. */
export const sharedList = (
    { type, policy }: FieldDraft,
    { integrations }: ProfileManagementState,
): string[] | undefined =>
    hasChoices(type) && policy.choice_source?.kind === 'catalogue'
        ? integrations.choice_sources[policy.choice_source.key]
        : undefined;

export function createInput(
    draft: FieldDraft,
    management: ProfileManagementState,
): CreateFieldInput {
    const values =
        sharedList(draft, management) ??
        (hasChoices(draft.type) ? draft.choices.map(({ value }) => value) : []);
    return {
        definition: {
            group_id: draft.groupId,
            native_type: draft.type,
            name: draft.name,
            description: draft.description,
            order: draft.order,
            choices: values.map((value) => ({ value })),
        },
        policy: draft.policy,
        ...(draft.role ? { semantic_role: draft.role } : {}),
    };
}

export const updateInput = (
    draft: FieldDraft,
    state: ManagedFieldState,
    savedRole: string | null,
): UpdateFieldInput => ({
    definition: privacyIsOurs(state)
        ? {
              name: draft.name,
              description: draft.description,
              native_required: draft.required,
              order: draft.order,
              visibility: {
                  default_visibility: draft.visibility,
                  allow_custom_visibility: draft.memberChoice ? 'allowed' : 'disabled',
              },
              member_types: draft.memberTypes,
              choices: draft.choices.map(({ id, value, order }) => ({ id, value, order })),
          }
        : null,
    policy: draft.policy,
    ...(draft.role !== savedRole ? { semantic_role: draft.role } : {}),
});
