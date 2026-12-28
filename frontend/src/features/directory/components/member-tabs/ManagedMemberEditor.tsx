import { useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import type { MemberProfileFields, XProfileFieldValue } from '@/api';
import { profileFieldEditorValue } from '@/features/directory/components/profileFieldEditorValue';
import { confirmDialog } from '@/shared/feedback';
import Button from '@/shared/components/ui/Button';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { isEditable } from '../../profile/compileProfileField';
import EditorGroup from '../../profile/EditorGroup';
import '../../profile/profileEditor.css';
import { useFieldVisibility } from '../../profile/useFieldVisibility';
import { useMemberProfileCommand } from './useMemberProfileCommand';
import type { MemberEditProfileProps } from './memberModels';

export default function ManagedMemberEditor({
    member,
    isOwnProfile,
    onCancel,
}: MemberEditProfileProps) {
    const [initial] = useState(() => structuredClone(member));
    const [baseline] = useState<Record<string, Exclude<XProfileFieldValue, null>>>(() =>
        Object.fromEntries(
            (initial.xprofile_groups ?? []).flatMap((group) =>
                group.fields
                    .filter(isEditable)
                    .map((field) => [field.field_key, profileFieldEditorValue(field)]),
            ),
        ),
    );
    const [values, setValues] = useState(baseline);
    const visibility = useFieldVisibility(initial, isOwnProfile);
    const command = useMemberProfileCommand(initial, onCancel);
    const client = useQueryClient();
    const unavailable = member.profile_catalogue_available === false || !initial.profile_catalogue;
    const stale =
        unavailable ||
        command.isConflict ||
        member.profile_catalogue?.catalogue_revision !==
            initial.profile_catalogue?.catalogue_revision ||
        member.profile_catalogue?.native_signature !== initial.profile_catalogue?.native_signature;
    const patch: MemberProfileFields = Object.fromEntries(
        Object.entries(values).filter(
            ([key, value]) => JSON.stringify(value) !== JSON.stringify(baseline[key]),
        ),
    );
    const dirty = Object.keys(patch).length > 0 || Object.keys(visibility.changes).length > 0;
    // The editor is a view of the page's address (`?edit=1`): Back from it leaves the edits behind.
    useUnsavedWork(dirty, { addressMoves: true });

    const cancel = async () => {
        if (!command.canClose()) return;
        if (dirty && !(await confirmLeaving())) return;
        if (command.canClose()) onCancel();
    };

    const reload = async () => {
        if (!command.canClose()) return;
        if (
            dirty &&
            !(await confirmDialog({
                title: __('Reload profile fields?', 'iarf-network'),
                message: __(
                    'Reloading closes this editor and discards your unsaved edits.',
                    'iarf-network',
                ),
                confirmLabel: __('Reload', 'iarf-network'),
            }))
        )
            return;
        if (!command.canClose()) return;
        await client.invalidateQueries({ queryKey: ['member', initial.slug] });
        if (command.canClose()) onCancel();
    };

    return (
        <div className="profile-editor">
            <div>
                <h2 className="profile-editor__title">{__('Edit Profile', 'iarf-network')}</h2>
                <p className="text-muted">
                    {isOwnProfile
                        ? __(
                              'Update your personal information and membership details.',
                              'iarf-network',
                          )
                        : sprintf(
                              /* translators: %s: the name of the member whose profile is being edited. */
                              __(
                                  "You are updating %s's profile information as an administrator.",
                                  'iarf-network',
                              ),
                              initial.name,
                          )}
                </p>
            </div>
            {stale && (
                <div
                    role="alert"
                    className="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-gray-800"
                >
                    <p>
                        {unavailable
                            ? __(
                                  'Profile fields are unavailable. Your saved values remain visible.',
                                  'iarf-network',
                              )
                            : __(
                                  'Profile fields changed while you were editing. Your edits are still here. Reload before saving.',
                                  'iarf-network',
                              )}
                    </p>
                    <button
                        type="button"
                        disabled={command.isPending}
                        onClick={() => void reload()}
                        className="mt-2 font-semibold text-primary underline"
                    >
                        {__('Reload profile fields', 'iarf-network')}
                    </button>
                </div>
            )}
            {command.errorMessage && !command.isConflict && (
                <p
                    role="alert"
                    className="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"
                >
                    {command.errorMessage}
                </p>
            )}
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!stale && dirty)
                        void command.submit(patch, initial.profile_catalogue, visibility.changes);
                }}
            >
                <fieldset disabled={command.isPending} className="m-0 min-w-0 border-0 p-0">
                    {(initial.xprofile_groups ?? []).map((group) => (
                        <EditorGroup
                            key={group.id}
                            group={group}
                            baseline={baseline}
                            values={values}
                            patch={patch}
                            errors={command.fieldErrors}
                            disabled={stale}
                            asideFor={(field) => visibility.controlFor(field, stale)}
                            onChange={(key, value) =>
                                setValues((current) => ({ ...current, [key]: value }))
                            }
                        />
                    ))}
                    <div className="profile-editor__save">
                        <Button disabled={command.isPending} onClick={() => void cancel()}>
                            {__('Cancel', 'iarf-network')}
                        </Button>
                        <Button
                            type="submit"
                            variant="primary"
                            disabled={command.isPending || stale || !dirty}
                        >
                            {command.isPending
                                ? __('Saving...', 'iarf-network')
                                : __('Save Changes', 'iarf-network')}
                        </Button>
                    </div>
                </fieldset>
            </form>
        </div>
    );
}
