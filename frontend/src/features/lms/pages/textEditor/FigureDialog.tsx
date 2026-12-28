import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { __, sprintf } from '@/shared/i18n/wordpress';
import {
    completeFigureUpload,
    FIGURE_FILE_TYPES,
    pageApiError,
    putFigureBytes,
    startFigureUpload,
    type FigureFileType,
} from '@/api/lms/pages';
import type { PageFigureDisplay, PageFigureWidth } from '../pageSchema';
import { Dialog } from '@/shared/components/ui';

const fieldLabel = 'mb-1 block text-sm font-bold text-slate-800';
const fieldInput =
    'w-full rounded-lg border border-slate-300 px-3 py-2 text-base text-slate-900 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/30';
const fieldHelp = 'mt-1 text-sm text-slate-600';

const ALT_LIMIT = 500;

/** A figure as the editor holds it: what is stored, and what the read gave it to show. */
export interface FigureValue extends PageFigureDisplay {
    attachmentId: string;
    alt: string;
    caption: string;
    width: PageFigureWidth;
}

const isFigureType = (type: string): type is FigureFileType =>
    (FIGURE_FILE_TYPES as readonly string[]).includes(type);

const sha256 = async (file: Blob): Promise<string | undefined> => {
    try {
        const digest = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
        return Array.from(new Uint8Array(digest), (byte) =>
            byte.toString(16).padStart(2, '0'),
        ).join('');
    } catch {
        // No digest on an insecure origin: the server checks the size and the image itself.
        return undefined;
    }
};

const newKey = () =>
    typeof crypto !== 'undefined' && 'randomUUID' in crypto
        ? `figure-${crypto.randomUUID()}`
        : `figure-${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;

/**
 * Add an image or SVG diagram to a text, or change one (lessons plan P6). The file is uploaded
 * when the figure is inserted, so closing the dialog leaves nothing behind; a failed upload
 * tried again with the same file is the same upload.
 */
export default function FigureDialog({
    courseId,
    pageId,
    language,
    initial,
    onSave,
    onClose,
}: {
    courseId: string | number;
    pageId: number;
    /** The translation's language when the figure is a translation's own; null for the text. */
    language: string | null;
    initial: FigureValue | null;
    onSave: (value: FigureValue) => void;
    onClose: () => void;
}) {
    const fileId = useId();
    const fileHelpId = useId();
    const altId = useId();
    const altHelpId = useId();
    const captionId = useId();
    const widthNameId = useId();
    const [file, setFile] = useState<File | null>(null);
    const [fileError, setFileError] = useState<string | null>(null);
    const [alt, setAlt] = useState(initial?.alt ?? '');
    const [decorative, setDecorative] = useState(Boolean(initial && initial.alt === ''));
    const [caption, setCaption] = useState(initial?.caption ?? '');
    const [width, setWidth] = useState<PageFigureWidth>(initial?.width ?? 'text');
    const [busy, setBusy] = useState<null | { progress: number }>(null);
    const [error, setError] = useState<string | null>(null);
    // One key per chosen file: trying the same file again resumes the same upload.
    const keyRef = useRef<string>(newKey());

    const preview = useMemo(() => (file ? URL.createObjectURL(file) : null), [file]);
    useEffect(() => () => (preview ? URL.revokeObjectURL(preview) : undefined), [preview]);
    const shown = preview ?? initial?.src ?? null;

    const altMissing = !decorative && alt.trim() === '';
    const needsFile = !initial && !file;
    const submitDisabled = busy !== null || needsFile || altMissing || fileError !== null;

    const choose = (chosen: File | null) => {
        setError(null);
        keyRef.current = newKey();
        if (!chosen) {
            setFile(null);
            setFileError(null);
            return;
        }
        if (!isFigureType(chosen.type)) {
            setFile(null);
            setFileError(
                __(
                    'Choose a JPEG, PNG, GIF, WebP or AVIF image, or an SVG diagram.',
                    'iarf-network',
                ),
            );
            return;
        }
        setFileError(null);
        setFile(chosen);
    };

    const submit = async () => {
        if (submitDisabled) return;
        const described = {
            alt: decorative ? '' : alt.trim(),
            caption: caption.trim(),
            width,
        };
        if (!file && initial) {
            onSave({ ...initial, ...described });
            return;
        }
        if (!file || !isFigureType(file.type)) return;
        setError(null);
        setBusy({ progress: 0 });
        try {
            const checksum = await sha256(file);
            const ticket = await startFigureUpload(courseId, pageId, {
                file_name: file.name,
                file_type: file.type,
                file_size: file.size,
                idempotency_key: keyRef.current,
                ...(checksum ? { checksum_sha256: checksum } : {}),
                ...(language ? { language } : {}),
            });
            await putFigureBytes(ticket, file, (progress) => setBusy({ progress }));
            const receipt = await completeFigureUpload(courseId, pageId, ticket.upload_id);
            onSave({
                attachmentId: String(receipt.attachment_id),
                ...described,
                src: receipt.preview.src || null,
                fullSrc: receipt.preview.full_src || null,
                mediaKind: receipt.media_kind,
                naturalWidth: receipt.width,
                naturalHeight: receipt.height,
            });
        } catch (failure) {
            const problem = pageApiError(failure);
            setError(
                problem?.code === 'figure_svg_rejected'
                    ? __(
                          'This SVG carries scripts or outside references, which a text cannot show. Export it again as a plain drawing, or as a PNG.',
                          'iarf-network',
                      )
                    : problem?.message ||
                          __('The image could not be uploaded. Try again.', 'iarf-network'),
            );
            setBusy(null);
        }
    };

    return (
        <Dialog
            title={
                initial ? __('Edit the image', 'iarf-network') : __('Add an image', 'iarf-network')
            }
            description={__(
                'An image or SVG diagram from this device. Learners see it once the course is published.',
                'iarf-network',
            )}
            onClose={() => {
                if (!busy) onClose();
            }}
            submitLabel={
                busy
                    ? sprintf(
                          /* translators: %d: how much of the image has been uploaded, in per cent. */
                          __('Uploading… %d%%', 'iarf-network'),
                          busy.progress,
                      )
                    : initial
                      ? __('Update', 'iarf-network')
                      : __('Insert', 'iarf-network')
            }
            submitDisabled={submitDisabled}
            onSubmit={() => void submit()}
        >
            <div className="space-y-4">
                {shown && (
                    <div className="flex justify-center rounded-lg border border-slate-200 bg-slate-50 p-3">
                        <img
                            src={shown}
                            alt=""
                            className="max-h-32 max-w-full rounded object-contain"
                        />
                    </div>
                )}
                <div>
                    <label htmlFor={fileId} className={fieldLabel}>
                        {initial
                            ? __('Replace the image (optional)', 'iarf-network')
                            : __('Image', 'iarf-network')}
                    </label>
                    <input
                        id={fileId}
                        type="file"
                        accept={FIGURE_FILE_TYPES.join(',')}
                        disabled={busy !== null}
                        aria-describedby={fileHelpId}
                        aria-invalid={fileError ? true : undefined}
                        onChange={(event) => choose(event.target.files?.[0] ?? null)}
                        className="block w-full text-sm text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-bold file:text-slate-800 hover:file:bg-slate-200"
                        {...(initial ? {} : { 'data-autofocus': true })}
                    />
                    <p
                        id={fileHelpId}
                        className={fileError ? `${fieldHelp} text-red-700` : fieldHelp}
                    >
                        {fileError ??
                            __(
                                'JPEG, PNG, GIF, WebP or AVIF, or an SVG diagram. A diagram stays sharp at any size.',
                                'iarf-network',
                            )}
                    </p>
                </div>
                <div>
                    <label htmlFor={altId} className={fieldLabel}>
                        {__('Description', 'iarf-network')}
                    </label>
                    <textarea
                        id={altId}
                        value={decorative ? '' : alt}
                        onChange={(event) => setAlt(event.target.value)}
                        disabled={decorative || busy !== null}
                        rows={2}
                        maxLength={ALT_LIMIT}
                        aria-describedby={altHelpId}
                        aria-invalid={altMissing && alt !== '' ? true : undefined}
                        className={fieldInput}
                        {...(initial ? { 'data-autofocus': true } : {})}
                    />
                    <p id={altHelpId} className={fieldHelp}>
                        {__(
                            'What the image shows, for someone who cannot see it. Read aloud in place of the image; the caption is read as well.',
                            'iarf-network',
                        )}
                    </p>
                    <label className="mt-2 flex items-start gap-2 text-sm text-slate-800">
                        <input
                            type="checkbox"
                            checked={decorative}
                            disabled={busy !== null}
                            onChange={(event) => setDecorative(event.target.checked)}
                            className="mt-0.5 h-4 w-4 accent-primary"
                        />
                        <span>
                            {__(
                                'Decorative: it adds nothing the text does not say',
                                'iarf-network',
                            )}
                        </span>
                    </label>
                </div>
                <div>
                    <label htmlFor={captionId} className={fieldLabel}>
                        {__('Caption (optional)', 'iarf-network')}
                    </label>
                    <input
                        id={captionId}
                        value={caption}
                        onChange={(event) => setCaption(event.target.value)}
                        disabled={busy !== null}
                        autoComplete="off"
                        className={fieldInput}
                    />
                </div>
                <fieldset>
                    <legend className={fieldLabel}>{__('Size', 'iarf-network')}</legend>
                    <div className="grid gap-2 sm:grid-cols-3">
                        {(
                            [
                                ['text', __('Text width', 'iarf-network')],
                                ['wide', __('Wide', 'iarf-network')],
                                ['small', __('Small', 'iarf-network')],
                            ] as const
                        ).map(([value, label]) => (
                            <label
                                key={value}
                                className="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-900 has-[:checked]:border-primary has-[:checked]:bg-primary/5"
                            >
                                <input
                                    type="radio"
                                    name={widthNameId}
                                    checked={width === value}
                                    disabled={busy !== null}
                                    onChange={() => setWidth(value)}
                                    className="h-4 w-4 accent-primary"
                                />
                                {label}
                            </label>
                        ))}
                    </div>
                    <p className={fieldHelp}>
                        {__(
                            'Never larger than the image itself. Wide goes past the text where the page has room.',
                            'iarf-network',
                        )}
                    </p>
                </fieldset>
                {error && (
                    <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                        {error}
                    </p>
                )}
            </div>
        </Dialog>
    );
}
