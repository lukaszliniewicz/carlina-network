import { useEffect, useId, useRef, useState } from 'react';
import { getCourse } from '@/api/lms';
import type { CourseTextQuickEditProps } from './courseTextQuickEditTypes';
import Dialog from '@/shared/components/ui/Dialog';
import RichTextEditor from '@/shared/components/RichTextEditor';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { useCourseQuickEdit, type QuickEditIntent } from './useCourseQuickEdit';
import CourseQuickEditPublishHelp from './CourseQuickEditPublishHelp';

type DraftText = { value: string; original: string; revision: number; language: string };

export default function CourseTextQuickEditDialog({
    course,
    field,
    onClose,
}: CourseTextQuickEditProps & { onClose: () => void }) {
    const { save: saveCourse, canPublish } = useCourseQuickEdit(course);
    const savingRef = useRef(false);
    const keepEditingRef = useRef<HTMLButtonElement>(null);
    const fieldId = useId();
    const [draft, setDraft] = useState<DraftText | null>(null);
    const [error, setError] = useState('');
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [loadAttempt, setLoadAttempt] = useState(0);
    const [confirmingDiscard, setConfirmingDiscard] = useState(false);

    useEffect(() => {
        if (confirmingDiscard) keepEditingRef.current?.focus();
    }, [confirmingDiscard]);

    useEffect(() => {
        let active = true;
        // Fetch a fresh source-language draft, never initialise a source edit with
        // translated public text or an old revision from the page/query cache.
        void getCourse(course.id, course.source_language || 'en')
            .then((fresh) => {
                if (!active) return;
                if (!fresh.capabilities?.can_manage_course)
                    throw new Error(
                        __('You no longer have permission to edit this item.', 'iarf-network'),
                    );
                const source = (fresh.source_language || 'en').replace(/_/g, '-').toLowerCase();
                const resolved = (fresh.resolved_language || source)
                    .replace(/_/g, '-')
                    .toLowerCase();
                if (source !== resolved)
                    throw new Error(
                        __(
                            'The original text could not be loaded safely. Please use the full editor.',
                            'iarf-network',
                        ),
                    );
                const revision = Number(fresh.content_revision);
                if (!Number.isSafeInteger(revision) || revision < 0)
                    throw new Error(
                        __(
                            'The draft revision could not be loaded. Please try again.',
                            'iarf-network',
                        ),
                    );
                const value = fresh[field] || '';
                setDraft({ value, original: value, revision, language: source });
            })
            .catch((failure: unknown) => {
                if (active)
                    setError(
                        getApiErrorMessage(
                            failure,
                            __('The working draft could not be loaded.', 'iarf-network'),
                        ),
                    );
            })
            .finally(() => {
                if (active) setLoading(false);
            });
        return () => {
            active = false;
        };
    }, [course.id, course.source_language, field, loadAttempt]);

    // Closing a changed text asks first, in this window. Escape, the close button, Cancel and a
    // click on the backdrop all come here; while the question is shown, any of them keeps editing.
    const changed = draft !== null && draft.value !== draft.original;
    const requestClose = () => {
        if (savingRef.current) return;
        if (confirmingDiscard) setConfirmingDiscard(false);
        else if (changed) setConfirmingDiscard(true);
        else onClose();
    };

    const save = async (intent: QuickEditIntent = 'draft') => {
        if (!draft || savingRef.current) return;
        const value = field === 'title' ? draft.value.trim() : draft.value;
        if (field === 'title' && !value) {
            setError(__('Please enter a title.', 'iarf-network'));
            return;
        }
        savingRef.current = true;
        setSaving(true);
        setError('');
        try {
            await saveCourse(
                draft.value === draft.original ? {} : { [field]: value },
                intent,
                draft.revision,
            );
            onClose();
        } catch (failure: unknown) {
            setError(
                getApiErrorMessage(
                    failure,
                    __('The change could not be saved. Your text is still here.', 'iarf-network'),
                ),
            );
        } finally {
            savingRef.current = false;
            setSaving(false);
        }
    };

    const fieldLabel =
        field === 'title' ? __('Title', 'iarf-network') : __('Description', 'iarf-network');
    const editLabel =
        field === 'title'
            ? __('Edit title', 'iarf-network')
            : __('Edit description', 'iarf-network');
    const closeLabel =
        field === 'title'
            ? __('Close title editor', 'iarf-network')
            : __('Close description editor', 'iarf-network');

    return (
        <Dialog
            title={editLabel}
            closeLabel={closeLabel}
            size="lg"
            onClose={requestClose}
            bodyClassName="space-y-4 p-5"
            footer={
                confirmingDiscard ? (
                    <>
                        <p role="alert" className="m-0 mr-auto text-sm font-bold text-gray-900">
                            {__(
                                'Save the draft to keep your edits, or discard them.',
                                'iarf-network',
                            )}
                        </p>
                        <button
                            type="button"
                            ref={keepEditingRef}
                            onClick={() => setConfirmingDiscard(false)}
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold"
                        >
                            {__('Keep editing', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-lg bg-red-700 px-4 py-2.5 text-sm font-bold text-white hover:opacity-90"
                        >
                            {__('Discard unsaved changes', 'iarf-network')}
                        </button>
                    </>
                ) : (
                    <>
                        <button
                            type="button"
                            onClick={requestClose}
                            disabled={saving}
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold disabled:opacity-50"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                void save();
                            }}
                            disabled={
                                loading ||
                                saving ||
                                !draft ||
                                draft.value === draft.original ||
                                (field === 'title' && !draft.value.trim())
                            }
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold disabled:opacity-50"
                        >
                            {saving
                                ? __('Saving…', 'iarf-network')
                                : __('Save Draft', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            disabled={
                                loading ||
                                saving ||
                                !draft ||
                                !canPublish ||
                                (field === 'title' && !draft.value.trim())
                            }
                            title={
                                !canPublish
                                    ? __('Publishing is unavailable for this item.', 'iarf-network')
                                    : undefined
                            }
                            onClick={() => void save('publish')}
                            className="rounded-lg bg-primary px-4 py-2.5 text-sm font-bold text-white hover:opacity-90 disabled:opacity-50"
                        >
                            {__('Publish', 'iarf-network')}
                        </button>
                    </>
                )
            }
        >
            <p className="m-0 rounded-xl bg-blue-50 px-4 py-3 text-sm leading-6 text-blue-950">
                <CourseQuickEditPublishHelp course={course} />
            </p>
            {loading && (
                <p role="status" className="text-sm text-gray-600">
                    {__('Loading the working draft…', 'iarf-network')}
                </p>
            )}
            {draft && (
                <>
                    <p className="m-0 text-xs text-gray-600">
                        {sprintf(
                            /* translators: %s: the language code of the original text, for example EN. */
                            __(
                                'Editing the original %s text. Translations are managed separately in Languages & translation.',
                                'iarf-network',
                            ),
                            draft.language.toUpperCase(),
                        )}
                    </p>
                    <fieldset disabled={saving} className="min-w-0 border-0 p-0 m-0">
                        <legend className="sr-only">{fieldLabel}</legend>
                        {field === 'title' ? (
                            <>
                                <label htmlFor={fieldId} className="mb-2 block text-sm font-bold">
                                    {fieldLabel}
                                </label>
                                <input
                                    id={fieldId}
                                    type="text"
                                    maxLength={255}
                                    value={draft.value}
                                    onChange={(event) =>
                                        setDraft({ ...draft, value: event.target.value })
                                    }
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-base focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                                    onKeyDown={(event) => {
                                        if (event.key === 'Enter') {
                                            event.preventDefault();
                                            void save();
                                        }
                                    }}
                                />
                            </>
                        ) : (
                            <div inert={saving || undefined}>
                                <RichTextEditor
                                    pictures={false}
                                    value={draft.value}
                                    onChange={(value) => setDraft({ ...draft, value })}
                                    ariaLabel={editLabel}
                                    minHeightClass="min-h-[180px]"
                                />
                            </div>
                        )}
                    </fieldset>
                </>
            )}
            {error && (
                <div
                    role="alert"
                    className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900"
                >
                    {error}
                    {draft && (
                        <p className="mb-0 mt-2">
                            {__(
                                'Your text has been kept. If another editor changed the draft, copy your changes before closing and reopening this editor.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </div>
            )}
            {!loading && !draft && (
                <button
                    type="button"
                    onClick={() => {
                        setLoading(true);
                        setError('');
                        setLoadAttempt((value) => value + 1);
                    }}
                    className="text-sm font-bold text-primary underline"
                >
                    {__('Try loading again', 'iarf-network')}
                </button>
            )}
        </Dialog>
    );
}
