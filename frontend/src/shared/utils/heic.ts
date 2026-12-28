import { __ } from '@/shared/i18n/wordpress';

const HEIC_EXTENSIONS = /\.(heic|heif|heics|heifs)$/i;
const HEIC_MIME_TYPES = new Set([
    'image/heic',
    'image/heif',
    'image/heic-sequence',
    'image/heif-sequence',
]);

export const HEIC_ACCEPT =
    'image/heic,image/heif,image/heic-sequence,image/heif-sequence,.heic,.heif';

export const isHeicFile = (file: File): boolean => {
    const type = file.type.toLowerCase();
    return HEIC_MIME_TYPES.has(type) || HEIC_EXTENSIONS.test(file.name);
};

const toJpegName = (name: string): string => {
    if (HEIC_EXTENSIONS.test(name)) return name.replace(HEIC_EXTENSIONS, '.jpg');
    return `${name}.jpg`;
};

/** Thrown when no decoder reads the photo; the member can only save a JPEG copy and send that. */
export class HeicConversionError extends Error {
    constructor() {
        super(
            __(
                'This photo could not be converted. Save a copy as a JPEG and try again.',
                'iarf-network',
            ),
        );
        this.name = 'HeicConversionError';
    }
}

type Decoder = (file: File, quality: number) => Promise<Blob | null>;

/** The browser's own decoder, where the browser reads HEIC; elsewhere it gives no result. */
const decodeWithBrowser: Decoder = async (file, quality) => {
    if (typeof createImageBitmap !== 'function') return null;
    let bitmap: ImageBitmap;
    try {
        bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
        return null;
    }
    const canvas = document.createElement('canvas');
    canvas.width = bitmap.width;
    canvas.height = bitmap.height;
    const context = canvas.getContext('2d');
    context?.drawImage(bitmap, 0, 0);
    bitmap.close();
    if (!context) return null;
    return new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
};

/**
 * The fallback for browsers without a HEIC decoder. heic2any bundles libheif 1.10.0, which is
 * older than the releases that read the gain-map photos of iOS 18, so it runs second.
 */
const decodeWithHeic2any: Decoder = async (file, quality) => {
    const { default: heic2any } = await import('heic2any');
    const result = await heic2any({ blob: file, toType: 'image/jpeg', quality });
    return Array.isArray(result) ? result[0] : result;
};

export const convertHeicToJpeg = async (file: File, quality = 0.9): Promise<File> => {
    if (!isHeicFile(file)) return file;

    const blob =
        (await decodeWithBrowser(file, quality).catch(() => null)) ??
        (await decodeWithHeic2any(file, quality).catch(() => null));
    if (!blob) throw new HeicConversionError();

    return new File([blob], toJpegName(file.name), {
        type: 'image/jpeg',
        lastModified: file.lastModified,
    });
};
