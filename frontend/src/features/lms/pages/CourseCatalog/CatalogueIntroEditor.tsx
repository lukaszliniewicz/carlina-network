import { useEffect, useId, useRef, useState } from 'react';
import RichTextEditor from '@/shared/components/RichTextEditor';
import Icon from '@/shared/components/Icon';
import { Button, Heading, TextField } from '@/shared/components/ui';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import type { MediaLibraryItem } from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import CoverPositionDialog from '../../components/CoverPositionDialog';
import { coverObjectPosition } from '@/shared/media/coverPosition';
import type { CatalogueHeaderDraft } from './useCatalogueIntroDraft';
import './catalogueHeaderEditor.css';

interface CatalogueIntroEditorProps {
    value: string;
    header: CatalogueHeaderDraft;
    onHeaderChange: (patch: Partial<CatalogueHeaderDraft>) => void;
    getPreviewAspectRatio: () => number;
    editMode: 'visual' | 'code';
    onModeChange: (mode: 'visual' | 'code') => void;
    onChange: (value: string) => void;
    onCancel: () => void;
    onSave: () => void;
    saving: boolean;
    error?: string;
}

// Draft and mode live in CourseList so hiding this surface preserves the editing session.
export default function CatalogueIntroEditor({
    value,
    header,
    onHeaderChange,
    getPreviewAspectRatio,
    editMode,
    onModeChange,
    onChange,
    onCancel,
    onSave,
    saving,
    error,
}: CatalogueIntroEditorProps) {
    const titleId = useId();
    const overlayColorId = useId();
    const overlayIntensityId = useId();
    const overlayHelpId = useId();
    const [pickingImage, setPickingImage] = useState(false);
    const [positioningImage, setPositioningImage] = useState(false);
    const [previewAspectRatio, setPreviewAspectRatio] = useState(3);
    const [imageError, setImageError] = useState('');
    const imageTriggerRef = useRef<HTMLButtonElement>(null);
    const positionTriggerRef = useRef<HTMLButtonElement>(null);
    const editorRef = useRef<HTMLElement>(null);
    useEffect(() => {
        editorRef.current?.scrollIntoView({ block: 'start' });
        editorRef.current
            ?.querySelector<HTMLInputElement>('input[type="text"]')
            ?.focus({ preventScroll: true });
    }, []);
    const closeImagePicker = () => {
        setPickingImage(false);
        window.setTimeout(() => imageTriggerRef.current?.focus(), 0);
    };
    const closePositioning = () => {
        setPositioningImage(false);
        window.setTimeout(() => positionTriggerRef.current?.focus(), 0);
    };
    const selectImage = (image: MediaLibraryItem) => {
        const id = Number(image.id);
        const url = image.source_url || image.url || image.selectedUrl || '';
        if (!Number.isInteger(id) || id < 1 || !url) {
            setImageError(__('Choose an image from the media library.', 'iarf-network'));
            return;
        }
        onHeaderChange({
            imageAttachmentId: id,
            imageUrl: url,
            imagePosition: { x: 50, y: 50 },
        });
        setImageError('');
        closeImagePicker();
    };
    return (
        <section
            ref={editorRef}
            className="catalogue-header-editor animate-fade-in"
            aria-label={__('Edit catalogue header', 'iarf-network')}
        >
            <div className="catalogue-header-editor-heading">
                <Heading as="h2" size="card">
                    {__('Catalogue header', 'iarf-network')}
                </Heading>
                <p>
                    {__(
                        'Preview your changes above. Save to make them visible on the catalogue.',
                        'iarf-network',
                    )}
                </p>
            </div>
            <div className="catalogue-header-fields">
                <fieldset className="catalogue-header-cover-field">
                    <legend className="catalogue-header-field-label">
                        {__('Cover image', 'iarf-network')}
                    </legend>
                    {header.imageUrl && (
                        <img
                            className="catalogue-header-cover-preview"
                            src={header.imageUrl}
                            alt=""
                            style={{ objectPosition: coverObjectPosition(header.imagePosition) }}
                        />
                    )}
                    <div className="catalogue-header-cover-buttons">
                        <button
                            ref={imageTriggerRef}
                            type="button"
                            className="iarf-ui-button iarf-ui-button--default iarf-ui-button--sm"
                            disabled={saving}
                            onClick={() => setPickingImage(true)}
                        >
                            <Icon name="image" />{' '}
                            {header.imageAttachmentId > 0
                                ? __('Change image', 'iarf-network')
                                : __('Choose image', 'iarf-network')}
                        </button>
                        {header.imageUrl && (
                            <button
                                ref={positionTriggerRef}
                                type="button"
                                className="iarf-ui-button iarf-ui-button--default iarf-ui-button--sm"
                                disabled={saving}
                                onClick={() => {
                                    setPreviewAspectRatio(getPreviewAspectRatio());
                                    setPositioningImage(true);
                                }}
                            >
                                <Icon name="sliders" /> {__('Reposition', 'iarf-network')}
                            </button>
                        )}
                        {header.imageAttachmentId > 0 && (
                            <Button
                                size="sm"
                                variant="ghost"
                                label={__('Remove image', 'iarf-network')}
                                disabled={saving}
                                onClick={() =>
                                    onHeaderChange({
                                        imageAttachmentId: 0,
                                        imageUrl: '',
                                        imagePosition: { x: 50, y: 50 },
                                    })
                                }
                            />
                        )}
                    </div>
                    <p className="catalogue-header-field-help">
                        {__(
                            'Use a wide image. Its crop adapts to the screen without stretching. The selected image will be visible to all visitors when saved.',
                            'iarf-network',
                        )}
                    </p>
                    {header.imageAttachmentId > 0 && !header.imageUrl && (
                        <p className="catalogue-header-field-help">
                            {__(
                                'This image is unavailable. Choose another image or remove it.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {imageError && (
                        <p role="alert" className="catalogue-header-error">
                            {imageError}
                        </p>
                    )}
                </fieldset>
                <fieldset
                    className="catalogue-header-overlay-field"
                    aria-describedby={overlayHelpId}
                >
                    <legend className="catalogue-header-field-label">
                        {__('Image overlay', 'iarf-network')}
                    </legend>
                    <div className="catalogue-header-overlay-controls">
                        <div className="catalogue-header-overlay-color">
                            <label htmlFor={overlayColorId}>{__('Colour', 'iarf-network')}</label>
                            <input
                                id={overlayColorId}
                                type="color"
                                value={header.overlayColor}
                                onInput={(event) =>
                                    onHeaderChange({ overlayColor: event.currentTarget.value })
                                }
                            />
                        </div>
                        <div className="catalogue-header-overlay-intensity">
                            <div className="catalogue-header-overlay-intensity-label">
                                <label htmlFor={overlayIntensityId}>
                                    {__('Intensity', 'iarf-network')}
                                </label>
                                <output htmlFor={overlayIntensityId}>
                                    {header.overlayIntensity}%
                                </output>
                            </div>
                            <input
                                id={overlayIntensityId}
                                type="range"
                                min={0}
                                max={100}
                                step={1}
                                value={header.overlayIntensity}
                                aria-valuetext={`${header.overlayIntensity}%`}
                                onChange={(event) =>
                                    onHeaderChange({ overlayIntensity: Number(event.target.value) })
                                }
                            />
                        </div>
                    </div>
                    <p id={overlayHelpId} className="catalogue-header-field-help">
                        {__(
                            'Applies to the cover image. Increase the intensity to keep white text readable; 0% removes the overlay.',
                            'iarf-network',
                        )}
                    </p>
                </fieldset>
                <div>
                    <label htmlFor={titleId} className="catalogue-header-field-label">
                        {__('Title', 'iarf-network')}
                    </label>
                    <TextField
                        id={titleId}
                        value={header.title}
                        maxLength={200}
                        placeholder={__('E-Learning Platform', 'iarf-network')}
                        onChange={(event) => onHeaderChange({ title: event.target.value })}
                    />
                </div>
            </div>
            <div className="flex justify-between items-center mb-3">
                <span className="catalogue-header-field-label">
                    {__('Subtitle / description', 'iarf-network')}
                </span>
                <div className="flex bg-gray-100 rounded p-1">
                    <button
                        type="button"
                        onClick={() => onModeChange('visual')}
                        className={`px-3 py-1 text-xs font-bold rounded transition-all ${editMode === 'visual' ? 'bg-white shadow-sm text-primary' : 'text-gray-500 hover:text-gray-700'}`}
                    >
                        {__('Visual', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        onClick={() => onModeChange('code')}
                        className={`px-3 py-1 text-xs font-bold rounded transition-all ${editMode === 'code' ? 'bg-white shadow-sm text-primary' : 'text-gray-500 hover:text-gray-700'}`}
                    >
                        {__('HTML / Code', 'iarf-network')}
                    </button>
                </div>
            </div>

            {editMode === 'visual' ? (
                <div className="mb-3 border border-gray-200 rounded-lg overflow-hidden">
                    <RichTextEditor
                        pictures={false}
                        value={value}
                        onChange={onChange}
                        placeholder={__('Header description', 'iarf-network')}
                    />
                </div>
            ) : (
                <textarea
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    className="w-full h-64 p-3 border border-gray-300 rounded-lg font-mono text-sm mb-3"
                    placeholder={__('<p>Welcome to our learning community…</p>', 'iarf-network')}
                    aria-label={__('Header description HTML', 'iarf-network')}
                />
            )}

            {error && (
                <p role="alert" className="catalogue-header-error">
                    {error}
                </p>
            )}
            <div className="flex gap-2 justify-end items-center flex-wrap">
                {editMode === 'visual' && (
                    <div className="text-xs text-gray-500 mr-auto">
                        <Icon name="circle-info" className="mr-1" />{' '}
                        {__(
                            'Switch to HTML mode to edit the formatted description.',
                            'iarf-network',
                        )}
                    </div>
                )}
                <button
                    type="button"
                    onClick={onCancel}
                    className="px-3 py-1.5 text-xs font-bold text-gray-500 hover:bg-gray-100 rounded"
                >
                    {__('Cancel', 'iarf-network')}
                </button>
                <button
                    type="button"
                    onClick={onSave}
                    disabled={saving}
                    className="px-3 py-1.5 text-xs font-bold bg-primary text-white rounded hover:opacity-90"
                >
                    {saving ? __('Saving...', 'iarf-network') : __('Save Changes', 'iarf-network')}
                </button>
            </div>
            {pickingImage && (
                <MediaLibraryModal
                    mediaType="image"
                    returnObject
                    title={__('Choose catalogue cover', 'iarf-network')}
                    selectLabel={__('Use this image', 'iarf-network')}
                    onSelect={selectImage}
                    onClose={closeImagePicker}
                />
            )}
            {positioningImage && header.imageUrl && (
                <CoverPositionDialog
                    imageUrl={header.imageUrl}
                    initialPosition={header.imagePosition}
                    surface="catalogue"
                    previewAspectRatio={previewAspectRatio}
                    saveLabel={__('Apply position', 'iarf-network')}
                    saveDescription={__(
                        'Apply this crop to the header preview, then save your changes.',
                        'iarf-network',
                    )}
                    onSave={(imagePosition) => onHeaderChange({ imagePosition })}
                    onClose={closePositioning}
                />
            )}
        </section>
    );
}
