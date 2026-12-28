import { useState } from 'react';
import { Button, Heading } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import type {
    CatalogueField,
    FieldCommandResult,
    ManagedFieldState,
    ProfileManagementState,
} from '../fields/catalogue';
import ChoicePolicySettings from './field-editor/ChoicePolicySettings';
import FieldAudience from './field-editor/FieldAudience';
import FieldBasics from './field-editor/FieldBasics';
import FieldEditing from './field-editor/FieldEditing';
import FieldLimits from './field-editor/FieldLimits';
import FieldPrivacySettings from './field-editor/FieldPrivacySettings';
import FieldPurpose from './field-editor/FieldPurpose';
import NativeChoiceOptions from './field-editor/NativeChoiceOptions';
import SharedChoices from './field-editor/SharedChoices';
import {
    createInput,
    definitionIsOurs,
    draftOf,
    hasChoices,
    privacyIsOurs,
    sharedList,
    updateInput,
    type ChangeDraft,
} from './field-editor/fieldDraft';
import { useFieldSave } from './field-editor/useFieldSave';
import { __ } from '@/shared/i18n/wordpress';

const kindOf: Record<string, string> = {
    textbox: 'text',
    selectbox: 'single_choice',
    radio: 'single_choice',
    checkbox: 'multi_choice',
    multiselectbox: 'multi_choice',
};

interface Props {
    state: ManagedFieldState | null;
    field?: CatalogueField;
    management: ProfileManagementState;
    registrationOpen: boolean;
    onSaved: (result: FieldCommandResult) => void;
    onClose: () => void;
    onBusyChange: (busy: boolean) => void;
}

export default function ProfileFieldEditor({
    state,
    field,
    management,
    registrationOpen,
    onSaved,
    onClose,
    onBusyChange,
}: Props) {
    const [original] = useState(() => draftOf(state, field, management));
    const [draft, setDraft] = useState(original);
    const change: ChangeDraft = (next) => setDraft((current) => ({ ...current, ...next(current) }));

    const { configuration_revision, native_signature } = state ?? management.catalogue;
    const remoteChanged =
        configuration_revision !== management.catalogue.configuration_revision ||
        native_signature !== management.catalogue.native_signature;
    const { busy, uncertain, error, create, update, retry, isBusy } = useFieldSave({
        tokens: { configuration_revision, native_signature },
        registrationOpen,
        onSaved,
        onBusyChange,
    });

    const isNew = state === null;
    const editable = definitionIsOurs(state);
    const privacyEditable = privacyIsOurs(state);
    const kind = field?.kind ?? kindOf[draft.type] ?? draft.type;
    const shared = sharedList(draft, management);
    const patch = state && updateInput(draft, state, original.role);
    const dirty =
        !state ||
        JSON.stringify(patch) !== JSON.stringify(updateInput(original, state, original.role));
    const needsBinding = state?.field_key.startsWith('buddypress.') === true;
    const incomplete =
        isNew &&
        (draft.name.trim() === '' ||
            draft.groupId === 0 ||
            (hasChoices(draft.type) && !shared && draft.choices.length === 0));

    const askToLeave = () =>
        confirmDialog({
            title: uncertain
                ? __('Review the field list first', 'iarf-network')
                : __('Discard field settings?', 'iarf-network'),
            message: uncertain
                ? __(
                      'The last save has an unverified outcome. Recheck the field list before starting another change.',
                      'iarf-network',
                  )
                : __('Your unsaved settings will be discarded.', 'iarf-network'),
            confirmLabel: uncertain
                ? __('Close and recheck fields', 'iarf-network')
                : __('Discard settings', 'iarf-network'),
        });
    useUnsavedWork(dirty || uncertain, { confirmLeave: askToLeave });

    const close = async () => {
        if (isBusy()) return;
        if (await confirmLeaving()) onClose();
    };

    const privacySettings = (
        <FieldPrivacySettings
            levels={management.visibility_levels}
            level={draft.visibility}
            onLevelChange={(visibility) => change(() => ({ visibility }))}
            memberChoice={draft.memberChoice}
            onMemberChoiceChange={(memberChoice) => change(() => ({ memberChoice }))}
        />
    );
    return (
        <section
            aria-label={__('Profile field settings', 'iarf-network')}
            className="min-w-0 rounded-xl border border-gray-200 bg-white p-5 md:p-7"
        >
            <Heading as="h2" size="subsection" weight="bold" className="mb-1 text-gray-900">
                {isNew
                    ? __('Add profile field', 'iarf-network')
                    : __('Edit profile field', 'iarf-network')}
            </Heading>
            <p className="mb-5 text-sm text-gray-600">
                {__(
                    'Configure how the field appears and where members can edit it. Registration requirements are set in the form builder.',
                    'iarf-network',
                )}
            </p>
            {needsBinding && (
                <p className="mb-5 rounded-lg bg-blue-50 p-3 text-sm text-blue-900">
                    {__(
                        'Review and save this field to make it available to the directory and managed forms.',
                        'iarf-network',
                    )}
                </p>
            )}
            {error && (
                <p role="alert" className="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">
                    {error}
                </p>
            )}
            {remoteChanged && (
                <p role="alert" className="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                    {__(
                        'The saved field settings changed. Your local edits are still here. Cancel and select the field again before saving.',
                        'iarf-network',
                    )}
                </p>
            )}
            {uncertain && (
                <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm">
                    <p className="mb-3">
                        {__(
                            'The save could not be verified. Retry the same request to check its result, or close and recheck the field list.',
                            'iarf-network',
                        )}
                    </p>
                    <Button disabled={busy} onClick={() => void retry()}>
                        {__('Save it again', 'iarf-network')}
                    </Button>
                </div>
            )}
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    if (uncertain || remoteChanged) return;
                    void (state && patch
                        ? update(state, patch)
                        : create(createInput(draft, management)));
                }}
            >
                <fieldset disabled={busy || uncertain} className="min-w-0 space-y-5">
                    {!editable && (
                        <p className="rounded-lg bg-gray-50 p-3 text-sm text-gray-600">
                            {__(
                                'This provider field has read-only definition settings.',
                                'iarf-network',
                            )}{' '}
                            {privacyEditable
                                ? __(
                                      'Its editing permissions and privacy can still be managed below.',
                                      'iarf-network',
                                  )
                                : __(
                                      'Its editing permissions can still be managed below.',
                                      'iarf-network',
                                  )}
                        </p>
                    )}
                    <FieldPurpose
                        draft={draft}
                        change={change}
                        management={management}
                        fieldKey={state?.field_key ?? null}
                    />
                    <FieldBasics
                        draft={draft}
                        change={change}
                        management={management}
                        isNew={isNew}
                        editable={editable}
                    />
                    {shared ? (
                        <SharedChoices
                            draft={draft}
                            change={change}
                            values={shared}
                            isNew={isNew}
                            editable={editable}
                        />
                    ) : (
                        hasChoices(draft.type) && (
                            <NativeChoiceOptions
                                draft={draft}
                                change={change}
                                editable={editable}
                            />
                        )
                    )}
                    <ChoicePolicySettings
                        field={field}
                        kind={kind}
                        policy={draft.policy}
                        onChange={(policy) => change(() => ({ policy }))}
                        integrations={management.integrations}
                    />
                    <FieldEditing
                        draft={draft}
                        change={change}
                        isNew={isNew}
                        locked={
                            state?.definition.native_required === true &&
                            state.definition.can_delete === false
                        }
                    />
                    {state && privacyEditable && !editable && (
                        <fieldset className="space-y-4 rounded-lg border border-gray-200 p-4">
                            <legend className="px-1 text-sm font-semibold">
                                {__('Privacy', 'iarf-network')}
                            </legend>
                            {privacySettings}
                        </fieldset>
                    )}
                    {state && editable && (
                        <fieldset className="space-y-4 rounded-lg border border-gray-200 p-4">
                            <legend className="px-1 text-sm font-semibold">
                                {__('Profile requirements and privacy', 'iarf-network')}
                            </legend>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={draft.required}
                                    disabled={
                                        !state.definition.supports_required ||
                                        !state.definition.can_delete
                                    }
                                    onChange={(event) => {
                                        const required = event.target.checked;
                                        change(() => ({ required }));
                                    }}
                                />
                                {__('Required wherever this profile field is used', 'iarf-network')}
                            </label>
                            {privacySettings}
                            <FieldAudience
                                draft={draft}
                                change={change}
                                memberTypes={management.member_types}
                            />
                        </fieldset>
                    )}
                    {isNew && (
                        <p className="text-sm text-gray-600">
                            {__(
                                'New fields start as optional and private, with individual privacy choices allowed. Review the field after creating it to change those settings.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {['text', 'textarea', 'number'].includes(kind) && (
                        <FieldLimits draft={draft} change={change} hasFormat={kind !== 'number'} />
                    )}
                </fieldset>
                <div className="mt-6 flex flex-wrap justify-end gap-3 border-t border-gray-200 pt-5">
                    <Button
                        type="button"
                        variant="soft"
                        disabled={busy}
                        onClick={() => void close()}
                    >
                        {__('Cancel', 'iarf-network')}
                    </Button>
                    <Button
                        type="submit"
                        disabled={
                            busy ||
                            uncertain ||
                            remoteChanged ||
                            incomplete ||
                            (!dirty && !needsBinding)
                        }
                    >
                        {busy
                            ? __('Saving…', 'iarf-network')
                            : isNew
                              ? __('Create field', 'iarf-network')
                              : __('Review and save field', 'iarf-network')}
                    </Button>
                </div>
            </form>
        </section>
    );
}
