import { uploadMedia, type MediaLibraryItem } from '@/api';
import { formatUploadedMediaItem } from '@/shared/components/usePostMediaIntake';
import { toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { warnOfLatePicture } from '@/shared/media/latePicture';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { pictureNode } from './pictureNodes';
import { countPictures } from './picturesPending';
import { PictureUploads } from './pictureUploads';

/** Uploads pictures for a text and gives back the nodes of those that arrived, in their order. */
async function uploadPictures(pictures: File[]) {
    const results = await Promise.allSettled(
        pictures.map(async (picture) => {
            const item = await uploadMedia(picture, { silent: true });
            // The clipboard calls every screenshot "image.png"; read aloud, that says nothing.
            const unnamed = /^image\.\w+$/i.test(picture.name);
            return formatUploadedMediaItem(unnamed ? { ...item, title: '' } : item);
        }),
    );
    const failed = results.find((result) => result.status === 'rejected');
    if (failed)
        toast.error(
            sprintf(
                /* translators: %s: the upload error message. */
                __('Upload failed: %s', 'iarf-network'),
                getApiErrorMessage(failed.reason, __('Unknown error', 'iarf-network')),
            ),
        );
    return results
        .filter(
            (result): result is PromiseFulfilledResult<MediaLibraryItem> =>
                result.status === 'fulfilled',
        )
        .map((result) => pictureNode(result.value));
}

/** The picture part of one editor, and the form that takes the pictures, which can change while the editor stays. */
export function createPictureIntake() {
    let owner: ((pictures: File[]) => void) | undefined;
    let welcome = true;
    return {
        extension: PictureUploads.configure({
            welcome: () => welcome,
            owner: () => owner,
            upload: uploadPictures,
            onWaiting: countPictures,
            waitingText: (pictures) =>
                sprintf(
                    /* translators: %d: the number of pictures that are being uploaded. */
                    _n('Uploading %d picture…', 'Uploading %d pictures…', pictures, 'iarf-network'),
                    pictures,
                ),
            onRefused: (reason) => {
                if (reason === 'too-late') warnOfLatePicture();
                else
                    toast.warning(
                        reason === 'not-here'
                            ? __('Pictures cannot be added to this text.', 'iarf-network')
                            : __('Only pictures can be put into the text.', 'iarf-network'),
                    );
            },
        }),
        /** Whether the text may hold pictures, and the form that takes them, if one does. */
        direct: (mayHold: boolean, form: typeof owner) => {
            welcome = mayHold;
            owner = form;
        },
    };
}
