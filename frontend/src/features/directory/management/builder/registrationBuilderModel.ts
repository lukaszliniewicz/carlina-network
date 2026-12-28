import type { CatalogueField, ProfileManagementState } from '../../fields/catalogue';
// The .ts extension lets node's test runner load this model without a bundler.
import { characterCount, containsMarkup, copyLinksAreValid } from '../../fields/copyLinks.ts';
import { __ } from '../../../../shared/i18n/wordpress.ts';
import type {
    ChoiceGroup,
    CompiledField,
    CompositionItem,
    FormComposition,
    ItemPresentation,
    RegistrationAdminState,
} from '../../fields/schema';

export const LINK_HINT =
    'To add a link, write [link text](/page/) for a page on this site or [link text](https://example.org/page). Links open in a new tab.';
export const LINK_ERROR =
    'Check the link. Use [link text](/page/) or [link text](https://example.org/page).';

/**
 * Why the server would refuse this copy, in the builder's words, or '' when it would not.
 * The same rules as the compiler and IARF_Registration_Presentation: no HTML, a length limit
 * in characters and valid link tokens. Labels show link syntax as typed; group titles refuse it.
 */
export function copyProblem(
    text: string,
    max: number,
    links: 'allowed' | 'literal' | 'refused' = 'allowed',
): string {
    if (containsMarkup(text))
        return __(
            'Text in angle brackets, like <this>, reads as HTML. Remove the brackets.',
            'iarf-network',
        );
    if (characterCount(text) > max) return `Keep this to ${max} characters or fewer.`;
    if (links === 'refused')
        return text.includes('](') ? 'Titles are plain text. Put the link in the description.' : '';
    return links === 'literal' || copyLinksAreValid(text) ? '' : LINK_ERROR;
}

/** The largest list that still gets per-answer settings; longer lists are searchable dropdowns. */
export const MAX_PRESENTED_CHOICES = 40;

export const textareaClass = 'w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm';
export const newId = (prefix: string) => `${prefix}-${crypto.randomUUID().slice(0, 8)}`;
export const eligible = (field: CatalogueField) =>
    field.kind !== null &&
    field.policy.enabled &&
    !field.policy.archived &&
    field.policy.edit_contexts.includes('registration') &&
    (field.member_types.length === 0 || field.member_types.includes('null'));

export function initialComposition(
    state: RegistrationAdminState,
    fields: CatalogueField[],
): FormComposition {
    return structuredClone(
        state.draft ||
            state.active_composition || {
                schema_version: 1,
                form_key: 'main',
                title: 'Create your account',
                description: '',
                sections: [
                    {
                        id: 'main',
                        title: 'Your details',
                        description: '',
                        items: [
                            { id: 'account-username', kind: 'account', account_key: 'username' },
                            { id: 'account-email', kind: 'account', account_key: 'email' },
                            { id: 'account-password', kind: 'account', account_key: 'password' },
                            {
                                id: 'account-confirm',
                                kind: 'account',
                                account_key: 'confirm_password',
                            },
                            ...fields
                                .filter((field) => eligible(field) && field.native_required)
                                .map((field): CompositionItem => ({
                                    id: newId('required'),
                                    kind: 'profile',
                                    field_key: field.field_key,
                                    required: true,
                                })),
                        ],
                    },
                ],
            },
    );
}

export function itemDefinition(
    item: CompositionItem,
    management: ProfileManagementState,
): CompiledField | null {
    const profile =
        item.kind === 'profile' ? management.catalogue.fields[item.field_key] : undefined;
    const control =
        item.kind === 'control' ? management.integrations.controls[item.control_key] : undefined;
    const consent =
        item.kind === 'consent' ? management.integrations.consents[item.consent_key] : undefined;
    const accounts = {
        username: 'Username',
        email: __('Account email', 'iarf-network'),
        password: 'Password',
        confirm_password: __('Confirm password', 'iarf-network'),
    };
    if (
        (item.kind === 'profile' && !profile) ||
        (item.kind === 'control' && !control) ||
        (item.kind === 'consent' && !consent)
    )
        return null;
    return {
        id: item.id,
        kind: item.kind,
        key:
            item.kind === 'profile'
                ? item.field_key
                : item.kind === 'control'
                  ? item.control_key
                  : item.kind === 'consent'
                    ? item.consent_key
                    : item.account_key,
        value_kind:
            profile?.kind ||
            control?.kind ||
            (consent
                ? 'boolean'
                : item.kind === 'account' &&
                    ['password', 'confirm_password'].includes(item.account_key)
                  ? 'password'
                  : 'text'),
        label:
            item.label ??
            profile?.name ??
            control?.label ??
            consent?.label ??
            (item.kind === 'account'
                ? accounts[item.account_key]
                : __('Unavailable field', 'iarf-network')),
        help: item.help ?? profile?.description ?? control?.help ?? consent?.help ?? '',
        required:
            item.kind === 'account' ||
            !!profile?.native_required ||
            ('required' in item && item.required === true),
        native_required: !!profile?.native_required,
        widget: profile?.policy.presentation?.widget ?? 'default',
        presentation:
            item.kind === 'profile' || item.kind === 'control' ? item.presentation : undefined,
        selection: 'selection' in item ? item.selection : undefined,
        when: null,
        required_when: null,
        choices: profile
            ? profile.choices.filter(
                  (choice) => !profile.policy.retired_choices.includes(choice.value),
              )
            : (control?.choices || []).map((choice) =>
                  typeof choice === 'string' ? { value: choice, label: choice } : choice,
              ),
        constraints: profile?.policy.validation || {},
    };
}

/** Keep group values in the question's own order, so the form shows answers as listed. */
const inChoiceOrder = (values: string[], order: string[]) =>
    order.filter((value) => values.includes(value));

/** Drop empty optional lists; the server rejects them, and absence means "none". */
export function tidyPresentation(presentation: ItemPresentation): ItemPresentation {
    const next: ItemPresentation = { width: presentation.width };
    if (presentation.choice_groups?.length) next.choice_groups = presentation.choice_groups;
    const descriptions = presentation.choice_descriptions?.filter((entry) => entry.description);
    if (descriptions?.length) next.choice_descriptions = descriptions;
    return next;
}

/** Put one answer in a group (or in none); an answer belongs to at most one group. */
export function assignChoiceGroup(
    presentation: ItemPresentation,
    value: string,
    groupIndex: number | null,
    order: string[],
): ItemPresentation {
    const groups = (presentation.choice_groups ?? []).map((group, index) => ({
        ...group,
        values: inChoiceOrder(
            index === groupIndex
                ? [...group.values.filter((entry) => entry !== value), value]
                : group.values.filter((entry) => entry !== value),
            [...order, ...group.values.filter((entry) => !order.includes(entry))],
        ),
    }));
    return tidyPresentation({ ...presentation, choice_groups: groups });
}

export function setChoiceDescription(
    presentation: ItemPresentation,
    value: string,
    description: string,
    order: string[],
): ItemPresentation {
    const entries = (presentation.choice_descriptions ?? []).filter(
        (entry) => entry.value !== value,
    );
    if (description) entries.push({ value, description });
    const position = (entry: { value: string }) => {
        const index = order.indexOf(entry.value);
        return index < 0 ? order.length : index;
    };
    entries.sort((left, right) => position(left) - position(right));
    return tidyPresentation({ ...presentation, choice_descriptions: entries });
}

export function updateChoiceGroups(
    presentation: ItemPresentation,
    update: (groups: ChoiceGroup[]) => ChoiceGroup[],
): ItemPresentation {
    return tidyPresentation({
        ...presentation,
        choice_groups: update(presentation.choice_groups ?? []),
    });
}

/** Saved group or description entries for answers the question no longer offers. */
export function staleChoiceValues(presentation: ItemPresentation | undefined, order: string[]) {
    const values = [
        ...(presentation?.choice_groups ?? []).flatMap((group) => group.values),
        ...(presentation?.choice_descriptions ?? []).map((entry) => entry.value),
    ];
    return [...new Set(values.filter((value) => !order.includes(value)))];
}

/** The code the server gives when a required field cannot be used at registration. */
export const REQUIRED_FIELD_REFUSAL = 'registration_required_field_unavailable';

/** One refused form item, as the builder lists it. */
export interface RefusalItem {
    label: string;
    text: string;
    linksToField: boolean;
}

/**
 * Names the field a refusal is about and says what to do. A refusal without a code keeps the English the server sent.
 */
export function refusalItem(
    key: string,
    message: string,
    codes: Record<string, string> | undefined,
    params: Record<string, { label?: string }> | undefined,
    fieldLabel: string | undefined,
): RefusalItem {
    const required = codes?.[key] === REQUIRED_FIELD_REFUSAL;
    return {
        label: fieldLabel || params?.[key]?.label || __('Form', 'iarf-network'),
        text: required
            ? __(
                  'This required field is not available for registration. Allow registration in its field settings: a required field cannot be left off the form.',
                  'iarf-network',
              )
            : message,
        linksToField: required,
    };
}

export function withoutStaleChoices(
    presentation: ItemPresentation,
    order: string[],
): ItemPresentation {
    return tidyPresentation({
        ...presentation,
        // A group that only held removed answers goes too; a group still being set up stays.
        choice_groups: presentation.choice_groups
            ?.map((group) => ({
                ...group,
                values: group.values.filter((value) => order.includes(value)),
                emptied: group.values.length > 0,
            }))
            .filter((group) => group.values.length > 0 || !group.emptied)
            .map(({ emptied: _emptied, ...group }) => group),
        choice_descriptions: presentation.choice_descriptions?.filter((entry) =>
            order.includes(entry.value),
        ),
    });
}
