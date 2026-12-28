import { Controller } from 'react-hook-form';
import CoverPositionDialog from '../../components/CoverPositionDialog';
import { coverObjectPosition, normalizeCoverPosition } from '@/shared/media/coverPosition';
import RichTextEditor from '@/shared/components/RichTextEditor';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import CourseIdentityEditor from './components/CourseIdentityEditor';
import Icon from '../../../../shared/components/Icon';
import { contentAccessLabels, settings } from './courseWizardShared';
import type { CourseWizardView } from './courseWizardView';
import { __ } from '@/shared/i18n/wordpress';

export function CourseStep({ wizard }: { wizard: CourseWizardView }) {
    const {
        isEdit,
        imageUrl,
        imagePosition,
        headerLayout,
        followsSessions,
        coverPreviewFit,
        coverPreviewAspectRatio,
        catalogueImageUrl,
        catalogueImagePosition,
        courseType,
        accessMode,
        currentTimezone,
        registerBasic,
        submitBasic,
        setBasicValue,
        basicControl,
        basicErrors,
        createdId,
        showMedia,
        setShowMedia,
        setMediaTarget,
        setShowUserSearch,
        isFormReady,
        positioningCover,
        setPositioningCover,
        positioningCatalogue,
        setPositioningCatalogue,
        wasPublished,
        selectWizardStep,
        course,
        handleBasicSubmit,
        handleBasicRefused,
        basicMutation,
        updateBasicMutation,
        saveSettingsMutation,
        clearCoverImage,
        clearCatalogueImage,
    } = wizard;
    return (
        <form
            inert={
                basicMutation.isPending ||
                updateBasicMutation.isPending ||
                saveSettingsMutation.isPending
            }
            onSubmit={submitBasic(handleBasicSubmit, handleBasicRefused)}
            className="bg-white p-4 sm:p-8 rounded-xl border border-gray-200 shadow-sm space-y-6"
        >
            <div>
                <label
                    htmlFor="course-title"
                    className="block text-sm font-bold text-gray-700 mb-1"
                >
                    {__('Title', 'iarf-network')}
                </label>
                <input
                    id="course-title"
                    {...registerBasic('title')}
                    className="w-full p-3 border border-gray-300 rounded-lg"
                />
                {basicErrors.title && (
                    <span className="text-red-500 text-xs">
                        {String(basicErrors.title.message)}
                    </span>
                )}
            </div>
            <div>
                <p className="block text-sm font-bold text-gray-700 mb-1">
                    {__('Description', 'iarf-network')}
                </p>
                <div className="prose max-w-none">
                    {isFormReady ? (
                        <Controller
                            name="description"
                            control={basicControl}
                            render={({ field }) => (
                                <RichTextEditor
                                    pictures={false}
                                    value={field.value || ''}
                                    onChange={field.onChange}
                                    ariaLabel={__('Description', 'iarf-network')}
                                />
                            )}
                        />
                    ) : (
                        <div className="h-64 bg-gray-50 animate-pulse rounded-lg border border-gray-200"></div>
                    )}
                </div>
            </div>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                <div>
                    <label
                        htmlFor="course-type"
                        className="block text-sm font-bold text-gray-700 mb-1"
                    >
                        {__('Type', 'iarf-network')}
                    </label>
                    <select
                        id="course-type"
                        {...registerBasic('type')}
                        className="w-full p-3 border border-gray-300 rounded-lg bg-white"
                    >
                        <option value="live">{__('Live / Cohort', 'iarf-network')}</option>
                        <option value="self-paced">{__('Self-Paced', 'iarf-network')}</option>
                        <option value="webinar">{__('Webinar', 'iarf-network')}</option>
                        <option value="series">{__('Discussion Series', 'iarf-network')}</option>
                        <option value="event">
                            {__('Event (conference or congress recordings)', 'iarf-network')}
                        </option>
                    </select>
                </div>
                <div>
                    <label
                        htmlFor="course-status"
                        className="block text-sm font-bold text-gray-700 mb-1"
                    >
                        {__('Status', 'iarf-network')}
                    </label>
                    <select
                        id="course-status"
                        {...registerBasic('status')}
                        disabled={course?.status === 'published'}
                        className="w-full p-3 border border-gray-300 rounded-lg bg-white disabled:bg-gray-100 disabled:text-gray-500"
                    >
                        <option value="draft">{__('Draft', 'iarf-network')}</option>
                        <option value="published" disabled>
                            {__('Published (managed by publication)', 'iarf-network')}
                        </option>
                        {/* A course that has been published leaves the catalogue through
                            Return to draft under Publish; the server refuses archiving it. */}
                        <option value="archived" disabled={wasPublished}>
                            {wasPublished
                                ? __('Archived (only for courses never published)', 'iarf-network')
                                : __('Archived', 'iarf-network')}
                        </option>
                    </select>
                    <p className="mt-1 text-xs text-gray-500">
                        {!isEdit
                            ? __(
                                  'Create a private draft first. Then use Publish in the workspace header to publish it.',
                                  'iarf-network',
                              )
                            : course?.status === 'published'
                              ? __(
                                    'The public revision stays live while you edit. Save your changes, then open Publish in the workspace header to publish a new revision. To take the course down, choose Return to draft there.',
                                    'iarf-network',
                                )
                              : wasPublished
                                ? __(
                                      'Back in draft: learners no longer see it. Open Publish in the workspace header to publish it again.',
                                      'iarf-network',
                                  )
                                : __(
                                      'Save your changes, then open Publish in the workspace header.',
                                      'iarf-network',
                                  )}
                    </p>
                </div>
                <div>
                    <p className="block text-sm font-bold text-gray-700 mb-1">
                        {__('Content Access', 'iarf-network')}
                    </p>
                    {/* Changed in Settings only, where its consequences are explained. */}
                    <p className="m-0 p-3 text-sm text-gray-800">
                        {contentAccessLabels()[accessMode] ?? contentAccessLabels().members}
                        {createdId ? (
                            <>
                                {' · '}
                                <button
                                    type="button"
                                    onClick={() => void selectWizardStep(3)}
                                    className="font-bold text-primary underline"
                                >
                                    {__('Change in Settings', 'iarf-network')}
                                </button>
                            </>
                        ) : (
                            <span className="block text-xs text-gray-500">
                                {__(
                                    'You can change it in Settings once the course exists.',
                                    'iarf-network',
                                )}
                            </span>
                        )}
                    </p>
                </div>
            </div>
            <div>
                <TimezoneCombobox
                    id="course-timezone"
                    label={__('Course Timezone', 'iarf-network')}
                    value={currentTimezone || ''}
                    onChange={(timezone) =>
                        setBasicValue('timezone', timezone, { shouldDirty: true })
                    }
                />
                <input type="hidden" {...registerBasic('timezone')} />
            </div>
            <div>
                <p className="block text-sm font-bold text-gray-700 mb-1">
                    {__('Course page cover', 'iarf-network')}
                </p>
                <label className="mb-3 block text-xs font-bold text-gray-700">
                    {__('Header style', 'iarf-network')}
                    <select
                        {...registerBasic('header_layout')}
                        className="mt-1 block w-full rounded-lg border border-gray-300 p-2 text-sm font-normal"
                    >
                        <option value="immersive">{__('Immersive', 'iarf-network')}</option>
                        <option value="split">{__('Split', 'iarf-network')}</option>
                    </select>
                </label>
                {headerLayout === 'split' && (
                    <label className="mb-3 block text-xs font-bold text-gray-700">
                        {__('Image fit', 'iarf-network')}
                        <select
                            {...registerBasic('header_image_fit')}
                            className="mt-1 block w-full rounded-lg border border-gray-300 p-2 text-sm font-normal"
                        >
                            <option value="contain">{__('Fit whole image', 'iarf-network')}</option>
                            <option value="cover">{__('Fill area (crop)', 'iarf-network')}</option>
                        </select>
                    </label>
                )}
                <p className="mb-2 text-xs text-gray-500">
                    {__(
                        'The item’s own cover also acts as a fallback when a session has no image.',
                        'iarf-network',
                    )}
                </p>
                <label className="mb-3 block text-xs font-bold text-gray-700">
                    {__('Cover behavior', 'iarf-network')}
                    <select
                        {...registerBasic('cover_mode')}
                        className="mt-1 block w-full rounded-lg border border-gray-300 p-2 text-sm font-normal"
                    >
                        <option value="fixed">
                            {__('Use the item’s own cover', 'iarf-network')}
                        </option>
                        <option value="schedule">
                            {__('Follow the session schedule', 'iarf-network')}
                        </option>
                    </select>
                </label>
                <p className="mb-3 text-xs text-gray-500">
                    {followsSessions
                        ? __(
                              'Session images control the header. The stored item cover remains a fallback. Choose “Use the item’s own cover” to edit it.',
                              'iarf-network',
                          )
                        : __(
                              'Opening a session uses its own image, with the item cover as fallback.',
                              'iarf-network',
                          )}
                </p>
                <div className="flex flex-wrap items-start gap-4">
                    {imageUrl ? (
                        <div className="relative">
                            <img
                                src={imageUrl}
                                className="h-24 w-40 rounded border border-gray-200 object-cover"
                                style={{
                                    objectPosition: coverObjectPosition(imagePosition),
                                }}
                                alt={__('Selected course page cover', 'iarf-network')}
                            />
                            <button
                                type="button"
                                aria-label={__('Remove course page cover', 'iarf-network')}
                                onClick={clearCoverImage}
                                disabled={followsSessions}
                                className="absolute -right-2 -top-2 flex h-7 w-7 items-center justify-center rounded-full bg-red-500 text-xs text-white shadow-sm disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                <Icon name="times" />
                            </button>
                        </div>
                    ) : (
                        <div className="flex h-24 w-40 items-center justify-center rounded border border-gray-200 bg-gray-100 text-gray-600">
                            {__('No Image', 'iarf-network')}
                        </div>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            disabled={followsSessions}
                            onClick={() => {
                                setMediaTarget('cover');
                                setShowMedia(true);
                            }}
                            className="rounded border border-gray-300 bg-white px-4 py-2 text-sm font-bold hover:bg-gray-50"
                        >
                            {__('Select Image', 'iarf-network')}
                        </button>
                        {imageUrl && (
                            <button
                                type="button"
                                disabled={followsSessions}
                                onClick={() => setPositioningCover(true)}
                                className="rounded border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-primary hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {__('Reposition page cover', 'iarf-network')}
                            </button>
                        )}
                    </div>
                </div>
                {positioningCover && imageUrl && !showMedia && (
                    <CoverPositionDialog
                        key={`page-${imageUrl}`}
                        imageUrl={imageUrl}
                        initialPosition={normalizeCoverPosition(imagePosition)}
                        surface="page"
                        imageFit={coverPreviewFit}
                        previewAspectRatio={coverPreviewAspectRatio}
                        saveLabel={__('Use this position', 'iarf-network')}
                        saveDescription={__(
                            'Only the course page cover changes. Save your course details to keep this position in the working draft.',
                            'iarf-network',
                        )}
                        onSave={(position) =>
                            setBasicValue('image_position', position, { shouldDirty: true })
                        }
                        onClose={() => setPositioningCover(false)}
                    />
                )}
                <input type="hidden" {...registerBasic('image_url')} />
                <input type="hidden" {...registerBasic('image_attachment_id')} />
                <input type="hidden" {...registerBasic('image_thumbnail_path')} />
            </div>
            <div>
                <p className="block text-sm font-bold text-gray-700 mb-1">
                    {__('Catalogue card thumbnail', 'iarf-network')}
                </p>
                <p className="mb-2 text-xs text-gray-500">
                    {catalogueImageUrl
                        ? __(
                              'Dedicated card image with its own crop. Changes only this surface.',
                              'iarf-network',
                          )
                        : __(
                              'Currently uses the page cover image with an independent card crop. Select a dedicated image or keep the fallback.',
                              'iarf-network',
                          )}
                </p>
                <div className="flex flex-wrap items-start gap-4">
                    {catalogueImageUrl || imageUrl ? (
                        <div className="relative">
                            <img
                                src={catalogueImageUrl || imageUrl}
                                className="aspect-video h-24 w-40 rounded border border-gray-200 object-cover"
                                style={{
                                    objectPosition: coverObjectPosition(
                                        catalogueImagePosition ?? imagePosition,
                                    ),
                                }}
                                alt={__('Selected catalogue card thumbnail', 'iarf-network')}
                            />
                            {catalogueImageUrl && (
                                <button
                                    type="button"
                                    aria-label={__(
                                        'Remove catalogue thumbnail and use page cover',
                                        'iarf-network',
                                    )}
                                    onClick={clearCatalogueImage}
                                    className="absolute -right-2 -top-2 flex h-7 w-7 items-center justify-center rounded-full bg-red-500 text-xs text-white shadow-sm"
                                >
                                    <Icon name="times" />
                                </button>
                            )}
                        </div>
                    ) : (
                        <div className="flex h-24 w-40 items-center justify-center rounded border border-gray-200 bg-gray-100 text-gray-600">
                            {__('No Image', 'iarf-network')}
                        </div>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={() => {
                                setMediaTarget('catalogue');
                                setShowMedia(true);
                            }}
                            className="rounded border border-gray-300 bg-white px-4 py-2 text-sm font-bold hover:bg-gray-50"
                        >
                            {__('Select Image', 'iarf-network')}
                        </button>
                        {(catalogueImageUrl || imageUrl) && (
                            <button
                                type="button"
                                onClick={() => setPositioningCatalogue(true)}
                                className="rounded border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-primary hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {__('Reposition card thumbnail', 'iarf-network')}
                            </button>
                        )}
                        {catalogueImageUrl && (
                            <button
                                type="button"
                                onClick={clearCatalogueImage}
                                className="rounded border border-gray-300 bg-white px-4 py-2 text-sm font-bold hover:bg-gray-50"
                            >
                                {__('Use page cover', 'iarf-network')}
                            </button>
                        )}
                    </div>
                </div>
                {positioningCatalogue && (catalogueImageUrl || imageUrl) && !showMedia && (
                    <CoverPositionDialog
                        key={`card-${catalogueImageUrl || imageUrl}`}
                        imageUrl={catalogueImageUrl || imageUrl || ''}
                        initialPosition={normalizeCoverPosition(
                            catalogueImagePosition ?? imagePosition,
                        )}
                        surface="card"
                        saveLabel={__('Use this position', 'iarf-network')}
                        saveDescription={__(
                            'Only the catalogue card thumbnail changes. Save your course details to keep this position in the working draft.',
                            'iarf-network',
                        )}
                        onSave={(position) =>
                            setBasicValue('catalogue_image_position', position, {
                                shouldDirty: true,
                            })
                        }
                        onClose={() => setPositioningCatalogue(false)}
                    />
                )}
                <input type="hidden" {...registerBasic('catalogue_image_url')} />
                <input type="hidden" {...registerBasic('catalogue_image_attachment_id')} />
                <input type="hidden" {...registerBasic('catalogue_image_thumbnail_path')} />
            </div>

            <CourseIdentityEditor
                control={basicControl}
                register={registerBasic}
                isAdmin={Boolean(settings.is_site_admin)}
                libraryConnected={Boolean(wizard.lmsFeatureSettings?.connections?.library)}
                manager={
                    course?.manager ||
                    (settings.user_id
                        ? {
                              id: settings.user_id,
                              name: settings.user_name,
                              avatar: settings.user_avatar,
                          }
                        : null)
                }
                courseId={createdId}
                courseType={courseType}
                onManagerSearch={() => setShowUserSearch(true)}
            />
            <div className="flex justify-end pt-4">
                <button
                    type="submit"
                    className="bg-primary text-white px-8 py-3 rounded-lg font-bold hover:opacity-90"
                >
                    {updateBasicMutation.isPending
                        ? __('Saving…', 'iarf-network')
                        : isEdit
                          ? __('Save details', 'iarf-network')
                          : __('Create & Continue', 'iarf-network')}
                </button>
            </div>
        </form>
    );
}
