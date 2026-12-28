import axios from 'axios';

/** Pauses before the next attempt while no further byte arrives. Google keeps a session for a week. */
const PAUSES = [2_000, 5_000, 15_000, 30_000];

interface ResumableUpload {
    url: string;
    file: File;
    type: string;
    /** Something may have been sent to this address before: ask the provider how much. */
    resume?: boolean;
    signal?: AbortSignal;
    onProgress: (percent: number) => void;
}

/** The connection broke or the provider was busy: what has arrived is kept, and the rest can follow. */
const wasInterrupted = (error: unknown): boolean => {
    if (!axios.isAxiosError(error) || axios.isCancel(error)) return false;
    const status = error.response?.status;
    return !status || status === 408 || status === 429 || status >= 500;
};

const pause = (milliseconds: number, signal?: AbortSignal) =>
    new Promise<void>((resolve) => {
        const done = () => {
            clearTimeout(timer);
            signal?.removeEventListener('abort', done);
            resolve();
        };
        const timer = setTimeout(done, milliseconds);
        signal?.addEventListener('abort', done);
    });

/** How much of the file the provider holds, or its answer when it holds all of it. */
async function readPosition<T>({ url, file, signal }: ResumableUpload) {
    const status = await axios.put<T>(url, null, {
        headers: { 'Content-Range': `bytes */${file.size}` },
        validateStatus: (code) => [200, 201, 308].includes(code),
        signal,
    });
    if (status.status !== 308) return { finished: true, data: status.data, offset: file.size };
    const range = String(status.headers.range || '');
    const match = range.match(/^bytes=0-(\d+)$/);
    if (range && !match)
        throw new Error(
            'The upload position could not be checked. Retain this upload and inspect it.',
        );
    const offset = match ? Number(match[1]) + 1 : 0;
    return { finished: offset >= file.size, data: status.data, offset };
}

/**
 * Sends a file to a resumable Google address (Drive or YouTube) and returns the provider's answer.
 * After an interruption it asks how much has arrived and sends the rest.
 */
export async function sendResumable<T = unknown>(upload: ResumableUpload): Promise<T> {
    const { url, file, type, signal, onProgress } = upload;
    let offset = 0;
    let positionKnown = !upload.resume;
    let failures = 0;
    for (;;) {
        try {
            if (!positionKnown) {
                const position = await readPosition<T>(upload);
                if (position.finished) {
                    onProgress(100);
                    return position.data;
                }
                if (position.offset > offset) failures = 0;
                offset = position.offset;
                positionKnown = true;
            }
            const sentBefore = offset;
            const response = await axios.put<T>(url, sentBefore ? file.slice(sentBefore) : file, {
                headers: {
                    'Content-Type': type,
                    ...(sentBefore
                        ? { 'Content-Range': `bytes ${sentBefore}-${file.size - 1}/${file.size}` }
                        : {}),
                },
                signal,
                onUploadProgress: (event) =>
                    onProgress(Math.round(((sentBefore + event.loaded) * 100) / file.size)),
            });
            return response.data;
        } catch (error) {
            if (signal?.aborted || !wasInterrupted(error) || failures >= PAUSES.length) throw error;
            await pause(PAUSES[failures], signal);
            failures += 1;
            positionKnown = false;
        }
    }
}
