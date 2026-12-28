import { useId, useRef, useState } from 'react';
import type { Course } from '@/types';
import type { MediaLibraryItem } from '@/api';
import type { SessionCoverWrite } from '@/api/lms';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import CoverPositionDialog from './CoverPositionDialog';
import CourseCatalogueImageDialog from './CourseCatalogueImageDialog';
import CourseQuickEditPublishHelp from './CourseQuickEditPublishHelp';
import {
    useCourseQuickEdit,
    type CourseQuickEditPatch,
    type QuickEditIntent,
} from './useCourseQuickEdit';
import { getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import {
    coverObjectPosition,
    normalizeCoverPosition,
    type CoverPosition,
} from '@/shared/media/coverPosition';
import { hasCustomCatalogueImage, resolveCatalogueCardImage } from '../utils/catalogueImage';
import type { HeaderSession } from '../utils/sessionCoverImage';

type ItemHeaderSettings = Pick<Course, 'header_layout' | 'header_image_fit'>;
export type CourseHeaderPreview = ItemHeaderSettings & {
    session_image_fit?: 'contain' | 'cover' | null;
    session_header_layout?: 'immersive' | 'split' | null;
};

export default function CourseCoverSettings({
    course,
    getPreviewAspectRatio,
    onHeaderPreviewChange,
    session,
}: {
    course: Course;
    getPreviewAspectRatio: () => number;
    onHeaderPreviewChange: (preview: CourseHeaderPreview | null) => void;
    session?: HeaderSession | null;
}) {
    const [patch, setPatch] = useState<CourseQuickEditPatch>({});
    const [sessionPatch, setSessionPatch] = useState<SessionCoverWrite | null>(null);
    const [error, setError] = useState('');
    const [picking, setPicking] = useState(false);
    const [editingCard, setEditingCard] = useState(false);
    const [positioning, setPositioning] = useState<{
        url: string;
        position: CoverPosition;
        aspect: number;
        sessionId?: number;
    } | null>(null);
    const positionTriggerRef = useRef<HTMLButtonElement>(null);
    const sessionPositionTriggerRef = useRef<HTMLButtonElement>(null);
    const pickerTriggerRef = useRef<HTMLButtonElement>(null);
    const cardTriggerRef = useRef<HTMLButtonElement>(null);
    const layoutId = useId();
    const modeId = useId();
    const fitId = useId();
    const sessionFitId = useId();
    const sessionLayoutId = useId();
    const draft = { ...course, ...patch };
    const followsSessions = draft.cover_mode === 'schedule';
    const card = resolveCatalogueCardImage(course);
    const dirty = Object.keys(patch).length > 0 || sessionPatch !== null;
    const sessionImage = session?.parent ?? session;
    // A patch holds only what the author changed: a layout change keeps the stored fit.
    const sessionFit =
        sessionPatch && 'image_fit' in sessionPatch
            ? (sessionPatch.image_fit ?? null)
            : (sessionImage?.image_fit ?? null);
    const effectiveSessionFit = sessionFit || draft.header_image_fit || 'contain';
    const sessionLayout =
        sessionPatch && 'header_layout' in sessionPatch
            ? (sessionPatch.header_layout ?? null)
            : (sessionImage?.header_layout ?? null);
    const { save, saveSessionCover, saving, canPublish } = useCourseQuickEdit(
        course,
        course.content_revision,
        dirty || picking || editingCard || positioning !== null,
    );

    const previewHeader = (
        changes: ItemHeaderSettings,
        nextSessionFit = sessionFit,
        nextSessionLayout = sessionLayout,
    ) => {
        const nextPatch = { ...patch, ...changes };
        setPatch(nextPatch);
        onHeaderPreviewChange({
            header_layout: nextPatch.header_layout || course.header_layout || 'immersive',
            header_image_fit: nextPatch.header_image_fit || course.header_image_fit || 'contain',
            ...(sessionImage
                ? { session_image_fit: nextSessionFit, session_header_layout: nextSessionLayout }
                : {}),
        });
    };

    const selectImage = (selection: MediaLibraryItem) => {
        const url = selection.selectedUrl || selection.source_url || selection.url || '';
        if (!url) return;
        setPatch((current) => ({
            ...current,
            image_url: url,
            image_attachment_id: Number(selection.id || 0),
            image_thumbnail_path: selection.thumbnail_path || '',
            image_position: { x: 50, y: 50 },
        }));
        setPicking(false);
        window.setTimeout(() => pickerTriggerRef.current?.focus(), 0);
    };

    // Dropping the changes lets the panel take the course's current revision, so the next save can succeed.
    const discardChanges = () => {
        setError('');
        setPatch({});
        setSessionPatch(null);
        onHeaderPreviewChange(null);
    };

    const saveSettings = async (intent: QuickEditIntent) => {
        setError('');
        try {
            if (sessionPatch) await saveSessionCover(sessionPatch, intent, patch);
            else await save(patch, intent);
            setPatch({});
            setSessionPatch(null);
            onHeaderPreviewChange(null);
        } catch (failure) {
            const message = getApiErrorMessage(
                failure,
                __('The cover settings could not be saved.', 'iarf-network'),
            );
            setError(
                getApiErrorStatus(failure) === 409
                    ? `${message} ${__('Discard changes to load the current course, then make the change again.', 'iarf-network')}`
                    : message,
            );
        }
    };

    const savePosition = async (position: CoverPosition, intent: QuickEditIntent) => {
        if (positioning?.sessionId)
            await saveSessionCover(
                {
                    ...sessionPatch,
                    syllabus_id: positioning.sessionId,
                    image_position: position,
                },
                intent,
                patch,
            );
        else if (sessionPatch)
            await saveSessionCover(sessionPatch, intent, { ...patch, image_position: position });
        else await save({ ...patch, image_position: position }, intent);
        setPatch({});
        setSessionPatch(null);
        onHeaderPreviewChange(null);
    };

    return (
        <div className="course-cover-settings-panel">
            {sessionImage && (
                <fieldset disabled={saving} className="mb-4 border-b border-gray-200 pb-4">
                    <legend className="mb-2 text-xs font-bold">
                        {__('This session’s header', 'iarf-network')}
                    </legend>
                    <label
                        htmlFor={sessionLayoutId}
                        className="course-cover-fit-field mb-3 block text-xs font-bold"
                    >
                        {__('Session header style', 'iarf-network')}
                        <select
                            id={sessionLayoutId}
                            value={sessionLayout || 'default'}
                            onChange={(event) => {
                                const layout =
                                    event.target.value === 'default'
                                        ? null
                                        : (event.target.value as 'immersive' | 'split');
                                setSessionPatch((current) => ({
                                    ...current,
                                    syllabus_id: Number(sessionImage.id),
                                    header_layout: layout,
                                }));
                                previewHeader({}, sessionFit, layout);
                            }}
                            className="mt-1 w-full rounded border border-gray-300 bg-white p-2 font-normal"
                        >
                            <option value="default">
                                {draft.header_layout === 'split'
                                    ? __('Course default (split)', 'iarf-network')
                                    : __('Course default (immersive)', 'iarf-network')}
                            </option>
                            <option value="immersive">{__('Immersive', 'iarf-network')}</option>
                            <option value="split">{__('Split', 'iarf-network')}</option>
                        </select>
                    </label>
                    {sessionImage.image_url && (
                        <label
                            htmlFor={sessionFitId}
                            className="course-cover-fit-field mb-3 block text-xs font-bold"
                        >
                            {__('Session image fit', 'iarf-network')}
                            <select
                                id={sessionFitId}
                                value={sessionFit || 'default'}
                                onChange={(event) => {
                                    const fit =
                                        event.target.value === 'default'
                                            ? null
                                            : (event.target.value as 'contain' | 'cover');
                                    setSessionPatch((current) => ({
                                        ...current,
                                        syllabus_id: Number(sessionImage.id),
                                        image_fit: fit,
                                    }));
                                    previewHeader({}, fit);
                                }}
                                className="mt-1 w-full rounded border border-gray-300 bg-white p-2 font-normal"
                            >
                                <option value="default">
                                    {__('Use item default', 'iarf-network')}
                                </option>
                                <option value="contain">
                                    {__('Fit whole image', 'iarf-network')}
                                </option>
                                <option value="cover">
                                    {__('Fill area (crop)', 'iarf-network')}
                                </option>
                            </select>
                        </label>
                    )}
                    {sessionImage.image_url && (
                        <button
                            ref={sessionPositionTriggerRef}
                            type="button"
                            className="course-cover-control"
                            onClick={() =>
                                setPositioning({
                                    url:
                                        sessionImage.image_original_url ||
                                        sessionImage.image_url ||
                                        '',
                                    position: normalizeCoverPosition(sessionImage.image_position),
                                    aspect: getPreviewAspectRatio(),
                                    sessionId: Number(sessionImage.id),
                                })
                            }
                        >
                            {__('Reposition session image', 'iarf-network')}
                        </button>
                    )}
                    <p className="mt-2 mb-0 text-xs text-gray-500">
                        {__(
                            'Every time slot shares this session’s style, image, fit and position. Fit applies to split headers; small session thumbnails always fill their boxes.',
                            'iarf-network',
                        )}
                    </p>
                    {sessionPatch && (
                        <p role="status" className="mt-2 mb-0 text-xs text-primary">
                            {__(
                                'Previewing this session’s header. Save Draft keeps it private; Publish makes it visible to learners.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </fieldset>
            )}
            <fieldset disabled={saving} className="mb-4">
                <legend className="mb-2 text-xs font-bold">
                    {__('Header style', 'iarf-network')}
                </legend>
                <label>
                    <input
                        type="radio"
                        name={layoutId}
                        checked={draft.header_layout !== 'split'}
                        onChange={() => previewHeader({ header_layout: 'immersive' })}
                    />{' '}
                    {__('Immersive (default)', 'iarf-network')}
                </label>
                <label>
                    <input
                        type="radio"
                        name={layoutId}
                        checked={draft.header_layout === 'split'}
                        onChange={() => previewHeader({ header_layout: 'split' })}
                    />{' '}
                    {__('Split', 'iarf-network')}
                </label>
                {draft.header_layout === 'split' && (
                    <label
                        htmlFor={fitId}
                        className="course-cover-fit-field mt-3 block text-xs font-bold"
                    >
                        {__('Default image fit', 'iarf-network')}
                        <select
                            id={fitId}
                            value={draft.header_image_fit === 'cover' ? 'cover' : 'contain'}
                            onChange={(event) =>
                                previewHeader({
                                    header_image_fit: event.target.value as 'contain' | 'cover',
                                })
                            }
                            className="mt-1 w-full rounded border border-gray-300 bg-white p-2 font-normal"
                        >
                            <option value="contain">{__('Fit whole image', 'iarf-network')}</option>
                            <option value="cover">{__('Fill area (crop)', 'iarf-network')}</option>
                        </select>
                    </label>
                )}
                <p className="mt-2 mb-0 text-xs text-gray-500">
                    {__(
                        'The split header uses this default unless a session has its own fit setting. Immersive headers always fill the area. Reposition adjusts image placement.',
                        'iarf-network',
                    )}
                </p>
                {(patch.header_layout || patch.header_image_fit) && (
                    <p role="status" className="mt-2 mb-0 text-xs text-primary">
                        {__(
                            'Previewing header changes. Save Draft keeps them private; Publish makes them visible to learners.',
                            'iarf-network',
                        )}
                    </p>
                )}
            </fieldset>
            <fieldset disabled={saving}>
                <legend className="mb-2 text-xs font-bold">
                    {__('Item cover', 'iarf-network')}
                </legend>
                <label>
                    <input
                        type="radio"
                        name={modeId}
                        checked={draft.cover_mode !== 'schedule'}
                        onChange={() => setPatch((value) => ({ ...value, cover_mode: 'fixed' }))}
                    />{' '}
                    {__('Use the item’s own cover', 'iarf-network')}
                </label>
                <label>
                    <input
                        type="radio"
                        name={modeId}
                        checked={draft.cover_mode === 'schedule'}
                        onChange={() => setPatch((value) => ({ ...value, cover_mode: 'schedule' }))}
                    />{' '}
                    {__('Follow the session schedule', 'iarf-network')}
                </label>
                <p className="mt-2 mb-3 text-xs text-gray-500">
                    {__(
                        'The current session keeps its image until it ends, then the next session takes over. Without an item cover, this happens automatically on About and in the catalogue. Opening a session uses its own image, with the item cover as fallback.',
                        'iarf-network',
                    )}
                </p>
                {draft.image_url && (
                    <button
                        type="button"
                        className="mb-3 text-xs text-gray-500 underline underline-offset-2"
                        disabled={saving || followsSessions}
                        onClick={() =>
                            setPatch((value) => ({
                                ...value,
                                image_url: '',
                                image_attachment_id: 0,
                                image_thumbnail_path: '',
                            }))
                        }
                    >
                        {__('Remove item cover', 'iarf-network')}
                    </button>
                )}
            </fieldset>
            <div className="flex flex-wrap gap-2">
                <button
                    ref={pickerTriggerRef}
                    type="button"
                    disabled={saving || followsSessions}
                    onClick={() => setPicking(true)}
                    aria-label={__('Choose page cover', 'iarf-network')}
                    className="course-cover-control"
                >
                    {__('Cover image', 'iarf-network')}
                </button>
                {draft.image_url && (
                    <button
                        ref={positionTriggerRef}
                        type="button"
                        disabled={saving || followsSessions}
                        className="course-cover-control"
                        onClick={() =>
                            setPositioning({
                                url: draft.image_url || '',
                                position: normalizeCoverPosition(draft.image_position),
                                aspect: getPreviewAspectRatio(),
                            })
                        }
                    >
                        {__('Reposition', 'iarf-network')}
                    </button>
                )}
                <button
                    ref={cardTriggerRef}
                    type="button"
                    disabled={saving || dirty}
                    onClick={() => setEditingCard(true)}
                    aria-label={__('Edit catalogue thumbnail', 'iarf-network')}
                    title={
                        dirty
                            ? __('Save the cover settings before editing the card.', 'iarf-network')
                            : __('Edit catalogue thumbnail', 'iarf-network')
                    }
                    className="course-cover-control"
                >
                    {__('Card', 'iarf-network')}
                </button>
            </div>
            {followsSessions && (
                <p className="mt-3 mb-0 text-xs text-gray-500">
                    {__(
                        'Session images control the header. The stored item cover remains a fallback. Choose “Use the item’s own cover” to edit it.',
                        'iarf-network',
                    )}
                </p>
            )}
            {patch.image_url && (
                <img
                    src={patch.image_url}
                    alt={__('Selected page cover preview', 'iarf-network')}
                    className="mt-3 h-24 w-full rounded object-cover"
                    style={{ objectPosition: coverObjectPosition(draft.image_position) }}
                />
            )}
            <p className="mt-3 mb-0 text-xs text-gray-500">
                {hasCustomCatalogueImage(course)
                    ? __('The catalogue thumbnail has its own image.', 'iarf-network')
                    : __('The catalogue thumbnail follows the page cover.', 'iarf-network')}{' '}
                {__('Both have independent crops.', 'iarf-network')}
            </p>
            {card.url && (
                <img
                    src={card.url}
                    alt={__('Catalogue thumbnail preview', 'iarf-network')}
                    style={{ objectPosition: coverObjectPosition(card.position) }}
                    className="mt-2 h-12 w-20 rounded object-cover"
                />
            )}
            {error && (
                <p role="alert" className="mt-3 text-sm text-red-800">
                    {error}
                </p>
            )}
            <p className="mt-4 text-xs text-gray-500">
                <CourseQuickEditPublishHelp course={course} />
            </p>
            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    disabled={saving || !dirty}
                    className="course-cover-control"
                    onClick={() => void saveSettings('draft')}
                >
                    {saving ? __('Saving…', 'iarf-network') : __('Save Draft', 'iarf-network')}
                </button>
                <button
                    type="button"
                    disabled={saving || !canPublish}
                    className="course-cover-control"
                    title={
                        !canPublish
                            ? __('Publishing is unavailable for this item.', 'iarf-network')
                            : undefined
                    }
                    onClick={() => void saveSettings('publish')}
                >
                    {__('Publish', 'iarf-network')}
                </button>
                <button
                    type="button"
                    disabled={saving || !dirty}
                    className="course-cover-control"
                    onClick={discardChanges}
                >
                    {__('Discard changes', 'iarf-network')}
                </button>
            </div>
            {picking && (
                <MediaLibraryModal
                    mediaType="image"
                    returnObject
                    onSelect={selectImage}
                    title={__('Choose page cover', 'iarf-network')}
                    selectLabel={__('Use selected image', 'iarf-network')}
                    onClose={() => {
                        setPicking(false);
                        window.setTimeout(() => pickerTriggerRef.current?.focus(), 0);
                    }}
                />
            )}
            {positioning && (
                <CoverPositionDialog
                    imageUrl={positioning.url}
                    initialPosition={positioning.position}
                    surface={positioning.sessionId ? 'session' : 'page'}
                    previewAspectRatio={positioning.aspect}
                    imageFit={
                        draft.header_layout === 'split'
                            ? positioning.sessionId
                                ? effectiveSessionFit
                                : draft.header_image_fit || 'contain'
                            : 'cover'
                    }
                    saveLabel={__('Save Draft', 'iarf-network')}
                    saveDescription={__(
                        'Save Draft keeps the adjustment for later. Publish includes all current draft changes.',
                        'iarf-network',
                    )}
                    onSave={(position) => savePosition(position, 'draft')}
                    onPublish={
                        canPublish ? (position) => savePosition(position, 'publish') : undefined
                    }
                    onClose={() => {
                        const trigger = positioning.sessionId
                            ? sessionPositionTriggerRef
                            : positionTriggerRef;
                        setPositioning(null);
                        window.setTimeout(() => trigger.current?.focus(), 0);
                    }}
                />
            )}
            {editingCard && (
                <CourseCatalogueImageDialog
                    course={course}
                    canPublish={canPublish}
                    onSaveCourse={save}
                    onClose={() => {
                        setEditingCard(false);
                        window.setTimeout(() => cardTriggerRef.current?.focus(), 0);
                    }}
                />
            )}
        </div>
    );
}
