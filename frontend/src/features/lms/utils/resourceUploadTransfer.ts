import type { ResourceUpload } from './courseResources';
import { sendResumable } from './resumableUpload';

/** Transfers bytes directly. A repeated transfer resumes the same provider session. */
export async function transferResourceUpload(
    file: File,
    ticket: ResourceUpload,
    progress: (value: number) => void,
    resume: boolean,
) {
    if (!ticket.upload_url || !ticket.file_size || !ticket.file_type)
        throw new Error(
            'The upload session is unavailable. Inspect the operation before retrying.',
        );
    if (file.size !== ticket.file_size || file.name !== ticket.file_name)
        throw new Error('Select the same file to resume this upload.');
    await sendResumable({
        url: ticket.upload_url,
        file,
        type: ticket.file_type,
        resume,
        onProgress: progress,
    });
}
