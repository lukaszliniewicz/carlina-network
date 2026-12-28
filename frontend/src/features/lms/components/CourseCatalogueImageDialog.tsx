import { useEffect, useId, useRef, useState } from 'react';
import type { MediaLibraryItem } from '@/api';
import type { Course } from '@/types';
import type { CourseQuickEditPatch, QuickEditIntent } from './useCourseQuickEdit';
import CourseQuickEditPublishHelp from './CourseQuickEditPublishHelp';
import { getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import CoverPositionDialog from './CoverPositionDialog';
import {
    coverObjectPosition,
    normalizeCoverPosition,
    type CoverPosition,
} from '@/shared/media/coverPosition';
import {
    buildCatalogueImageWrite,
    resolveCatalogueCardImage,
    resolveHeroCoverImage,
    usesCatalogueCover,
} from '../utils/catalogueImage';

type Props = {
    course: Course;
    onClose: () => void;
    canPublish: boolean;
    onSaveCourse: (patch: CourseQuickEditPatch, intent: QuickEditIntent) => Promise<void>;
};

const mediaUrlOf = (item: MediaLibraryItem): string =>
    item.selectedUrl || item.source_url || item.url || item.thumbnail_url || '';

type CatalogueDraft = {
    usesCover: boolean;
    imageUrl: string;
    attachmentId: number;
    thumbnailPath: string;
    position: CoverPosition;
};

const draftFromCourse = (course: Course): CatalogueDraft => {
    const usesCover = usesCatalogueCover(course);
    return {
        usesCover,
        imageUrl: usesCover ? '' : course.catalogue_image_url || '',
        attachmentId: usesCover ? 0 : Number(course.catalogue_image_attachment_id || 0),
        thumbnailPath: usesCover ? '' : course.catalogue_image_thumbnail_path || '',
        position: normalizeCoverPosition(course.catalogue_image_position ?? course.image_position),
    };
};

type InnerProps = {
    course: Course;
    draft: CatalogueDraft;
    dialogHandleRef: { current: HTMLDialogElement | null };
    onDraftChange: (next: CatalogueDraft) => void;
    onPick: () => void;
    onReposition: () => void;
    onSave: (intent: QuickEditIntent) => void;
    canPublish: boolean;
    saving: boolean;
    error: string;
    /** Whether the draft differs from the course's stored thumbnail: closing then asks first. */
    changed: boolean;
    onClose: () => void;
};

function CatalogueDialogInner({
    course,
    draft,
    dialogHandleRef,
    onDraftChange,
    onPick,
    onReposition,
    onSave,
    canPublish,
    saving,
    error,
    changed,
    onClose,
}: InnerProps) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const helpId = useId();
    useDocumentScrollLock();

    useEffect(() => {
        const dialog = dialogRef.current;
        dialogHandleRef.current = dialog;
        dialog?.showModal();
        dialog?.focus();
        return () => {
            dialogHandleRef.current = null;
            dialog?.close();
        };
    }, [dialogHandleRef]);

    const close = () => {
        dialogRef.current?.close();
        onClose();
    };
    // A changed thumbnail is not dropped without asking: the question is shown inside the window.
    const [confirmingDiscard, setConfirmingDiscard] = useState(false);
    const keepEditingRef = useRef<HTMLButtonElement>(null);
    useEffect(() => {
        if (confirmingDiscard) keepEditingRef.current?.focus();
    }, [confirmingDiscard]);
    const requestClose = () => {
        if (saving) return;
        if (confirmingDiscard) setConfirmingDiscard(false);
        else if (changed) setConfirmingDiscard(true);
        else close();
    };

    const page = resolveHeroCoverImage(course);
    const effective = resolveCatalogueCardImage(course);
    const previewUrl = draft.usesCover
        ? page.url
        : draft.imageUrl !== ''
          ? draft.imageUrl
          : page.url;

    return (
        <ScopedPortal>
            <dialog
                ref={dialogRef}
                tabIndex={-1}
                aria-labelledby={titleId}
                aria-describedby={helpId}
                onCancel={(event) => {
                    event.preventDefault();
                    requestClose();
                }}
                onKeyDown={(event) => {
                    if (event.key !== 'Tab') return;
                    const controls = Array.from(
                        event.currentTarget.querySelectorAll<HTMLElement>(
                            'button:not(:disabled), input:not(:disabled), [tabindex="0"]',
                        ),
                    );
                    const first = controls[0];
                    const last = controls[controls.length - 1];
                    if (event.shiftKey && document.activeElement === first) {
                        event.preventDefault();
                        last?.focus();
                    } else if (!event.shiftKey && document.activeElement === last) {
                        event.preventDefault();
                        first?.focus();
                    }
                }}
                className="fixed inset-0 m-auto max-h-[calc(100dvh-32px)] w-[calc(100vw-24px)] max-w-2xl overflow-y-auto rounded-2xl border border-gray-200 bg-white p-0 text-gray-900 shadow-2xl backdrop:bg-slate-950/60"
            >
                <header className="flex items-start justify-between gap-4 border-b border-gray-100 px-5 py-4">
                    <div>
                        <h2 id={titleId} className="m-0 text-lg font-bold">
                            {__('Catalogue thumbnail', 'iarf-network')}
                        </h2>
                        <p id={helpId} className="mb-0 mt-1 text-sm text-gray-600">
                            {__(
                                'Only the catalogue card changes here. The course page cover is untouched.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                    <button
                        type="button"
                        aria-label={__('Close catalogue thumbnail editor', 'iarf-network')}
                        disabled={saving}
                        onClick={requestClose}
                        className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 disabled:opacity-50"
                    >
                        <Icon name="times" />
                    </button>
                </header>
                <div className="space-y-4 p-5">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <figure className="m-0">
                            <figcaption className="mb-1 text-xs font-bold uppercase tracking-wider text-gray-500">
                                {__('Catalogue card (16:9)', 'iarf-network')}
                            </figcaption>
                            {previewUrl !== '' ? (
                                <img
                                    src={previewUrl}
                                    alt={effective.alt}
                                    style={{ objectPosition: coverObjectPosition(draft.position) }}
                                    className="aspect-video w-full rounded-xl border border-gray-200 object-cover"
                                />
                            ) : (
                                <div className="flex aspect-video w-full items-center justify-center rounded-xl border border-gray-200 bg-gray-100 text-sm text-gray-600">
                                    {__('No image', 'iarf-network')}
                                </div>
                            )}
                            <p className="mt-1 text-xs text-gray-500">
                                {draft.usesCover
                                    ? __(
                                          'Using the page cover image with an independent card crop.',
                                          'iarf-network',
                                      )
                                    : __(
                                          'Using a dedicated catalogue image with its own crop.',
                                          'iarf-network',
                                      )}
                            </p>
                        </figure>
                        <figure className="m-0">
                            <figcaption className="mb-1 text-xs font-bold uppercase tracking-wider text-gray-500">
                                {__('Page cover reference', 'iarf-network')}
                            </figcaption>
                            {page.url !== '' ? (
                                <img
                                    src={page.url}
                                    alt={page.alt}
                                    style={{ objectPosition: coverObjectPosition(page.position) }}
                                    className="aspect-video w-full rounded-xl border border-gray-200 object-cover"
                                />
                            ) : (
                                <div className="flex aspect-video w-full items-center justify-center rounded-xl border border-gray-200 bg-gray-100 text-sm text-gray-600">
                                    {__('No page cover', 'iarf-network')}
                                </div>
                            )}
                            <p className="mt-1 text-xs text-gray-500">
                                {__(
                                    'Shown for comparison only. It never changes here.',
                                    'iarf-network',
                                )}
                            </p>
                        </figure>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            disabled={saving}
                            onClick={onPick}
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold hover:bg-gray-50 disabled:opacity-50"
                        >
                            {__('Select image', 'iarf-network')}
                        </button>
                        {previewUrl !== '' && (
                            <button
                                type="button"
                                disabled={saving}
                                onClick={onReposition}
                                className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-primary hover:bg-blue-50 disabled:opacity-50"
                            >
                                {__('Reposition thumbnail', 'iarf-network')}
                            </button>
                        )}
                        {!draft.usesCover && (
                            <button
                                type="button"
                                disabled={saving}
                                onClick={() =>
                                    onDraftChange({
                                        ...draft,
                                        usesCover: true,
                                        imageUrl: '',
                                        attachmentId: 0,
                                        thumbnailPath: '',
                                    })
                                }
                                className="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold hover:bg-gray-50 disabled:opacity-50"
                            >
                                {__('Use page cover', 'iarf-network')}
                            </button>
                        )}
                    </div>
                    {error !== '' && (
                        <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">
                            {error}
                        </p>
                    )}
                </div>
                {confirmingDiscard ? (
                    <footer className="flex flex-wrap items-center justify-end gap-3 border-t border-gray-100 bg-gray-50 px-5 py-4">
                        <p
                            role="alert"
                            className="m-0 min-w-0 flex-1 basis-full text-sm font-bold text-gray-900 sm:basis-auto"
                        >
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
                            onClick={close}
                            className="rounded-lg border border-red-200 bg-white px-4 py-2.5 text-sm font-bold text-red-700"
                        >
                            {__('Discard unsaved changes', 'iarf-network')}
                        </button>
                    </footer>
                ) : (
                    <footer className="flex flex-wrap items-center justify-end gap-3 border-t border-gray-100 bg-gray-50 px-5 py-4">
                        <p className="m-0 min-w-0 flex-1 basis-full text-xs text-gray-600 sm:basis-48">
                            <CourseQuickEditPublishHelp course={course} />
                        </p>
                        <button
                            type="button"
                            disabled={saving}
                            onClick={requestClose}
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold disabled:opacity-50"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            disabled={saving}
                            onClick={() => onSave('draft')}
                            className="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-bold disabled:opacity-50"
                        >
                            {saving
                                ? __('Saving…', 'iarf-network')
                                : __('Save Draft', 'iarf-network')}
                        </button>
                        <button
                            type="button"
                            disabled={saving || !canPublish}
                            onClick={() => onSave('publish')}
                            title={
                                !canPublish
                                    ? __('Publishing is unavailable for this item.', 'iarf-network')
                                    : undefined
                            }
                            className="rounded-lg bg-primary px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50"
                        >
                            {__('Publish', 'iarf-network')}
                        </button>
                    </footer>
                )}
            </dialog>
        </ScopedPortal>
    );
}

export default function CourseCatalogueImageDialog({
    course,
    onClose,
    canPublish,
    onSaveCourse,
}: Props) {
    const revision = Number(course.content_revision || 0);
    const [draft, setDraft] = useState<CatalogueDraft>(() => draftFromCourse(course));
    const [mode, setMode] = useState<'edit' | 'pick' | 'reposition'>('edit');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const dialogHandleRef = useRef<HTMLDialogElement | null>(null);
    const savingRef = useRef(false);
    const draftChanged = JSON.stringify(draft) !== JSON.stringify(draftFromCourse(course));

    const previewUrl = draft.usesCover
        ? resolveHeroCoverImage(course).url
        : draft.imageUrl !== ''
          ? draft.imageUrl
          : resolveHeroCoverImage(course).url;

    const handleSelect = (selection: MediaLibraryItem) => {
        const url = mediaUrlOf(selection);
        if (!url) return;
        const selectedId = Number(selection.id || 0);
        const sameIdentity =
            selectedId > 0 || draft.attachmentId > 0
                ? selectedId === draft.attachmentId
                : url === draft.imageUrl;
        setDraft({
            usesCover: false,
            imageUrl: url,
            attachmentId: selectedId,
            thumbnailPath: selection.thumbnail_path || '',
            position: sameIdentity ? draft.position : { x: 50, y: 50 },
        });
        setMode('edit');
    };

    const handleSave = async (intent: QuickEditIntent) => {
        if (savingRef.current) return;
        savingRef.current = true;
        setSaving(true);
        setError('');
        try {
            const { expected_revision: _guard, ...patch } = buildCatalogueImageWrite(
                draft,
                revision,
            );
            await onSaveCourse(patch, intent);
            dialogHandleRef.current?.close();
            onClose();
        } catch (failure: unknown) {
            if (getApiErrorStatus(failure) === 409) {
                setError(
                    __(
                        'This course changed in another session. Close without saving, reload the course, then try again.',
                        'iarf-network',
                    ),
                );
            } else {
                setError(
                    getApiErrorMessage(
                        failure,
                        __(
                            'The catalogue thumbnail could not be saved. Your edits are still here; please try again.',
                            'iarf-network',
                        ),
                    ),
                );
            }
        } finally {
            savingRef.current = false;
            setSaving(false);
        }
    };

    if (mode === 'pick') {
        return (
            <MediaLibraryModal
                mediaType="image"
                returnObject
                onClose={() => setMode('edit')}
                onSelect={handleSelect}
                title={__('Choose catalogue thumbnail', 'iarf-network')}
                selectLabel={__('Use selected image', 'iarf-network')}
            />
        );
    }

    if (mode === 'reposition' && previewUrl !== '') {
        return (
            <CoverPositionDialog
                imageUrl={previewUrl}
                initialPosition={draft.position}
                surface="card"
                saveLabel={__('Use this position', 'iarf-network')}
                saveDescription={__(
                    'The position is kept in this editor until you choose Save Draft or Publish.',
                    'iarf-network',
                )}
                onSave={(next) => {
                    setDraft((current) => ({ ...current, position: normalizeCoverPosition(next) }));
                    setMode('edit');
                }}
                onClose={() => setMode('edit')}
            />
        );
    }

    return (
        <CatalogueDialogInner
            course={course}
            draft={draft}
            changed={draftChanged}
            dialogHandleRef={dialogHandleRef}
            onDraftChange={setDraft}
            onPick={() => setMode('pick')}
            onReposition={() => setMode('reposition')}
            onSave={(intent) => void handleSave(intent)}
            canPublish={canPublish}
            saving={saving}
            error={error}
            onClose={onClose}
        />
    );
}
